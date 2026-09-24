<?php

namespace App\Domain\AI\Clients;

use App\Domain\AI\Accounting\AiSpendAuthorizationDeniedException;
use App\Domain\AI\Accounting\AiSpendAuthorizationService;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Metering\GeminiProviderCallRecorder;
use App\Services\SensitiveDataRedactor;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiLlmClient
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

    public function __construct(
        ?string $apiKey = null,
        ?string $model = null,
        ?float $temperature = null,
        ?int $timeout = null,
        ?GeminiProviderCallRecorder $providerCallRecorder = null,
    ) {
        $this->apiKey = $apiKey ?: (string) (Config::get('ai.gemini.api_key') ?: env('GEMINI_API_KEY', ''));
        $this->model = $model ?: (string) Config::get('ai.gemini.model', 'gemini-3.6-flash');
        $this->temperature = $temperature !== null ? $temperature : (float) Config::get('ai.gemini.temperature', 0.2);
        $this->timeout = $timeout ?: (int) Config::get('ai.gemini.timeout', 30);
        $this->providerCallRecorder = $providerCallRecorder;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    /** @return array<int, string> */
    public function getRuntimeCandidateModels(): array
    {
        return array_values(array_unique([$this->model, ...self::FALLBACK_MODELS]));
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
     * @param  array<int, array<string, mixed>>  $contents
     * @param  array<int, array<string, mixed>>  $tools
     * @return array{text: ?string, function_calls: array<int, array{name: string, args: array<string, mixed>}>, raw_content: ?array<string, mixed>, raw_response: array<string, mixed>, http_status: int, latency_ms: int}
     */
    public function generateContent(
        array $contents,
        array $tools = [],
        ?string $systemInstruction = null,
        ?AiProviderCallContext $meteringContext = null,
    ): array {
        if (empty($this->apiKey)) {
            if (app()->environment('testing') || Http::isFaking()) {
                $this->apiKey = 'testing_dummy_gemini_api_key';
            } else {
                throw new \RuntimeException('GEMINI_API_KEY is missing or empty. Live Gemini execution requires a valid API key.');
            }
        }

        $candidateModels = $this->getRuntimeCandidateModels();
        $candidateIndex = 0;
        $activeModel = $candidateModels[$candidateIndex];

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

        if (! empty($tools)) {
            $payload['tools'] = $tools;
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
                    if ($meteringContext !== null) {
                        $authorization = app(AiSpendAuthorizationService::class)->authorize($meteringContext, $activeModel);
                        if (! $authorization->authorized) {
                            throw new AiSpendAuthorizationDeniedException($authorization);
                        }
                        $attemptContext = $meteringContext->withReservation($authorization->reservationId);
                    }
                    $attemptStartedAt = Carbon::now();
                    $attemptStartTime = microtime(true);
                    $response = Http::timeout($this->timeout)
                        ->withHeaders([
                            'Content-Type' => 'application/json',
                            'Accept' => 'application/json',
                            'x-goog-api-key' => $this->apiKey,
                        ])
                        ->post($url, $payload);

                    $httpStatus = $response->status();
                    $attemptCompletedAt = Carbon::now();
                    $attemptLatencyMs = (int) ((microtime(true) - $attemptStartTime) * 1000);

                    if ($response->successful()) {
                        $data = $response->json();
                        $this->recordProviderAttempt(
                            $attemptContext,
                            $activeModel,
                            $attemptIndex,
                            'success',
                            $httpStatus,
                            $attemptLatencyMs,
                            $attemptStartedAt,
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
                    $this->recordProviderAttempt(
                        $attemptContext,
                        $activeModel,
                        $attemptIndex,
                        'failed',
                        $httpStatus,
                        $attemptLatencyMs,
                        $attemptStartedAt,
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

                    $sanitizedBody = SensitiveDataRedactor::redact($body);
                    Log::error("Gemini API error [{$httpStatus}] on {$activeModel}: {$sanitizedBody}");
                    $lastException = new \RuntimeException("Gemini API request failed with status {$httpStatus}: {$sanitizedBody}");
                    break;
                } catch (ConnectionException $e) {
                    $attemptCompletedAt = Carbon::now();
                    $this->recordProviderAttempt(
                        $attemptContext,
                        $activeModel,
                        $attemptIndex,
                        'failed',
                        null,
                        (int) ((microtime(true) - $attemptStartTime) * 1000),
                        $attemptStartedAt,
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

        $reply = collect(data_get($data, 'candidates.0.content.parts', []))
            ->pluck('text')
            ->filter(fn ($text) => is_string($text) && trim($text) !== '')
            ->implode('');

        $candidate = $data['candidates'][0] ?? null;
        $content = $candidate['content'] ?? null;
        $parts = $content['parts'] ?? [];

        $functionCalls = [];
        foreach ($parts as $part) {
            if (isset($part['functionCall'])) {
                $functionCalls[] = [
                    'name' => (string) ($part['functionCall']['name'] ?? ''),
                    'args' => (array) ($part['functionCall']['args'] ?? []),
                ];
            }
        }

        if (trim($reply) === '' && empty($functionCalls)) {
            throw new \RuntimeException('Gemini returned no usable response text.');
        }

        $text = trim($reply) !== '' ? trim($reply) : null;

        return [
            'text' => $text,
            'function_calls' => $functionCalls,
            'raw_content' => $content,
            'raw_response' => $data,
            'http_status' => $httpStatus,
            'latency_ms' => $callLatencyMs,
        ];
    }

    /** @param array<string, mixed> $data */
    private function safeResponseMetadata(array $data): array
    {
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

    private function recordProviderAttempt(
        ?AiProviderCallContext $context,
        string $requestedModel,
        int $attemptIndex,
        string $status,
        ?int $httpStatus,
        ?int $latencyMs,
        Carbon $startedAt,
        Carbon $completedAt,
        ?array $usageMetadata = null,
        ?array $responseMetadata = null,
        ?string $actualModel = null,
        ?string $responseId = null,
        ?string $errorCode = null,
        ?string $errorMessage = null,
    ): void {
        if ($context === null) {
            return;
        }

        ($this->providerCallRecorder ??= app(GeminiProviderCallRecorder::class))->record(
            $context,
            $requestedModel,
            $attemptIndex,
            $status,
            $httpStatus,
            $latencyMs,
            $startedAt,
            $completedAt,
            $usageMetadata,
            $responseMetadata,
            $actualModel,
            $responseId,
            $errorCode,
            $errorMessage,
        );
    }
}
