<?php

namespace App\Domain\AI\Clients;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiMessagePart;
use App\Domain\AI\DTOs\AiToolCallDTO;
use App\Domain\AI\DTOs\AiToolDefinition;
use App\Domain\AI\Metering\AiMeteringUnavailableException;
use App\Domain\AI\Metering\AiProviderAttemptFinalizationException;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Metering\BedrockProviderCallRecorder;
use App\Models\AiProviderCall;
use App\Services\SensitiveDataRedactor;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\Exception\AwsException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

class BedrockLlmClient implements AiLlmClient
{
    private string $region;

    private string $model;

    private float $temperature;

    private int $maxTokens;

    private ?int $maxTokensOverride;

    private mixed $bedrockClient;

    private ?BedrockProviderCallRecorder $providerCallRecorder;

    public function __construct(
        mixed $bedrockClient = null,
        ?string $model = null,
        ?float $temperature = null,
        ?int $maxTokens = null,
        ?string $region = null,
        ?BedrockProviderCallRecorder $providerCallRecorder = null,
    ) {
        $this->region = $region ?: (string) Config::get('ai.bedrock.region', 'ap-south-1');
        $this->model = $model ?: (string) Config::get('ai.bedrock.managed_model', 'apac.amazon.nova-lite-v1:0');
        $this->temperature = $temperature !== null ? $temperature : (float) Config::get('ai.bedrock.temperature', 0.2);
        $this->maxTokens = $maxTokens ?: (int) Config::get('ai.bedrock.max_tokens', 2048);
        $this->maxTokensOverride = $maxTokens ?: null;
        $this->bedrockClient = $bedrockClient;
        $this->providerCallRecorder = $providerCallRecorder;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    private function getClient(): object
    {
        if ($this->bedrockClient !== null) {
            return $this->bedrockClient;
        }

        return new BedrockRuntimeClient([
            'version' => 'latest',
            'region' => $this->region,
        ]);
    }

    public function generateContent(
        array $messages,
        array $tools = [],
        ?string $systemInstruction = null,
        ?AiProviderCallContext $meteringContext = null,
    ): AiLlmResponse {
        if ($meteringContext === null) {
            throw new AiMeteringUnavailableException();
        }

        $activeModel = $meteringContext->requestedModel ?: $this->model;
        // Resolve before metering so invalid model configuration never leaves a prepared, unfinalized call.
        $profile = BedrockModelProfile::resolve($activeModel, $this->temperature, $this->maxTokens, $this->maxTokensOverride);
        $attemptStartedAt = Carbon::now();
        $preparedAttempt = ($this->providerCallRecorder ??= app(BedrockProviderCallRecorder::class))->prepare(
            $meteringContext,
            $activeModel,
            1,
            $attemptStartedAt,
        );

        $bedrockMessages = $this->translateMessagesToBedrockConverse($messages);
        $bedrockTools = $this->translateToolsToBedrockConverse($tools);

        $params = [
            'modelId' => $activeModel,
            'messages' => $bedrockMessages,
            'inferenceConfig' => $profile->inferenceConfig(),
        ];

        if (! empty($profile->additionalModelRequestFields)) {
            $params['additionalModelRequestFields'] = $profile->additionalModelRequestFields;
        }

        if (!empty($systemInstruction)) {
            $params['system'] = [
                ['text' => $systemInstruction],
            ];
        }

        if (!empty($bedrockTools)) {
            $params['toolConfig'] = [
                'tools' => $bedrockTools,
            ];
        }

        $attemptStartTime = microtime(true);

        try {
            $client = $this->getClient();
            $result = $client->converse($params);
            $attemptLatencyMs = (int) ((microtime(true) - $attemptStartTime) * 1000);
            $attemptCompletedAt = Carbon::now();

            $output = is_array($result) ? $result : (method_exists($result, 'toArray') ? $result->toArray() : []);
            $httpStatus = (int) ($output['@metadata']['statusCode'] ?? 200);
            $usage = is_array($output['usage'] ?? null) ? $output['usage'] : null;

            // Extract x-amzn-requestid from @metadata.headers
            $headers = is_array($output['@metadata']['headers'] ?? null) ? $output['@metadata']['headers'] : [];
            $responseId = null;
            foreach (['x-amzn-requestid', 'x-amzn-request-id', 'x-amz-request-id', 'x-amzn-RequestId'] as $hKey) {
                if (isset($headers[$hKey])) {
                    $responseId = (string) $headers[$hKey];
                    break;
                }
            }

            // 1. Authoritative provider call metering MUST be recorded upon HTTP success
            $this->providerCallRecorder->finalize(
                $preparedAttempt,
                AiProviderCall::STATUS_SUCCESS,
                $httpStatus,
                $attemptLatencyMs,
                $attemptCompletedAt,
                $usage,
                ['stop_reason' => $output['stopReason'] ?? null],
                $activeModel,
                $responseId,
            );
        } catch (AiProviderAttemptFinalizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            $attemptLatencyMs = (int) ((microtime(true) - $attemptStartTime) * 1000);
            $attemptCompletedAt = Carbon::now();
            $errorCode = $e instanceof AwsException ? $e->getAwsErrorCode() : null;
            $errorMessage = SensitiveDataRedactor::redact($e->getMessage());

            $this->providerCallRecorder->finalize(
                $preparedAttempt,
                AiProviderCall::STATUS_FAILED,
                $e instanceof AwsException ? (int) $e->getStatusCode() : 500,
                $attemptLatencyMs,
                $attemptCompletedAt,
                null,
                null,
                null,
                null,
                $errorCode,
                $errorMessage,
            );

            Log::error("Bedrock API error on {$activeModel}: {$errorMessage}");
            throw new \RuntimeException("Bedrock API request failed: {$errorMessage}", 0, $e);
        }

        // 2. Post-provider application output sanitization and usable text check (outside AWS API try/catch)
        $outputMessage = $output['output']['message'] ?? [];
        $contentBlocks = $outputMessage['content'] ?? [];

        $toolCalls = [];
        $assistantParts = [];
        $rawTextParts = [];
        $replyTextParts = [];

        foreach ($contentBlocks as $block) {
            // Reasoning is never customer-visible; keep it verbatim so the tool loop can return it.
            if (isset($block['reasoningContent']) && is_array($block['reasoningContent'])) {
                $assistantParts[] = AiMessagePart::reasoning($block['reasoningContent'], 'bedrock');

                continue;
            }

            if (isset($block['text']) && is_string($block['text'])) {
                $rawTextParts[] = $block['text'];
                $cleanBlockText = \App\Domain\AI\Services\AiResponseSanitizer::sanitize($block['text']);
                if ($cleanBlockText !== null) {
                    $replyTextParts[] = $cleanBlockText;
                    $assistantParts[] = AiMessagePart::text($cleanBlockText);
                }
            }

            if (isset($block['toolUse']) && is_array($block['toolUse'])) {
                $toolUse = $block['toolUse'];
                $toolName = (string) ($toolUse['name'] ?? '');
                $toolArgs = (array) ($toolUse['input'] ?? []);
                $toolUseId = isset($toolUse['toolUseId']) ? trim((string) $toolUse['toolUseId']) : '';

                if ($toolUseId === '') {
                    throw new \RuntimeException('Bedrock toolUse response is missing required toolUseId.');
                }

                $toolCalls[] = new AiToolCallDTO(
                    name: $toolName,
                    args: $toolArgs,
                    id: $toolUseId,
                );

                $assistantParts[] = AiMessagePart::toolCall(
                    name: $toolName,
                    args: $toolArgs,
                    id: $toolUseId,
                );
            }
        }

        // Perform complete boundary sanitization across full text
        $rawFullText = implode("\n", $rawTextParts);
        $cleanReply = \App\Domain\AI\Services\AiResponseSanitizer::sanitize($rawFullText);
        if ($cleanReply === null && !empty($replyTextParts)) {
            $cleanReply = \App\Domain\AI\Services\AiResponseSanitizer::sanitize(implode(' ', $replyTextParts));
        }

        $stopReason = isset($output['stopReason']) ? (string) $output['stopReason'] : null;
        if ($stopReason === 'max_tokens') {
            Log::warning("Bedrock response on {$activeModel} reached the output token limit ({$profile->maxTokens}).");

            // A tool request cut off by the token limit cannot be trusted to carry complete arguments.
            if (! empty($toolCalls)) {
                throw new \RuntimeException('Bedrock response was truncated at the output token limit during a tool request.');
            }
        } elseif (in_array($stopReason, ['guardrail_intervened', 'content_filtered', 'model_context_window_exceeded'], true)) {
            Log::warning("Bedrock response on {$activeModel} stopped with reason {$stopReason}.");
        }

        // Application/runtime fails closed if removing internal reasoning leaves no safe customer-visible text
        if ($cleanReply === null && empty($toolCalls)) {
            Log::warning("Bedrock returned no usable response text on {$activeModel}.", ['stop_reason' => $stopReason]);
            throw new \RuntimeException('Bedrock returned no usable response text.');
        }

        $text = $cleanReply;
        $assistantMessage = !empty($assistantParts) ? AiMessage::assistant($assistantParts) : null;

        return new AiLlmResponse(
            text: $text,
            toolCalls: $toolCalls,
            assistantMessage: $assistantMessage,
            provider: 'bedrock',
            model: $activeModel,
            rawResponse: $output,
            httpStatus: $httpStatus,
            latencyMs: $attemptLatencyMs,
            stopReason: $stopReason,
        );
    }

    /**
     * Translate provider-neutral AiMessage DTOs to Bedrock Converse messages payload.
     *
     * @param array<int, AiMessage> $messages
     * @return array<int, array<string, mixed>>
     */
    private function translateMessagesToBedrockConverse(array $messages): array
    {
        $bedrockMessages = [];

        foreach ($messages as $msg) {
            if (!$msg instanceof AiMessage) {
                continue;
            }

            $role = match (strtolower($msg->role)) {
                'assistant', 'model' => 'assistant',
                default => 'user',
            };

            $contentBlocks = [];
            foreach ($msg->parts as $part) {
                if ($part instanceof AiMessagePart) {
                    if ($part->type === 'text' && $part->text !== null) {
                        $contentBlocks[] = ['text' => $part->text];
                    } elseif ($part->type === 'reasoning') {
                        // Only Bedrock-issued reasoning is returned, unchanged, on the assistant turn that produced it.
                        $block = $part->providerMetadata['block'] ?? null;
                        if ($role === 'assistant' && ($part->providerMetadata['provider'] ?? null) === 'bedrock' && is_array($block)) {
                            $contentBlocks[] = ['reasoningContent' => $block];
                        }
                    } elseif ($part->type === 'image' && $part->base64Data !== null) {
                        $format = match ($part->mimeType) {
                            'image/jpeg' => 'jpeg',
                            'image/png' => 'png',
                            'image/webp' => 'webp',
                            'image/gif' => 'gif',
                            default => throw new \InvalidArgumentException('Unsupported image MIME type for Bedrock.'),
                        };
                        $bytes = base64_decode($part->base64Data, true);
                        if ($bytes === false || $bytes === '') {
                            throw new \InvalidArgumentException('Invalid image data for Bedrock.');
                        }
                        $contentBlocks[] = ['image' => ['format' => $format, 'source' => ['bytes' => $bytes]]];
                    } elseif ($part->type === 'tool_call' && $part->toolName !== null) {
                        $toolUseId = isset($part->toolCallId) ? trim((string) $part->toolCallId) : '';
                        if ($toolUseId === '') {
                            throw new \RuntimeException('Canonical tool_call part is missing required toolCallId for Bedrock.');
                        }
                        $contentBlocks[] = [
                            'toolUse' => [
                                'toolUseId' => $toolUseId,
                                'name' => $part->toolName,
                                'input' => empty($part->toolArgs) ? (object) [] : (object) $part->toolArgs,
                            ],
                        ];
                    } elseif ($part->type === 'tool_result' && $part->toolName !== null) {
                        $toolUseId = isset($part->toolCallId) ? trim((string) $part->toolCallId) : '';
                        if ($toolUseId === '') {
                            throw new \RuntimeException('Canonical tool_result part is missing required toolCallId for Bedrock.');
                        }
                        $contentBlocks[] = [
                            'toolResult' => [
                                'toolUseId' => $toolUseId,
                                'content' => [
                                    ['json' => is_array($part->toolResult) ? (empty($part->toolResult) ? (object) [] : $part->toolResult) : ['result' => $part->toolResult]],
                                ],
                            ],
                        ];
                    }
                }
            }

            if (!empty($contentBlocks)) {
                $bedrockMessages[] = [
                    'role' => $role,
                    'content' => $contentBlocks,
                ];
            }
        }

        return $this->normalizeBedrockConversation($bedrockMessages);
    }

    /**
     * Normalize Bedrock conversation sequence:
     * - Remove leading assistant messages until the first message role is user
     * - Merge adjacent messages with the same role
     * - Throw RuntimeException if no user message remains
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    public function normalizeBedrockConversation(array $messages): array
    {
        while (!empty($messages) && ($messages[0]['role'] ?? '') !== 'user') {
            array_shift($messages);
        }

        if (empty($messages)) {
            throw new \RuntimeException('Bedrock conversation contains no valid user message.');
        }

        $merged = [];
        foreach ($messages as $msg) {
            if (empty($msg['content'])) {
                continue;
            }

            if (empty($merged)) {
                $merged[] = $msg;
                continue;
            }

            $lastIndex = count($merged) - 1;
            if ($merged[$lastIndex]['role'] === $msg['role']) {
                $merged[$lastIndex]['content'] = array_merge($merged[$lastIndex]['content'], $msg['content']);
            } else {
                $merged[] = $msg;
            }
        }

        while (!empty($merged) && ($merged[0]['role'] ?? '') !== 'user') {
            array_shift($merged);
        }

        if (empty($merged)) {
            throw new \RuntimeException('Bedrock conversation contains no valid user message.');
        }

        return $merged;
    }

    /**
     * Translate provider-neutral AiToolDefinition DTOs to Bedrock Converse toolConfig tools.
     *
     * @param array<int, AiToolDefinition> $tools
     * @return array<int, array<string, mixed>>
     */
    private function translateToolsToBedrockConverse(array $tools): array
    {
        if (empty($tools)) {
            return [];
        }

        $toolSpecs = [];
        foreach ($tools as $tool) {
            if ($tool instanceof AiToolDefinition) {
                $schema = !empty($tool->inputSchema) ? $this->normalizeJsonSchema($tool->inputSchema) : [
                    'type' => 'object',
                    'properties' => (object) [],
                ];
                $toolSpecs[] = [
                    'toolSpec' => [
                        'name' => $tool->name,
                        'description' => $tool->description,
                        'inputSchema' => [
                            'json' => $schema,
                        ],
                    ],
                ];
            }
        }

        return $toolSpecs;
    }

    /**
     * Recursively normalize JSON Schema type values from Gemini uppercase (e.g. OBJECT)
     * to standard JSON Schema lowercase (e.g. object) for AWS Bedrock Converse.
     *
     * @param mixed $schema
     * @return mixed
     */
    public function normalizeJsonSchema(mixed $schema): mixed
    {
        if (!is_array($schema)) {
            return $schema;
        }

        $typeMap = [
            'OBJECT' => 'object',
            'STRING' => 'string',
            'INTEGER' => 'integer',
            'ARRAY' => 'array',
            'BOOLEAN' => 'boolean',
            'NUMBER' => 'number',
            'NULL' => 'null',
        ];

        $normalized = [];
        foreach ($schema as $key => $value) {
            if ($key === 'type') {
                if (is_string($value)) {
                    $upper = strtoupper($value);
                    $normalized[$key] = $typeMap[$upper] ?? strtolower($value);
                } elseif (is_array($value)) {
                    $normalized[$key] = array_map(function ($item) use ($typeMap) {
                        if (is_string($item)) {
                            $upper = strtoupper($item);
                            return $typeMap[$upper] ?? strtolower($item);
                        }
                        return $item;
                    }, $value);
                } else {
                    $normalized[$key] = $value;
                }
            } elseif (in_array($key, ['enum', 'default', 'example', 'examples', 'const'], true)) {
                $normalized[$key] = $value;
            } elseif (is_array($value)) {
                $normalized[$key] = $this->normalizeJsonSchema($value);
            } else {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }
}
