<?php

namespace App\Domain\AI\Clients;

use App\Domain\AI\Accounting\AiSpendAuthorizationDeniedException;
use App\Domain\AI\Accounting\AiSpendAuthorizationService;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiMessagePart;
use App\Domain\AI\DTOs\AiToolCallDTO;
use App\Domain\AI\DTOs\AiToolDefinition;
use App\Domain\AI\Metering\AiMeteringUnavailableException;
use App\Domain\AI\Metering\AiProviderAttemptFinalizationException;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Metering\GeminiProviderCallRecorder;
use App\Domain\AI\Runtime\BusinessAiCredentialResolver;
use App\Models\AiProviderCall;
use App\Models\BusinessAiSetting;
use App\Services\SensitiveDataRedactor;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiLlmClient implements AiLlmClient
{
    /** @var array<int, string> */
    private const DYNAMIC_RUNTIME_ALIASES = ['gemini-flash-lite-latest'];

    /** @var array<int, string> */
    private const FALLBACK_MODELS = [
        'gemini-3.1-flash-lite',
        'gemini-3.5-flash-lite',
        'gemini-3.5-flash',
        'gemini-3.6-flash',
        'gemini-flash-lite-latest',
    ];

    private string $apiKey;

    private string $model;

    private float $temperature;

    private int $timeout;

    private ?GeminiProviderCallRecorder $providerCallRecorder;

    private ?BusinessAiCredentialResolver $credentialResolver;

    public function __construct(
        ?string $apiKey = null,
        ?string $model = null,
        ?float $temperature = null,
        ?int $timeout = null,
        ?GeminiProviderCallRecorder $providerCallRecorder = null,
        ?BusinessAiCredentialResolver $credentialResolver = null,
    ) {
        $this->apiKey = $apiKey ?: (string) (Config::get('ai.gemini.api_key') ?: env('GEMINI_API_KEY', ''));
        $this->model = $model ?: (string) Config::get('ai.gemini.model', 'gemini-3.6-flash');
        $this->temperature = $temperature !== null ? $temperature : (float) Config::get('ai.gemini.temperature', 0.2);
        $this->timeout = $timeout ?: (int) Config::get('ai.gemini.timeout', 30);
        $this->providerCallRecorder = $providerCallRecorder;
        $this->credentialResolver = $credentialResolver;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    /** @return array<int, string> */
    public function getRuntimeCandidateModels(?string $requestedModel = null): array
    {
        return array_values(array_unique([$requestedModel ?: $this->model, ...self::FALLBACK_MODELS]));
    }

    /** @return array<int, string> */
    public function getRuntimeDynamicAliases(): array
    {
        return self::DYNAMIC_RUNTIME_ALIASES;
    }

    public static ?int $simulateStatusOnce = null;

    /**
     * Send chat completion request with tools and system instructions directly to live Gemini API.
     *
     * @param  array<int, AiMessage|array<string, mixed>>  $messages
     * @param  array<int, AiToolDefinition|array<string, mixed>>  $tools
     * @return AiLlmResponse
     */
    public function generateContent(
        array $messages,
        array $tools = [],
        ?string $systemInstruction = null,
        ?AiProviderCallContext $meteringContext = null,
    ): AiLlmResponse {
        if ($meteringContext === null) {
            throw new AiMeteringUnavailableException;
        }

        $providerMode = $meteringContext->providerMode ?: BusinessAiSetting::PROVIDER_MODE_MANAGED;

        if ($providerMode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API) {
            $activeApiKey = ($this->credentialResolver ??= app(BusinessAiCredentialResolver::class))->resolve($meteringContext->businessId);
        } else {
            if (empty($this->apiKey)) {
                if (app()->runningUnitTests() || app()->environment('testing', 'pgsql.testing')) {
                    $this->apiKey = 'testing_dummy_gemini_api_key';
                } else {
                    throw new \RuntimeException('GEMINI_API_KEY is missing or empty. Live Gemini execution requires a valid API key.');
                }
            }
            $activeApiKey = $this->apiKey;
        }

        $candidateModels = $this->getRuntimeCandidateModels($meteringContext?->requestedModel);
        $candidateIndex = 0;
        $activeModel = $candidateModels[$candidateIndex];

        $contents = $this->translateMessagesToGeminiContents($messages);
        $geminiTools = $this->translateToolsToGeminiDeclarations($tools);

        $payload = [
            'contents' => $contents,
            'generationConfig' => [
                'temperature' => $this->temperature,
            ],
        ];

        if (! empty($systemInstruction)) {
            $payload['systemInstruction'] = [
                'parts' => [
                    ['text' => $systemInstruction],
                ],
            ];
        }

        if (! empty($geminiTools)) {
            $payload['tools'] = $geminiTools;
        }

        $maxRetriesPerModel = 2;
        $retryStatuses = [500, 502, 503, 504];
        $totalStartTime = microtime(true);
        $attemptIndex = 0;
        $response = null;
        $httpStatus = 0;
        $lastException = null;

        foreach ($candidateModels as $candidateIndex => $candidateModel) {
            $activeModel = $candidateModel;
            $attempt = 0;

            while ($attempt < $maxRetriesPerModel) {
                $attempt++;
                $attemptIndex++;
                $url = "https://generativelanguage.googleapis.com/v1beta/models/{$activeModel}:generateContent";

                // Check simulation hook for testing resilience
                if (self::$simulateStatusOnce !== null) {
                    $simulated = self::$simulateStatusOnce;
                    self::$simulateStatusOnce = null; // Clear after firing once
                    $httpStatus = $simulated;
                    Log::warning("GeminiLlmClient: Simulated status {$simulated} on attempt {$attempt}.");
                    if (in_array($simulated, [429, 502, 503, 504], true) && $candidateIndex < count($candidateModels) - 1) {
                        Log::warning("GeminiLlmClient: Simulated status {$simulated}. Failing over from {$activeModel} to {$candidateModels[$candidateIndex + 1]}.");
                        break; // Break attempt loop to try next model
                    }
                    if ($attempt < $maxRetriesPerModel) {
                        $delayMs = (int) (pow(2, $attempt - 1) * 300 + rand(50, 150));
                        Log::info("GeminiLlmClient: Retrying after simulated {$simulated} in {$delayMs}ms...");
                        usleep($delayMs * 1000);

                        continue;
                    }
                    throw new \RuntimeException("Gemini API request failed with simulated status {$simulated}.");
                }

                try {
                    $attemptContext = $meteringContext;
                    if ($providerMode === BusinessAiSetting::PROVIDER_MODE_MANAGED) {
                        $authorization = app(AiSpendAuthorizationService::class)->authorizeManagedRuntime($meteringContext, $activeModel);
                        if (! $authorization->authorized) {
                            throw new AiSpendAuthorizationDeniedException($authorization);
                        }
                        $attemptContext = $meteringContext->withReservation($authorization->reservationId);
                    }
                    $attemptStartedAt = Carbon::now();
                    $preparedAttempt = ($this->providerCallRecorder ??= app(GeminiProviderCallRecorder::class))->prepare(
                        $attemptContext,
                        $activeModel,
                        $attemptIndex,
                        $attemptStartedAt,
                    );
                    $attemptStartTime = microtime(true);
                    $response = Http::timeout($this->timeout)
                        ->withHeaders([
                            'Content-Type' => 'application/json',
                            'Accept' => 'application/json',
                            'x-goog-api-key' => $activeApiKey,
                        ])
                        ->post($url, $payload);

                    $httpStatus = $response->status();
                    $attemptCompletedAt = Carbon::now();
                    $attemptLatencyMs = (int) ((microtime(true) - $attemptStartTime) * 1000);

                    if ($response->successful()) {
                        $data = $response->json();
                        $this->finalizeProviderAttempt(
                            $preparedAttempt,
                            'success',
                            $httpStatus,
                            $attemptLatencyMs,
                            $attemptCompletedAt,
                            is_array($data['usageMetadata'] ?? null) ? $data['usageMetadata'] : null,
                            $this->safeResponseMetadata($data),
                            isset($data['modelVersion']) ? (string) $data['modelVersion'] : null,
                            isset($data['responseId']) ? (string) $data['responseId'] : null,
                        );
                        break 2; // Success! Exit both loops
                    }

                    $body = $response->body();
                    $error = $this->providerError($response->json(), $body);
                    $this->finalizeProviderAttempt(
                        $preparedAttempt,
                        'failed',
                        $httpStatus,
                        $attemptLatencyMs,
                        $attemptCompletedAt,
                        null,
                        null,
                        null,
                        null,
                        $error['code'],
                        $error['message'],
                    );
                    $isOverloaded = in_array($httpStatus, [429, 502, 503, 504], true)
                        || str_contains($body, 'UNAVAILABLE')
                        || str_contains($body, 'RESOURCE_EXHAUSTED')
                        || str_contains($body, 'high demand')
                        || str_contains($body, 'overloaded');

                    // If model is 404 (not found / deprecated) or overloaded and more models exist
                    if (($httpStatus === 404 || $isOverloaded) && $candidateIndex < count($candidateModels) - 1) {
                        Log::warning("Gemini API model [{$activeModel}] returned status {$httpStatus} (provider load/unavailable). Failing over to candidate model: {$candidateModels[$candidateIndex + 1]}");
                        break; // Break inner loop to try next candidate model
                    }

                    if (in_array($httpStatus, $retryStatuses, true) && $attempt < $maxRetriesPerModel) {
                        $delayMs = (int) (pow(2, $attempt - 1) * 300 + rand(50, 150));
                        Log::warning("Gemini API transient failure [{$httpStatus}] on {$activeModel}. Retrying attempt {$attempt}/{$maxRetriesPerModel} after {$delayMs}ms...");
                        usleep($delayMs * 1000);

                        continue;
                    }

                    if ($providerMode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API && $this->isExplicitCredentialInvalidError($httpStatus, $body)) {
                        ($this->credentialResolver ??= app(BusinessAiCredentialResolver::class))->markInvalid($meteringContext->businessId);
                    }

                    $sanitizedBody = SensitiveDataRedactor::redact($body);
                    Log::error("Gemini API error [{$httpStatus}] on {$activeModel}: {$sanitizedBody}");
                    $lastException = new \RuntimeException("Gemini API request failed with status {$httpStatus}: {$sanitizedBody}");
                    break 2;
                } catch (AiProviderAttemptFinalizationException $e) {
                    throw $e;
                } catch (ConnectionException $e) {
                    $attemptCompletedAt = Carbon::now();
                    $this->finalizeProviderAttempt(
                        $preparedAttempt,
                        'failed',
                        null,
                        (int) ((microtime(true) - $attemptStartTime) * 1000),
                        $attemptCompletedAt,
                        null,
                        null,
                        null,
                        null,
                        null,
                        $e->getMessage(),
                    );
                    $sanitizedMsg = SensitiveDataRedactor::redact($e->getMessage());
                    $lastException = new \RuntimeException("Gemini API connection error: {$sanitizedMsg}", 0, $e);
                    if ($attempt < $maxRetriesPerModel) {
                        $delayMs = (int) (pow(2, $attempt - 1) * 300 + rand(50, 150));
                        Log::warning("Gemini API connection exception on {$activeModel}. Retrying attempt {$attempt}/{$maxRetriesPerModel} after {$delayMs}ms: {$sanitizedMsg}");
                        usleep($delayMs * 1000);

                        continue;
                    }
                    break;
                }
            }
        }

        if (! $response || ! $response->successful()) {
            if ($lastException) {
                throw $lastException;
            }
            throw new \RuntimeException("Gemini API request failed across all candidate models with status {$httpStatus}.");
        }

        $callLatencyMs = (int) ((microtime(true) - $totalStartTime) * 1000);

        $data = $response->json();

        $candidate = $data['candidates'][0] ?? null;
        $content = $candidate['content'] ?? null;
        $parts = $content['parts'] ?? [];

        $toolCalls = [];
        $assistantParts = [];
        $replyTextParts = [];

        foreach ($parts as $part) {
            if (isset($part['text']) && is_string($part['text'])) {
                $cleanPartText = \App\Domain\AI\Services\AiResponseSanitizer::sanitize($part['text']);
                if ($cleanPartText !== null) {
                    $replyTextParts[] = $cleanPartText;
                    $providerMetadata = [];
                    foreach ($part as $key => $val) {
                        if ($key !== 'text') {
                            $providerMetadata[$key] = $val;
                        }
                    }
                    $assistantParts[] = AiMessagePart::text($cleanPartText, empty($providerMetadata) ? null : $providerMetadata);
                }
            }

            if (isset($part['functionCall'])) {
                $toolName = (string) ($part['functionCall']['name'] ?? '');
                $toolArgs = (array) ($part['functionCall']['args'] ?? []);
                $toolCallId = isset($part['functionCall']['id'])
                    ? (string) $part['functionCall']['id']
                    : (isset($part['id']) ? (string) $part['id'] : null);

                $toolCalls[] = new AiToolCallDTO(
                    name: $toolName,
                    args: $toolArgs,
                    id: $toolCallId,
                );

                $providerMetadata = [];
                foreach ($part as $key => $val) {
                    if (!in_array($key, ['text', 'functionCall', 'id'], true)) {
                        $providerMetadata[$key] = $val;
                    }
                }
                if (is_array($part['functionCall'])) {
                    foreach ($part['functionCall'] as $fKey => $fVal) {
                        if (!in_array($fKey, ['name', 'args', 'id'], true)) {
                            $providerMetadata['functionCall'][$fKey] = $fVal;
                        }
                    }
                }

                $assistantParts[] = AiMessagePart::toolCall(
                    name: $toolName,
                    args: $toolArgs,
                    id: $toolCallId,
                    providerMetadata: empty($providerMetadata) ? null : $providerMetadata,
                );
            }
        }

        $reply = implode(' ', $replyTextParts);
        $cleanReply = \App\Domain\AI\Services\AiResponseSanitizer::sanitize($reply);

        if ($cleanReply === null && empty($toolCalls)) {
            throw new \RuntimeException('Gemini returned no usable response text.');
        }

        $text = $cleanReply;
        $assistantMessage = !empty($assistantParts) ? AiMessage::assistant($assistantParts) : null;

        return new AiLlmResponse(
            text: $text,
            toolCalls: $toolCalls,
            assistantMessage: $assistantMessage,
            provider: 'gemini',
            model: $activeModel,
            rawResponse: $data,
            httpStatus: $httpStatus,
            latencyMs: $callLatencyMs,
        );
    }

    /**
     * Translate provider-neutral AiMessage DTOs to Gemini contents payload.
     *
     * @param array<int, AiMessage> $messages
     * @return array<int, array<string, mixed>>
     */
    private function translateMessagesToGeminiContents(array $messages): array
    {
        $contents = [];
        foreach ($messages as $msg) {
            if (! $msg instanceof AiMessage) {
                continue;
            }

            $role = match (strtolower($msg->role)) {
                'assistant', 'model' => 'model',
                default => 'user',
            };

            $parts = [];
            foreach ($msg->parts as $part) {
                if ($part instanceof AiMessagePart) {
                    if ($part->type === 'text' && $part->text !== null) {
                        $textPart = ['text' => $part->text];
                        if (!empty($part->providerMetadata) && is_array($part->providerMetadata)) {
                            foreach ($part->providerMetadata as $pKey => $pVal) {
                                $textPart[$pKey] = $pVal;
                            }
                        }
                        $parts[] = $textPart;
                    } elseif ($part->type === 'audio' && $part->base64Data !== null) {
                        $parts[] = [
                            'inlineData' => [
                                'mimeType' => $part->mimeType ?? 'audio/ogg',
                                'data' => $part->base64Data,
                            ],
                        ];
                    } elseif ($part->type === 'tool_call' && $part->toolName !== null) {
                        $funcCallData = [
                            'name' => $part->toolName,
                            'args' => empty($part->toolArgs) ? (object) [] : (object) $part->toolArgs,
                        ];
                        if ($part->toolCallId !== null && trim($part->toolCallId) !== '') {
                            $funcCallData['id'] = $part->toolCallId;
                        }
                        if (!empty($part->providerMetadata['functionCall']) && is_array($part->providerMetadata['functionCall'])) {
                            foreach ($part->providerMetadata['functionCall'] as $fKey => $fVal) {
                                $funcCallData[$fKey] = $fVal;
                            }
                        }

                        $geminiPart = [
                            'functionCall' => $funcCallData,
                        ];
                        if (!empty($part->providerMetadata) && is_array($part->providerMetadata)) {
                            foreach ($part->providerMetadata as $pKey => $pVal) {
                                if ($pKey !== 'functionCall') {
                                    $geminiPart[$pKey] = $pVal;
                                }
                            }
                        }

                        $parts[] = $geminiPart;
                    } elseif ($part->type === 'tool_result' && $part->toolName !== null) {
                        $funcRespData = [
                            'name' => $part->toolName,
                            'response' => empty($part->toolResult) ? (object) [] : $part->toolResult,
                        ];
                        if ($part->toolCallId !== null && trim($part->toolCallId) !== '') {
                            $funcRespData['id'] = $part->toolCallId;
                        }

                        $parts[] = [
                            'functionResponse' => $funcRespData,
                        ];
                    }
                }
            }

            if (! empty($parts)) {
                $contents[] = [
                    'role' => $role,
                    'parts' => $parts,
                ];
            }
        }

        return $contents;
    }

    /**
     * Translate provider-neutral AiToolDefinition DTOs to Gemini declarations.
     *
     * @param array<int, AiToolDefinition> $tools
     * @return array<int, array<string, mixed>>
     */
    private function translateToolsToGeminiDeclarations(array $tools): array
    {
        if (empty($tools)) {
            return [];
        }

        $declarations = [];
        foreach ($tools as $tool) {
            if ($tool instanceof AiToolDefinition) {
                $decl = [
                    'name' => $tool->name,
                    'description' => $tool->description,
                ];
                if (! empty($tool->inputSchema)) {
                    $decl['parameters'] = $tool->inputSchema;
                }
                $declarations[] = $decl;
            }
        }

        if (empty($declarations)) {
            return [];
        }

        return [
            [
                'functionDeclarations' => $declarations,
            ],
        ];
    }

    private function safeResponseMetadata(mixed $data): array
    {
        $data = is_array($data) ? $data : [];

        return array_filter([
            'model_version' => isset($data['modelVersion']) ? (string) $data['modelVersion'] : null,
            'response_id' => isset($data['responseId']) ? (string) $data['responseId'] : null,
            'finish_reason' => data_get($data, 'candidates.0.finishReason'),
        ], fn ($value) => $value !== null);
    }

    /** @return array{code: ?string, message: string} */
    private function providerError(mixed $json, string $body): array
    {
        $error = is_array($json) && is_array($json['error'] ?? null) ? $json['error'] : [];

        return [
            'code' => isset($error['status']) ? (string) $error['status'] : (isset($error['code']) ? (string) $error['code'] : null),
            'message' => (string) ($error['message'] ?? $body),
        ];
    }

    private function finalizeProviderAttempt(
        AiProviderCall $preparedAttempt,
        string $status,
        ?int $httpStatus,
        ?int $latencyMs,
        Carbon $completedAt,
        ?array $usageMetadata = null,
        ?array $responseMetadata = null,
        ?string $actualModel = null,
        ?string $responseId = null,
        ?string $errorCode = null,
        ?string $errorMessage = null,
    ): void {
        ($this->providerCallRecorder ??= app(GeminiProviderCallRecorder::class))->finalize(
            $preparedAttempt,
            $status,
            $httpStatus,
            $latencyMs,
            $completedAt,
            $usageMetadata,
            $responseMetadata,
            $actualModel,
            $responseId,
            $errorCode,
            $errorMessage,
        );
    }

    private function isExplicitCredentialInvalidError(int $httpStatus, string $body): bool
    {
        if ($httpStatus === 401) {
            return true;
        }

        $upperBody = strtoupper($body);

        return str_contains($upperBody, 'API_KEY_INVALID')
            || str_contains($upperBody, 'API_KEY_SERVICE_BLOCKED')
            || str_contains($upperBody, 'API_KEY_IP_BLOCKED')
            || str_contains($upperBody, 'API_KEY_HTTP_REFERRER_BLOCKED')
            || str_contains($upperBody, 'API_KEY_EXPIRED')
            || str_contains($upperBody, 'API_KEY_REVOKED')
            || str_contains($upperBody, 'API_KEY_DELETED')
            || str_contains($upperBody, 'API KEY NOT VALID')
            || str_contains($upperBody, 'API KEY EXPIRED')
            || str_contains($upperBody, 'CONSUMER_INVALID');
    }
}
