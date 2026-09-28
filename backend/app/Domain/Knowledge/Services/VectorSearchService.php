<?php

namespace App\Domain\Knowledge\Services;

use App\Domain\AI\Clients\GeminiEmbeddingClient;
use App\Models\KnowledgeChunk;
use App\Services\SensitiveDataRedactor;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

class VectorSearchService
{
    public const VECTOR_DIMENSION = 768;
    public const MAX_QUERY_CHARS = 4000;

    public function __construct(
        private ?GeminiEmbeddingClient $embeddingClient = null
    ) {
        $this->embeddingClient = $embeddingClient ?? app(GeminiEmbeddingClient::class);
    }

    public function getEmbeddingProvider(?string $businessId = null): string
    {
        return empty(Config::get('ai.gemini.api_key')) && GeminiEmbeddingClient::isTestSemanticFallbackEnabled()
            ? 'local_semantic'
            : 'gemini';
    }

    public function getEmbeddingModel(?string $businessId = null): string
    {
        return empty(Config::get('ai.gemini.api_key')) && GeminiEmbeddingClient::isTestSemanticFallbackEnabled()
            ? 'semantic_ngram_768'
            : GeminiEmbeddingClient::DEFAULT_MODEL;
    }

    /**
     * Generate structured embedding contract with explicit provider, model, and dimension.
     *
     * @return array{vector: array<float>, provider: string, model: string, dimension: int}
     */
    public function generateEmbeddingResult(string $text, ?string $businessId = null): array
    {
        $boundedText = mb_substr(trim($text), 0, self::MAX_QUERY_CHARS, 'UTF-8');
        return $this->embeddingClient->embedResult($boundedText, $businessId, GeminiEmbeddingClient::TASK_RETRIEVAL_QUERY);
    }

    /**
     * Generate 768-dimensional vector embedding for given text.
     */
    public function generateEmbedding(string $text, ?string $businessId = null): array
    {
        return $this->generateEmbeddingResult($text, $businessId)['vector'];
    }

    /**
     * Perform business-scoped vector similarity search.
     * Guaranteed to NEVER mutate stored database records during read queries.
     * Guaranteed to keep Generation A searchable while Generation B is processing.
     */
    public function search(
        string $businessId,
        string $query,
        int $limit = 5,
        ?array $queryEmbedding = null,
        float $minSimilarity = 0.10
    ): array {
        $boundedQuery = mb_substr(trim($query), 0, self::MAX_QUERY_CHARS, 'UTF-8');
        if (empty($boundedQuery)) {
            return [];
        }

        try {
            $embeddingResult = $queryEmbedding ? null : $this->generateEmbeddingResult($boundedQuery, $businessId);
        } catch (\Throwable $e) {
            $redacted = SensitiveDataRedactor::redact($e->getMessage());
            Log::warning('VectorSearchService query embedding failed, failing closed: ' . $redacted);
            return [];
        }

        $vector = $queryEmbedding ?: ($embeddingResult['vector'] ?? []);
        $currentProvider = $embeddingResult['provider'] ?? $this->getEmbeddingProvider($businessId);
        $currentModel = $embeddingResult['model'] ?? $this->getEmbeddingModel($businessId);

        // Fetch candidate chunks strictly belonging to current active generation of supported ready sources for this tenant
        $chunks = KnowledgeChunk::query()
            ->join('knowledge_sources', 'knowledge_chunks.source_id', '=', 'knowledge_sources.id')
            ->where('knowledge_chunks.business_id', $businessId)
            ->where('knowledge_sources.business_id', $businessId)
            ->where('knowledge_sources.type', '!=', 'document')
            ->whereNotNull('knowledge_sources.current_generation_id')
            ->whereColumn('knowledge_chunks.generation_id', 'knowledge_sources.current_generation_id')
            ->whereIn('knowledge_sources.status', ['ready', 'indexing', 'processing'])
            ->select('knowledge_chunks.*')
            ->with('source')
            ->get();

        $scoredChunks = [];

        foreach ($chunks as $chunk) {
            // Strict defense-in-depth: chunk MUST belong to business, source must be supported & ready/indexing, and generation must match current_generation_id
            if (
                !$chunk->source
                || (string) $chunk->source->business_id !== (string) $businessId
                || $chunk->source->type === 'document'
                || !in_array($chunk->source->status, ['ready', 'indexing', 'processing'], true)
                || empty($chunk->source->current_generation_id)
                || (string) $chunk->generation_id !== (string) $chunk->source->current_generation_id
            ) {
                continue;
            }

            $chunkEmbedding = $chunk->embedding;
            if (empty($chunkEmbedding) || !is_array($chunkEmbedding) || count($chunkEmbedding) !== self::VECTOR_DIMENSION) {
                continue;
            }

            // Incompatible embedding space protection: calculate vector similarity ONLY when provider and model match identically.
            // Old generations embedded with different models/providers fail closed and are excluded from search.
            $chunkProvider = $chunk->embedding_provider ?: 'local_semantic';
            $chunkModel = $chunk->embedding_model ?: 'semantic_ngram_768';

            if ($chunkProvider !== $currentProvider || $chunkModel !== $currentModel) {
                continue;
            }

            $score = $this->cosineSimilarity($vector, $chunkEmbedding);

            if ($score >= $minSimilarity) {
                $scoredChunks[] = [
                    'id' => $chunk->id,
                    'source_id' => $chunk->source_id,
                    'source_type' => 'vector_chunk',
                    'title' => $chunk->metadata['title'] ?? 'Knowledge Base Document',
                    'content' => $chunk->content,
                    'score' => round($score, 4),
                    'chunk_index' => $chunk->chunk_index,
                ];
            }
        }

        // Sort by similarity score descending
        usort($scoredChunks, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_slice($scoredChunks, 0, $limit);
    }

    /**
     * Compute lexical token overlap when vector spaces mismatch.
     */
    private function calculateLexicalSimilarity(string $query, string $content): float
    {
        $qTokens = array_filter(preg_split('/\s+/u', mb_strtolower(trim($query), 'UTF-8')));
        if (empty($qTokens)) return 0.0;

        $lowerContent = mb_strtolower($content, 'UTF-8');
        $matches = 0;
        foreach ($qTokens as $token) {
            if (mb_strlen($token, 'UTF-8') > 2 && str_contains($lowerContent, $token)) {
                $matches++;
            }
        }

        return round($matches / count($qTokens), 4);
    }

    /**
     * Compute Cosine Similarity between two vector arrays:
     * cos(theta) = dot_product(A, B) / (norm(A) * norm(B))
     */
    public function cosineSimilarity(array $vecA, array $vecB): float
    {
        $len = min(count($vecA), count($vecB));
        if ($len === 0) return 0.0;

        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;

        for ($i = 0; $i < $len; $i++) {
            $a = (float) $vecA[$i];
            $b = (float) $vecB[$i];
            $dot += $a * $b;
            $normA += $a * $a;
            $normB += $b * $b;
        }

        if ($normA <= 0.0 || $normB <= 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($normA) * sqrt($normB));
    }
}
