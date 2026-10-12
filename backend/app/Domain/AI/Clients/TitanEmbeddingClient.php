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

        if ($this->bedrockClient === null && GeminiEmbeddingClient::isTestSemanticFallbackEnabled()) {
            return array_map(fn ($t) => new AiEmbeddingResult(
                vector: $this->generateLocalSemanticVector($t, $this->dimension),
                provider: 'bedrock',
                model: $this->model,
                dimension: $this->dimension,
            ), $texts);
        }

        $effectiveConcurrency = min(5, max(1, (int) $this->concurrency));
        $indexedTexts = array_values($texts);
        $allResults = array_fill(0, count($indexedTexts), null);
        $slices = array_chunk(array_keys($indexedTexts), $effectiveConcurrency);

        foreach ($slices as $indexSlice) {
            $promises = [];
            foreach ($indexSlice as $idx) {
                $text = $indexedTexts[$idx];
                $promises[$idx] = $this->executeSingleAsyncWithRetry($text, $businessId);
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
     * Execute a single Titan InvokeModel request asynchronously with bounded retries for transient errors.
     */
    private function executeSingleAsyncWithRetry(string $text, ?string $businessId, int $attempt = 1): \GuzzleHttp\Promise\PromiseInterface
    {
        $providerMode = 'managed';
        $context = $businessId ? new AiProviderCallContext($businessId, null, null, $providerMode, null, null, $this->model) : null;

        if ($businessId && $context && $attempt === 1) {
            $estimatedTokens = (int) (mb_strlen($text, 'UTF-8') / 3);
            $auth = $this->spendAuth->authorizeManagedRuntime($context, $this->model, max(10, $estimatedTokens));
            if (! $auth->authorized) {
                throw new AiSpendAuthorizationDeniedException($auth);
            }
        }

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

        $client = $this->getClient();
        $params = [
            'modelId' => $this->model,
            'contentType' => 'application/json',
            'accept' => 'application/json',
            'body' => json_encode($payload),
        ];

        $awsPromise = is_callable([$client, 'invokeModelAsync']) || method_exists($client, 'invokeModelAsync') || method_exists($client, '__call')
            ? $client->invokeModelAsync($params)
            : \GuzzleHttp\Promise\Create::promiseFor(null)->then(fn () => $client->invokeModel($params));

        return $awsPromise->then(
            function ($result) use ($call, $startTime) {
                $latencyMs = (int) ((microtime(true) - $startTime) * 1000);
                $completedAt = Carbon::now();

                $rawBody = null;
                $data = null;
                if (is_array($result)) {
                    $data = $result;
                } elseif (is_object($result)) {
                    $body = null;
                    if (is_callable([$result, 'get']) || method_exists($result, 'get')) {
                        try {
                            $body = $result->get('body');
                        } catch (\Throwable $e) {
                            $body = null;
                        }
                    }
                    if ($body === null && isset($result->body)) {
                        $body = $result->body;
                    }

                    if (is_array($body)) {
                        $data = $body;
                    } elseif (is_string($body)) {
                        $rawBody = $body;
                    } elseif (is_object($body)) {
                        if (is_callable([$body, 'getContents'])) {
                            $rawBody = (string) $body->getContents();
                        } elseif (is_callable([$body, '__toString'])) {
                            $rawBody = (string) $body->__toString();
                        } else {
                            $rawBody = (string) $body;
                        }
                    }
                }

                if ($data === null && $rawBody !== null) {
                    $data = json_decode($rawBody, true);
                }
                if (! is_array($data)) {
                    $data = [];
                }

                $httpStatus = (int) (is_object($result) && method_exists($result, 'get') ? ($result->get('@metadata')['statusCode'] ?? 200) : 200);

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
                $this->finalizeCall($call, 'success', $httpStatus, $latencyMs, $completedAt, ['inputTextTokenCount' => $inputTokens], null, null, $inputTokens);

                return new AiEmbeddingResult(
                    vector: array_map('floatval', $embedding),
                    provider: 'bedrock',
                    model: $this->model,
                    dimension: $this->dimension,
                );
            },
            function (\Throwable $e) use ($text, $businessId, $call, $startTime, $attempt) {
                $statusCode = $e instanceof AwsException ? (int) $e->getStatusCode() : 0;
                $isTransient = in_array($statusCode, [429, 500, 502, 503, 504], true);

                if ($call && $call->metering_state !== AiProviderCall::METERING_STATE_FINALIZED && $call->metering_state !== AiProviderCall::METERING_STATE_INCOMPLETE) {
                    $latencyMs = (int) ((microtime(true) - $startTime) * 1000);
                    $errorCode = $e instanceof AwsException ? $e->getAwsErrorCode() : null;
                    $errorMessage = SensitiveDataRedactor::redact($e->getMessage());
                    $this->finalizeCall($call, 'failed', $statusCode ?: 500, $latencyMs, Carbon::now(), null, $errorCode, $errorMessage);
                }

                if ($isTransient && $attempt < 3) {
                    $backoffMs = (int) (pow(2, $attempt) * 100 + rand(10, 50));
                    usleep($backoffMs * 1000);

                    return $this->executeSingleAsyncWithRetry($text, $businessId, $attempt + 1);
                }

                throw $e;
            }
        );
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

    public function generateLocalSemanticVector(string $text, int $dim = self::DEFAULT_DIMENSION): array
    {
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
            $bi = $words[$i].'_'.$words[$i + 1];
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
