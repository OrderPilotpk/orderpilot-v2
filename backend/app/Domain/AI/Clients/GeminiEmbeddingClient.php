<?php

namespace App\Domain\AI\Clients;

use App\Domain\AI\Accounting\AiSpendAuthorizationDeniedException;
use App\Domain\AI\Accounting\AiSpendAuthorizationService;
use App\Domain\AI\Accounting\AiSpendReservationSettlementService;
use App\Domain\AI\Financial\AiProviderCallFinancializer;
use App\Domain\AI\Financial\ManagedFeePolicyResolver;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Pricing\ProviderCallPricingService;
use App\Domain\AI\Runtime\BusinessAiCredentialResolver;
use App\Domain\AI\Runtime\BusinessApiCredentialRequiredException;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiCredential;
use App\Models\BusinessAiSetting;
use App\Services\SensitiveDataRedactor;
use Carbon\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiEmbeddingClient
{
    public const VECTOR_DIMENSION = 768;
    public const DEFAULT_MODEL = 'gemini-embedding-001';
    public const BATCH_SIZE = 20;

    public const TASK_RETRIEVAL_DOCUMENT = 'RETRIEVAL_DOCUMENT';
    public const TASK_RETRIEVAL_QUERY = 'RETRIEVAL_QUERY';

    public const MAX_INPUT_TOKENS_PER_TEXT = 2048;

    protected static ?bool $testModeSemanticFallback = null;

    public static function enableTestSemanticFallback(?bool $enable = true): void
    {
        self::$testModeSemanticFallback = $enable;
    }

    public static function isTestSemanticFallbackEnabled(): bool
    {
        if (!app()->runningUnitTests()) {
            return false;
        }
        if (self::$testModeSemanticFallback !== null) {
            return self::$testModeSemanticFallback;
        }
        return (bool) Config::get('ai.test_semantic_fallback', false);
    }

    public function __construct(
        private ?string $apiKey = null,
        private string $model = self::DEFAULT_MODEL,
        private int $timeout = 10,
        private ?BusinessAiCredentialResolver $credentialResolver = null,
        private ?AiSpendAuthorizationService $spendAuth = null,
    ) {
        $this->apiKey = $apiKey ?: (string) (Config::get('ai.gemini.api_key') ?? '');
        $this->credentialResolver = $credentialResolver ?? app(BusinessAiCredentialResolver::class);
        $this->spendAuth = $spendAuth ?? app(AiSpendAuthorizationService::class);
    }

    /**
     * Generate embedding result for a single text.
     *
     * @return array{vector: array<float>, provider: string, model: string, dimension: int}
     */
    public function embedResult(string $text, ?string $businessId = null, string $taskType = self::TASK_RETRIEVAL_DOCUMENT): array
    {
        $batch = $this->batchEmbedResults([$text], $businessId, $taskType);
        return $batch[0];
    }

    /**
     * Generate 768-dimensional vector embedding for a single text.
     *
     * @return array<float>
     */
    public function embed(string $text, ?string $businessId = null, string $taskType = self::TASK_RETRIEVAL_DOCUMENT): array
    {
        return $this->embedResult($text, $businessId, $taskType)['vector'];
    }

    /**
     * Generate embeddings for multiple texts using bounded batch requests.
     *
     * @param array<int, string> $texts
     * @return array<int, array{vector: array<float>, provider: string, model: string, dimension: int}>
     */
    public function batchEmbedResults(array $texts, ?string $businessId = null, string $taskType = self::TASK_RETRIEVAL_DOCUMENT): array
    {
        if (empty($texts)) {
            return [];
        }

        $business = $businessId ? Business::find($businessId) : null;
        $aiSetting = $business ? $business->aiSetting : null;
        $providerMode = $aiSetting?->provider_mode ?: BusinessAiSetting::PROVIDER_MODE_MANAGED;

        // If AI is explicitly disabled for business, fail closed immediately
        if ($business && isset($business->ai_enabled) && !$business->ai_enabled) {
            throw new \RuntimeException('AI_DISABLED: AI is explicitly disabled for this business.');
        }

        // Determine API key
        if ($providerMode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API) {
            $activeApiKey = $this->credentialResolver->resolve($businessId);
        } else {
            $activeApiKey = $this->apiKey ?: (string) (Config::get('ai.gemini.api_key') ?? '');
        }

        // Production fail closed on missing credentials. Test-only deterministic semantic vector is allowed solely if explicitly enabled.
        if (empty($activeApiKey)) {
            if (self::isTestSemanticFallbackEnabled()) {
                return array_map(fn($t) => [
                    'vector' => $this->generateLocalSemanticVector($t),
                    'provider' => 'local_semantic',
                    'model' => 'semantic_ngram_768',
                    'dimension' => self::VECTOR_DIMENSION,
                ], $texts);
            }
            throw new \RuntimeException('AI_CREDENTIALS_MISSING: No valid embedding API key configured.');
        }

        // Bounded batching: process chunks in slices of BATCH_SIZE
        $allResults = [];
        $chunks = array_chunk($texts, self::BATCH_SIZE);

        foreach ($chunks as $chunkSlice) {
            $batchResults = $this->executeBatchRequest($chunkSlice, $activeApiKey, $businessId, $providerMode, $taskType);
            foreach ($batchResults as $res) {
                $allResults[] = $res;
            }
        }

        return $allResults;
    }

    /**
     * Execute a single batch embedding request against Gemini API.
     *
     * @param array<int, string> $texts
     * @return array<int, array{vector: array<float>, provider: string, model: string, dimension: int}>
     */
    private function executeBatchRequest(array $texts, string $apiKey, ?string $businessId, string $providerMode, string $taskType = self::TASK_RETRIEVAL_DOCUMENT): array
    {
        $count = count($texts);
        $context = $businessId ? new AiProviderCallContext($businessId, null, null, $providerMode, null, null, $this->model) : null;
        $reservationId = null;

        // Managed Spend Authorization with scoped maximum token estimate for this batch attempt
        if ($businessId && $providerMode === BusinessAiSetting::PROVIDER_MODE_MANAGED) {
            $estimatedMaxTokens = $count * self::MAX_INPUT_TOKENS_PER_TEXT;
            $billingSetting = BusinessAiBillingSetting::query()->where('business_id', $businessId)->first();
            if ($billingSetting && $billingSetting->isValidManagedConfiguration()) {
                $auth = $this->spendAuth->authorize($context, $this->model, $estimatedMaxTokens);
                if (!$auth->authorized) {
                    throw new AiSpendAuthorizationDeniedException($auth);
                }
                $reservationId = $auth->reservationId;
                $context = $context->withReservation($reservationId);
            } elseif ($billingSetting && $billingSetting->hard_stop_enabled) {
                $auth = $this->spendAuth->authorize($context, $this->model, $estimatedMaxTokens);
                throw new AiSpendAuthorizationDeniedException($auth);
            }
        }

        // Record prepared attempt in ai_provider_calls if business context is present
        $call = null;
        $startedAt = Carbon::now();
        if ($businessId && $context) {
            $call = AiProviderCall::create([
                'business_id' => $businessId,
                'spend_reservation_id' => $reservationId,
                'provider' => 'gemini',
                'call_type' => $count === 1 ? 'embed_content' : 'batch_embed_contents',
                'provider_mode' => $providerMode,
                'requested_model' => $this->model,
                'status' => AiProviderCall::STATUS_PREPARED,
                'metering_state' => AiProviderCall::METERING_STATE_PREPARED,
                'cost_status' => 'pending',
                'financial_status' => 'pending',
                'started_at' => $startedAt,
            ]);
        }

        $startTime = microtime(true);
        $url = $count === 1
            ? "https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:embedContent"
            : "https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:batchEmbedContents";

        $payload = $count === 1
            ? [
                'model' => "models/{$this->model}",
                'content' => [
                    'parts' => [['text' => $texts[0]]],
                ],
                'taskType' => $taskType,
                'outputDimensionality' => self::VECTOR_DIMENSION,
            ]
            : [
                'requests' => array_map(fn($t) => [
                    'model' => "models/{$this->model}",
                    'content' => [
                        'parts' => [['text' => $t]],
                    ],
                    'taskType' => $taskType,
                    'outputDimensionality' => self::VECTOR_DIMENSION,
                ], $texts),
            ];

        try {
            $response = Http::timeout($this->timeout)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                    'x-goog-api-key' => $apiKey,
                ])
                ->post($url, $payload);

            $latencyMs = (int) ((microtime(true) - $startTime) * 1000);
            $completedAt = Carbon::now();
            $httpStatus = $response->status();

            if (!$response->successful()) {
                $errorBody = $response->body();
                $sanitized = SensitiveDataRedactor::redact($errorBody);
                $this->finalizeCall($call, 'failed', $httpStatus, $latencyMs, $completedAt, null, null, null, (string) $httpStatus, $sanitized);

                if ($providerMode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API && $this->isCredentialInvalid($httpStatus, $errorBody)) {
                    $this->credentialResolver->markInvalid($businessId);
                }

                throw new \RuntimeException("Gemini embedding API request failed [{$httpStatus}]: {$sanitized}");
            }

            $data = $response->json();
            $vectors = [];

            if ($count === 1) {
                $vals = $data['embedding']['values'] ?? null;
                if (!is_array($vals) || count($vals) !== self::VECTOR_DIMENSION) {
                    $this->finalizeCall($call, 'failed', $httpStatus, $latencyMs, $completedAt, null, null, null, 'MALFORMED_RESPONSE', 'Invalid embedding vector dimension');
                    throw new \RuntimeException("MALFORMED_EMBEDDING_RESPONSE: Expected " . self::VECTOR_DIMENSION . " dimensions.");
                }
                $vectors[] = $vals;
            } else {
                $embeddings = $data['embeddings'] ?? null;
                if (!is_array($embeddings) || count($embeddings) !== $count) {
                    $this->finalizeCall($call, 'failed', $httpStatus, $latencyMs, $completedAt, null, null, null, 'BATCH_COUNT_MISMATCH', 'Batch response count mismatch');
                    throw new \RuntimeException("MALFORMED_EMBEDDING_BATCH_RESPONSE: Expected {$count} embeddings, received " . (is_array($embeddings) ? count($embeddings) : 0));
                }

                foreach ($embeddings as $idx => $emb) {
                    $vals = $emb['values'] ?? null;
                    if (!is_array($vals) || count($vals) !== self::VECTOR_DIMENSION) {
                        $this->finalizeCall($call, 'failed', $httpStatus, $latencyMs, $completedAt, null, null, null, 'MALFORMED_VECTOR', "Invalid vector at index {$idx}");
                        throw new \RuntimeException("MALFORMED_EMBEDDING_BATCH_RESPONSE: Invalid vector at index {$idx}");
                    }
                    $vectors[] = $vals;
                }
            }

            $usage = $data['usageMetadata'] ?? null;
            $hasUsage = is_array($usage) && isset($usage['promptTokenCount']) && is_numeric($usage['promptTokenCount']);

            // Finalize provider call
            $this->finalizeCall($call, 'success', $httpStatus, $latencyMs, $completedAt, $usage, null, $this->model);

            if (!$hasUsage && $providerMode === BusinessAiSetting::PROVIDER_MODE_MANAGED) {
                throw new \RuntimeException("INCOMPLETE_PROVIDER_METERING: Provider response omitted usageMetadata.promptTokenCount. Embedding cannot be verified for managed spend settlement.");
            }

            return array_map(fn($v) => [
                'vector' => $v,
                'provider' => 'gemini',
                'model' => $this->model,
                'dimension' => self::VECTOR_DIMENSION,
            ], $vectors);

        } catch (\Throwable $e) {
            if ($call && $call->metering_state !== AiProviderCall::METERING_STATE_FINALIZED && $call->metering_state !== AiProviderCall::METERING_STATE_INCOMPLETE) {
                $latencyMs = (int) ((microtime(true) - $startTime) * 1000);
                $this->finalizeCall($call, 'failed', null, $latencyMs, Carbon::now(), null, null, null, 'EXCEPTION', SensitiveDataRedactor::redact($e->getMessage()));
            }

            throw $e;
        }
    }

    private function finalizeCall(
        ?AiProviderCall $call,
        string $status,
        ?int $httpStatus,
        ?int $latencyMs,
        Carbon $completedAt,
        ?array $usageMetadata = null,
        ?array $responseMetadata = null,
        ?string $actualModel = null,
        ?string $errorCode = null,
        ?string $errorMessage = null
    ): void {
        if (!$call || $call->metering_state === AiProviderCall::METERING_STATE_FINALIZED) {
            return;
        }

        $hasAuthoritativeUsage = is_array($usageMetadata)
            && isset($usageMetadata['promptTokenCount'])
            && is_numeric($usageMetadata['promptTokenCount']);

        if ($status === 'success' && !$hasAuthoritativeUsage) {
            // Incomplete metering: provider returned successful response but omitted authoritative token counts.
            // Do NOT fabricate zero usage or finalize financial settlement as zero.
            $call->forceFill([
                'status' => AiProviderCall::STATUS_SUCCESS,
                'metering_state' => AiProviderCall::METERING_STATE_INCOMPLETE,
                'failure_stage' => 'missing_usage',
                'http_status' => $httpStatus,
                'latency_ms' => $latencyMs,
                'raw_usage_metadata' => $usageMetadata,
                'raw_response_metadata' => $responseMetadata,
                'actual_model' => $actualModel,
                'cost_status' => 'unresolved',
                'financial_status' => 'pending',
                'financial_error' => 'Authoritative promptTokenCount missing from provider response.',
                'input_tokens' => null,
                'total_tokens' => null,
                'provider_cost_usd' => null,
                'provider_cost_pkr' => null,
                'managed_service_fee_pkr' => null,
                'billable_ai_total_pkr' => null,
                'completed_at' => $completedAt,
            ])->save();

            return;
        }

        $values = [
            'status' => $status,
            'metering_state' => AiProviderCall::METERING_STATE_FINALIZED,
            'failure_stage' => $status === AiProviderCall::STATUS_FAILED ? 'provider_failed' : null,
            'http_status' => $httpStatus,
            'provider_error_code' => $errorCode ? mb_substr($errorCode, 0, 1000) : null,
            'provider_error_message' => $errorMessage ? mb_substr($errorMessage, 0, 1000) : null,
            'latency_ms' => $latencyMs,
            'raw_usage_metadata' => $usageMetadata,
            'raw_response_metadata' => $responseMetadata,
            'actual_model' => $actualModel,
            'completed_at' => $completedAt,
        ];

        if ($hasAuthoritativeUsage) {
            $promptTokens = (int) $usageMetadata['promptTokenCount'];
            $values['input_tokens'] = $promptTokens;
            $values['total_tokens'] = $promptTokens;
        }

        try {
            $call->forceFill($values)->save();
            $feeSnapshot = app(ManagedFeePolicyResolver::class)->snapshot($call->business_id, $call->provider_mode);
            $call->forceFill([
                'managed_fee_mode_snapshot' => $feeSnapshot['mode'],
                'managed_fee_percent_snapshot' => $feeSnapshot['percent'],
            ])->save();
            app(ProviderCallPricingService::class)->price($call);
            $call = $call->refresh();
            app(AiProviderCallFinancializer::class)->financialize($call);
            app(AiSpendReservationSettlementService::class)->settleForProviderCall($call->refresh());
        } catch (\Throwable $e) {
            Log::warning('Embedding provider call finalization warning: ' . SensitiveDataRedactor::redact($e->getMessage()));
        }
    }

    private function isCredentialInvalid(int $httpStatus, string $body): bool
    {
        if ($httpStatus === 401) {
            return true;
        }
        $upper = strtoupper($body);
        return str_contains($upper, 'API_KEY_INVALID')
            || str_contains($upper, 'API_KEY_SERVICE_BLOCKED')
            || str_contains($upper, 'CONSUMER_INVALID');
    }

    public function generateLocalSemanticVector(string $text): array
    {
        $dim = self::VECTOR_DIMENSION;
        $vector = array_fill(0, $dim, 0.0);

        $clean = mb_strtolower(trim($text), 'UTF-8');
        $words = preg_split('/[\s,\.\?!;:\(\)\-_]+/u', $clean, -1, PREG_SPLIT_NO_EMPTY);

        if (empty($words)) {
            return $vector;
        }

        $stopWords = ['is', 'in', 'and', 'the', 'to', 'for', 'of', 'hai', 'ho', 'ko', 'ka', 'ki', 'se', 'mein', 'side'];

        foreach ($words as $w) {
            $weight = in_array($w, $stopWords, true) ? 0.2 : (mb_strlen($w, 'UTF-8') > 4 ? 2.5 : 1.0);
            $idx = abs(crc32($w)) % $dim;
            $vector[$idx] += $weight;
        }

        $wordCount = count($words);
        for ($i = 0; $i < $wordCount - 1; $i++) {
            $bi = $words[$i] . '_' . $words[$i + 1];
            $idx = abs(crc32($bi)) % $dim;
            $vector[$idx] += 2.0;
        }

        $norm = 0.0;
        for ($i = 0; $i < $dim; $i++) {
            $norm += $vector[$i] * $vector[$i];
        }

        if ($norm > 0) {
            $sqrtNorm = sqrt($norm);
            for ($i = 0; $i < $dim; $i++) {
                $vector[$i] = round($vector[$i] / $sqrtNorm, 6);
            }
        }

        return $vector;
    }
}
