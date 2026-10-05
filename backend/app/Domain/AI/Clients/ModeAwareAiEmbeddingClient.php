<?php

namespace App\Domain\AI\Clients;

use App\Domain\AI\Contracts\AiEmbeddingClient;
use App\Domain\AI\DTOs\AiEmbeddingResult;
use App\Models\Business;
use App\Models\BusinessAiSetting;

class ModeAwareAiEmbeddingClient implements AiEmbeddingClient
{
    public function __construct(
        private ?TitanEmbeddingClient $titanClient = null,
        private ?GeminiEmbeddingClient $geminiClient = null,
    ) {
        $this->titanClient = $titanClient ?? app(TitanEmbeddingClient::class);
        $this->geminiClient = $geminiClient ?? app(GeminiEmbeddingClient::class);
    }

    public function embedResult(string $text, ?string $businessId = null, string $taskType = 'RETRIEVAL_DOCUMENT'): AiEmbeddingResult
    {
        $batch = $this->batchEmbedResults([$text], $businessId, $taskType);

        if (empty($batch)) {
            throw new \RuntimeException('EMBEDDING_FAILED: Provider response was empty.');
        }

        $first = reset($batch);

        return $first instanceof AiEmbeddingResult ? $first : new AiEmbeddingResult(
            vector: $first['vector'],
            provider: $first['provider'],
            model: $first['model'],
            dimension: $first['dimension'],
        );
    }

    /**
     * @param  array<int, string>  $texts
     * @return array<int, AiEmbeddingResult>
     */
    public function batchEmbedResults(array $texts, ?string $businessId = null, string $taskType = 'RETRIEVAL_DOCUMENT'): array
    {
        if (empty($texts)) {
            return [];
        }

        $business = $businessId ? Business::find($businessId) : null;
        $aiSetting = $business ? $business->aiSetting : null;
        $providerMode = $aiSetting?->provider_mode ?: BusinessAiSetting::PROVIDER_MODE_MANAGED;

        if ($providerMode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API) {
            // BYOK -> Direct Gemini using restaurant credentials. FAIL CLOSED on error, no Titan fallback.
            return $this->geminiClient->batchEmbedResults($texts, $businessId, $taskType);
        }

        // Global test fallback is strictly for unconfigured/legacy test businesses
        if (GeminiEmbeddingClient::isTestSemanticFallbackEnabled() && ! $aiSetting) {
            return $this->geminiClient->batchEmbedResults($texts, $businessId, $taskType);
        }

        // Managed -> AWS Bedrock Titan Text Embeddings V2. FAIL CLOSED on error, no Gemini fallback.
        return $this->titanClient->batchEmbedResults($texts, $businessId, $taskType);
    }
}
