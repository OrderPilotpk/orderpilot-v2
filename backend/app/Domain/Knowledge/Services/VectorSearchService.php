<?php

namespace App\Domain\Knowledge\Services;

use App\Domain\AI\Clients\GeminiEmbeddingClient;
use App\Models\KnowledgeChunk;
use App\Services\SensitiveDataRedactor;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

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
        ?float $minSimilarity = null
    ): array {
        $minSimilarity ??= (float) config('knowledge.retrieval.vector_min_similarity');
        $boundedQuery = mb_substr(trim($query), 0, self::MAX_QUERY_CHARS, 'UTF-8');
        if (empty($boundedQuery)) {
            return [];
        }

        try {
            $embeddingResult = $queryEmbedding ? null : $this->generateEmbeddingResult($boundedQuery, $businessId);
        } catch (\Throwable $e) {
            $redacted = SensitiveDataRedactor::redact($e->getMessage());
            Log::warning('VectorSearchService query embedding failed, failing closed: '.$redacted);

            return [];
        }

        $vector = $queryEmbedding ?: ($embeddingResult['vector'] ?? []);
        $currentProvider = $embeddingResult['provider'] ?? $this->getEmbeddingProvider($businessId);
        $currentModel = $embeddingResult['model'] ?? $this->getEmbeddingModel($businessId);

        if (! $this->isValidVector($vector)) {
            return [];
        }

        $finalLimit = min($limit, (int) config('knowledge.retrieval.vector_final_limit'));
        $candidateLimit = (int) config('knowledge.retrieval.vector_candidate_limit');

        if ($this->usesPostgresVectorSearch() && $currentProvider === 'gemini' && $currentModel === GeminiEmbeddingClient::DEFAULT_MODEL) {
            return $this->searchPostgres(
                $businessId,
                $vector,
                $currentProvider,
                $currentModel,
                $candidateLimit,
                $finalLimit,
                $minSimilarity,
            );
        }

        if (DB::connection()->getDriverName() !== 'sqlite') {
            return [];
        }

        // SQLite is a deterministic unit-test fallback only. Production PostgreSQL
        // uses the bounded database-side path above.
        $chunks = KnowledgeChunk::query()
            ->join('knowledge_sources', 'knowledge_chunks.source_id', '=', 'knowledge_sources.id')
            ->where('knowledge_chunks.business_id', $businessId)
            ->where('knowledge_sources.business_id', $businessId)
            ->whereIn('knowledge_sources.type', ['website', 'manual', 'faq'])
            ->whereNotNull('knowledge_sources.current_generation_id')
            ->whereColumn('knowledge_chunks.generation_id', 'knowledge_sources.current_generation_id')
            ->select('knowledge_chunks.*')
            ->with('source')
            ->get();

        $scoredChunks = [];

        foreach ($chunks as $chunk) {
            // Strict defense-in-depth: chunk MUST belong to business, source must be supported & ready/indexing, and generation must match current_generation_id
            if (
                ! $chunk->source
                || (string) $chunk->source->business_id !== (string) $businessId
                || ! in_array($chunk->source->type, ['website', 'manual', 'faq'], true)
                || empty($chunk->source->current_generation_id)
                || (string) $chunk->generation_id !== (string) $chunk->source->current_generation_id
            ) {
                continue;
            }

            $chunkEmbedding = $chunk->embedding;
            if (empty($chunkEmbedding) || ! is_array($chunkEmbedding) || count($chunkEmbedding) !== self::VECTOR_DIMENSION) {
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
                    'source_type' => 'knowledge_chunk',
                    'origin' => 'knowledge_chunk',
                    'title' => $chunk->metadata['title'] ?? 'Knowledge Base Document',
                    'content' => $chunk->content,
                    'score' => round($score, 4),
                    'lane_score' => round($score, 4),
                    'similarity_score' => round($score, 4),
                    'chunk_index' => $chunk->chunk_index,
                ];
            }
        }

        usort($scoredChunks, static function (array $left, array $right): int {
            $scoreOrder = $right['score'] <=> $left['score'];

            return $scoreOrder !== 0 ? $scoreOrder : ((string) $left['id'] <=> (string) $right['id']);
        });

        return array_slice($scoredChunks, 0, $finalLimit);
    }

    private function usesPostgresVectorSearch(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql'
            && Schema::hasColumn('knowledge_chunks', 'embedding_vector');
    }

    private function searchPostgres(
        string $businessId,
        array $vector,
        string $provider,
        string $model,
        int $candidateLimit,
        int $finalLimit,
        float $minSimilarity,
    ): array {
        $literal = self::toPgVectorLiteral($vector);
        $distanceSql = 'knowledge_chunks.embedding_vector <=> CAST(? AS vector)';

        $rows = DB::transaction(function () use ($businessId, $provider, $model, $candidateLimit, $literal, $distanceSql) {
            DB::statement("SET LOCAL hnsw.iterative_scan = 'relaxed_order'");

            return KnowledgeChunk::query()
                ->join('knowledge_sources', 'knowledge_chunks.source_id', '=', 'knowledge_sources.id')
                ->where('knowledge_chunks.business_id', $businessId)
                ->where('knowledge_sources.business_id', $businessId)
                ->whereIn('knowledge_sources.type', ['website', 'manual', 'faq'])
                ->whereNotNull('knowledge_sources.current_generation_id')
                ->whereColumn('knowledge_chunks.generation_id', 'knowledge_sources.current_generation_id')
                ->where('knowledge_chunks.embedding_provider', $provider)
                ->where('knowledge_chunks.embedding_model', $model)
                ->whereNotNull('knowledge_chunks.embedding_vector')
                ->select([
                    'knowledge_chunks.id',
                    'knowledge_chunks.source_id',
                    'knowledge_chunks.content',
                    'knowledge_chunks.chunk_index',
                    'knowledge_chunks.metadata',
                ])
                ->selectRaw("1 - ({$distanceSql}) AS similarity_score", [$literal])
                ->orderByRaw("{$distanceSql} ASC", [$literal])
                ->limit($candidateLimit)
                ->get();
        });

        $results = [];
        foreach ($rows as $chunk) {
            $score = (float) $chunk->similarity_score;
            if ($score < $minSimilarity) {
                continue;
            }

            $results[] = [
                'id' => (string) $chunk->id,
                'source_id' => (string) $chunk->source_id,
                'source_type' => 'knowledge_chunk',
                'origin' => 'knowledge_chunk',
                'title' => $chunk->metadata['title'] ?? 'Knowledge Base Document',
                'content' => $chunk->content,
                'score' => round($score, 6),
                'lane_score' => round($score, 6),
                'similarity_score' => round($score, 6),
                'chunk_index' => $chunk->chunk_index,
            ];
        }

        return array_slice($results, 0, $finalLimit);
    }

    private function isValidVector(array $vector): bool
    {
        if (count($vector) !== self::VECTOR_DIMENSION) {
            return false;
        }

        foreach ($vector as $value) {
            if (! is_numeric($value) || ! is_finite((float) $value)) {
                return false;
            }
        }

        return true;
    }

    public static function toPgVectorLiteral(array $vector): string
    {
        if (count($vector) !== self::VECTOR_DIMENSION) {
            throw new \InvalidArgumentException('Embedding vector must contain exactly '.self::VECTOR_DIMENSION.' values.');
        }

        foreach ($vector as $value) {
            if (! is_numeric($value) || ! is_finite((float) $value)) {
                throw new \InvalidArgumentException('Embedding vector contains a non-numeric or non-finite value.');
            }
        }

        return '['.implode(',', array_map(static fn ($value): string => sprintf('%.17g', (float) $value), $vector)).']';
    }

    /**
     * Compute lexical token overlap when vector spaces mismatch.
     */
    private function calculateLexicalSimilarity(string $query, string $content): float
    {
        $qTokens = array_filter(preg_split('/\s+/u', mb_strtolower(trim($query), 'UTF-8')));
        if (empty($qTokens)) {
            return 0.0;
        }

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
        if ($len === 0) {
            return 0.0;
        }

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
