<?php

namespace App\Domain\AI\Clients;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiMessagePart;
use App\Domain\AI\DTOs\AiToolCallDTO;
use App\Domain\AI\DTOs\AiToolDefinition;
use App\Domain\AI\Metering\AiMeteringUnavailableException;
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
            'inferenceConfig' => [
                'temperature' => $this->temperature,
                'maxTokens' => $this->maxTokens,
            ],
        ];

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
            $responseId = isset($output['$metadata']['headers']['x-amzn-requestid'])
                ? (string) $output['$metadata']['headers']['x-amzn-requestid']
                : null;

            $outputMessage = $output['output']['message'] ?? [];
            $contentBlocks = $outputMessage['content'] ?? [];

            $toolCalls = [];
            $assistantParts = [];
            $replyTextParts = [];

            foreach ($contentBlocks as $block) {
                if (isset($block['text']) && is_string($block['text'])) {
                    if (trim($block['text']) !== '') {
                        $replyTextParts[] = $block['text'];
                    }
                    $assistantParts[] = AiMessagePart::text($block['text']);
                }

                if (isset($block['toolUse']) && is_array($block['toolUse'])) {
                    $toolUse = $block['toolUse'];
                    $toolName = (string) ($toolUse['name'] ?? '');
                    $toolArgs = (array) ($toolUse['input'] ?? []);
                    $toolUseId = (string) ($toolUse['toolUseId'] ?? '');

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

            $reply = implode('', $replyTextParts);

            if (trim($reply) === '' && empty($toolCalls)) {
                throw new \RuntimeException('Bedrock returned no usable response text.');
            }

            $text = trim($reply) !== '' ? trim($reply) : null;
            $assistantMessage = !empty($assistantParts) ? AiMessage::assistant($assistantParts) : null;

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

            return new AiLlmResponse(
                text: $text,
                toolCalls: $toolCalls,
                assistantMessage: $assistantMessage,
                provider: 'bedrock',
                model: $activeModel,
                rawResponse: $output,
                httpStatus: $httpStatus,
                latencyMs: $attemptLatencyMs,
            );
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
                    } elseif ($part->type === 'tool_call' && $part->toolName !== null) {
                        $contentBlocks[] = [
                            'toolUse' => [
                                'toolUseId' => $part->toolCallId ?: 'call_' . uniqid(),
                                'name' => $part->toolName,
                                'input' => empty($part->toolArgs) ? (object) [] : (object) $part->toolArgs,
                            ],
                        ];
                    } elseif ($part->type === 'tool_result' && $part->toolName !== null) {
                        $contentBlocks[] = [
                            'toolResult' => [
                                'toolUseId' => $part->toolCallId ?: 'call_' . uniqid(),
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

        return $bedrockMessages;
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
                $schema = !empty($tool->inputSchema) ? $tool->inputSchema : [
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
}
