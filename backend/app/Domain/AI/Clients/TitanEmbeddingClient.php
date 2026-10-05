<?php

namespace App\Domain\AI\Clients;

use App\Domain\AI\Accounting\AiSpendAuthorizationDeniedException;
use App\Domain\AI\Accounting\AiSpendAuthorizationService;
use App\Domain\AI\Contracts\AiEmbeddingClient;
use App\Domain\AI\DTOs\AiEmbeddingResult;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Services\SensitiveDataRedactor;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\Exception\AwsException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

class TitanEmbeddingClient implements AiEmbeddingClient
{
    public const DEFAULT_MODEL = 'amazon.titan-embed-text-v2:0';

    public const DEFAULT_DIMENSION = 1024;

    private string $region;

    private string $model;

    private int $dimension;

    private bool $normalize;

    private int $concurrency;

    private mixed $bedrockClient;

    private ?AiSpendAuthorizationService $spendAuth = null;

    public function __construct(
        mixed $bedrockClient = null,
        ?string $model = null,
        ?int $dimension = null,
        ?bool $normalize = null,
        ?int $concurrency = null,
        ?string $region = null,
        ?AiSpendAuthorizationService $spendAuth = null,
    ) {
        $this->region = $region ?: (string) Config::get('ai.bedrock.region', 'ap-south-1');
        $this->model = $model ?: (string) Config::get('ai.bedrock.embedding_model', self::DEFAULT_MODEL);
        $this->dimension = $dimension ?: (int) Config::get('ai.bedrock.embedding_dimension', self::DEFAULT_DIMENSION);
        $this->normalize = $normalize !== null ? $normalize : (bool) Config::get('ai.bedrock.embedding_normalize', true);
        $this->concurrency = $concurrency ?: (int) Config::get('ai.bedrock.embedding_concurrency', 5);
        $this->bedrockClient = $bedrockClient;
        $this->spendAuth = $spendAuth ?? app(AiSpendAuthorizationService::class);
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getDimension(): int
    {
        return $this->dimension;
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

    public function embedResult(string $text, ?string $businessId = null, string $taskType = 'RETRIEVAL_DOCUMENT'): AiEmbeddingResult
    {
        $batch = $this->batchEmbedResults([$text], $businessId, $taskType);

        return $batch[0];
    }

    /**
     * Generate embeddings for multiple texts using Titan InvokeModel.
     * Bounded concurrency (max 5 in-flight requests) with ordering preserved.
     *
     * @param  array<int, string>  $texts
     * @return array<int, AiEmbeddingResult>
     */
    public function batchEmbedResults(array $texts, ?string $businessId = null, string $taskType = 'RETRIEVAL_DOCUMENT'): array
    {
        if (empty($texts)) {
            return [];
        }

        if ($businessId) {
            $business = Business::find($businessId);
            if ($business && isset($business->ai_enabled) && ! $business->ai_enabled) {
                throw new \RuntimeException('AI_DISABLED: AI is explicitly disabled for this business.');
            }
        }

        $effectiveConcurrency = min(5, max(1, (int) $this->concurrency));
        $indexedTexts = array_values($texts);
        $allResults = array_fill(0, count($indexedTexts), null);
        $slices = array_chunk(array_keys($indexedTexts), $effectiveConcurrency);

        foreach ($slices as $indexSlice) {
            $promises = [];
            foreach ($indexSlice as $idx) {
                $text = $indexedTexts[$idx];
                $promises[$idx] = \GuzzleHttp\Promise\Create::promiseFor(null)->then(function () use ($text, $businessId) {
                    return $this->executeSingleRequestWithRetry($text, $businessId);
                });
            }

            $settled = \GuzzleHttp\Promise\Utils::settle($promises)->wait();
            foreach ($settled as $idx => $resultInfo) {
                if ($resultInfo['state'] === 'fulfilled') {
                    $allResults[$idx] = $resultInfo['value'];
                } else {
                    $reason = $resultInfo['reason'];
                    throw $reason instanceof \Throwable ? $reason : new \RuntimeException('Titan embedding request rejected');
                }
            }
        }

        return $allResults;
    }

    /**
     * Execute a single Titan InvokeModel request with bounded retries for transient errors.
     */
    private function executeSingleRequestWithRetry(string $text, ?string $businessId): AiEmbeddingResult
    {
        $maxRetries = 3;
        $attempt = 0;

        while (true) {
            $attempt++;
            try {
                return $this->executeSingleRequest($text, $businessId);
            } catch (\Throwable $e) {
                $statusCode = $e instanceof AwsException ? (int) $e->getStatusCode() : 0;
                $isTransient = in_array($statusCode, [429, 500, 502, 503, 504], true);

                if ($isTransient && $attempt <= $maxRetries) {
                    $backoffMs = (int) (pow(2, $attempt) * 100 + rand(10, 50));
                    usleep($backoffMs * 1000);
                    continue;
                }

                throw $e;
            }
        }
    }

    /**
     * Execute a single Titan InvokeModel request and log telemetry.
     */
    private function executeSingleRequest(string $text, ?string $businessId): AiEmbeddingResult
    {
        $providerMode = 'managed';
        $context = $businessId ? new AiProviderCallContext($businessId, null, null, $providerMode, null, null, $this->model) : null;

        // Authorize managed runtime
        if ($businessId && $context) {
            $estimatedTokens = (int) (mb_strlen($text, 'UTF-8') / 3);
            $auth = $this->spendAuth->authorizeManagedRuntime($context, $this->model, max(10, $estimatedTokens));
            if (! $auth->authorized) {
                throw new AiSpendAuthorizationDeniedException($auth);
            }
        }

        // Record prepared attempt in ai_provider_calls
        $call = null;
        $startedAt = Carbon::now();
        if ($businessId && $context) {
            $call = AiProviderCall::create([
                'business_id' => $businessId,
                'provider' => 'bedrock',
                'call_type' => 'embedding',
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
        $payload = [
            'inputText' => $text,
            'dimensions' => $this->dimension,
            'normalize' => $this->normalize,
        ];

        try {
            $client = $this->getClient();
            $result = $client->invokeModel([
                'modelId' => $this->model,
                'contentType' => 'application/json',
                'accept' => 'application/json',
                'body' => json_encode($payload),
            ]);

            $latencyMs = (int) ((microtime(true) - $startTime) * 1000);
            $completedAt = Carbon::now();

            $rawBody = (string) $result->get('body');
            $data = json_decode($rawBody, true);

            $httpStatus = (int) ($result->get('@metadata')['statusCode'] ?? 200);

            $embedding = $data['embedding'] ?? null;
            $tokenCount = $data['inputTextTokenCount'] ?? null;

            if (! is_array($embedding) || count($embedding) !== $this->dimension) {
                $this->finalizeCall($call, 'failed', $httpStatus, $latencyMs, $completedAt, null, 'MALFORMED_EMBEDDING_RESPONSE', 'Invalid embedding vector dimension');
                throw new \RuntimeException("MALFORMED_EMBEDDING_RESPONSE: Expected {$this->dimension} dimensions from Titan embedding.");
            }

            foreach ($embedding as $val) {
                if (! is_numeric($val) || ! is_finite((float) $val)) {
                    $this->finalizeCall($call, 'failed', $httpStatus, $latencyMs, $completedAt, null, 'MALFORMED_VECTOR', 'Non-numeric or non-finite float value in vector');
                    throw new \RuntimeException('MALFORMED_EMBEDDING_RESPONSE: Vector contains non-numeric or non-finite values.');
                }
            }

            $hasUsage = is_numeric($tokenCount) && (int) $tokenCount >= 0;

            if (! $hasUsage) {
                $this->finalizeCall($call, 'success', $httpStatus, $latencyMs, $completedAt, null, 'INCOMPLETE_METERING', 'Missing inputTextTokenCount');
                throw new \RuntimeException('INCOMPLETE_PROVIDER_METERING: Titan response omitted inputTextTokenCount. Embedding cannot be verified for managed spend settlement.');
            }

            $inputTokens = (int) $tokenCount;
            $usageMetadata = [
                'inputTextTokenCount' => $inputTokens,
            ];

            $this->finalizeCall($call, 'success', $httpStatus, $latencyMs, $completedAt, $usageMetadata, null, null, $inputTokens);

            return new AiEmbeddingResult(
                vector: array_map('floatval', $embedding),
                provider: 'bedrock',
                model: $this->model,
                dimension: $this->dimension,
            );
        } catch (\Throwable $e) {
            if ($call && $call->metering_state !== AiProviderCall::METERING_STATE_FINALIZED && $call->metering_state !== AiProviderCall::METERING_STATE_INCOMPLETE) {
                $latencyMs = (int) ((microtime(true) - $startTime) * 1000);
                $errorCode = $e instanceof AwsException ? $e->getAwsErrorCode() : null;
                $errorMessage = SensitiveDataRedactor::redact($e->getMessage());
                $this->finalizeCall($call, 'failed', $e instanceof AwsException ? (int) $e->getStatusCode() : 500, $latencyMs, Carbon::now(), null, $errorCode, $errorMessage);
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
        ?string $errorCode = null,
        ?string $errorMessage = null,
        ?int $inputTokens = null,
    ): void {
        if (! $call || $call->metering_state === AiProviderCall::METERING_STATE_FINALIZED) {
            return;
        }

        if ($status === 'success' && $inputTokens === null) {
            $call->forceFill([
                'status' => AiProviderCall::STATUS_SUCCESS,
                'metering_state' => AiProviderCall::METERING_STATE_INCOMPLETE,
                'failure_stage' => 'missing_usage',
                'http_status' => $httpStatus,
                'latency_ms' => $latencyMs,
                'actual_model' => $this->model,
                'cost_status' => 'unresolved',
                'financial_status' => 'pending',
                'financial_error' => 'Authoritative inputTextTokenCount missing from Titan response.',
                'input_tokens' => null,
                'total_tokens' => null,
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
            'actual_model' => $this->model,
            'input_tokens' => $inputTokens,
            'total_tokens' => $inputTokens,
            'cost_status' => 'unresolved',
            'financial_status' => 'pending',
            'completed_at' => $completedAt,
        ];

        try {
            $call->forceFill($values)->save();
        } catch (\Throwable $e) {
            Log::warning('Titan embedding provider call finalization warning: '.SensitiveDataRedactor::redact($e->getMessage()));
        }
    }
}
