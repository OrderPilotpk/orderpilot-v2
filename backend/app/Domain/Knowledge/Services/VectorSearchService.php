<?php

namespace App\Domain\Knowledge\Services;

use App\Domain\AI\Contracts\AiEmbeddingClient;
use App\Domain\AI\DTOs\AiEmbeddingResult;
use App\Domain\AI\Runtime\BusinessEmbeddingSpecResolver;
use App\Models\KnowledgeChunk;
use App\Services\SensitiveDataRedactor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class VectorSearchService
{
    public const MAX_QUERY_CHARS = 4000;

    public function __construct(
        private ?AiEmbeddingClient $embeddingClient = null
    ) {
        $this->embeddingClient = $embeddingClient ?? app(AiEmbeddingClient::class);
    }

    public function getEmbeddingProvider(?string $businessId = null): string
    {
        if ($businessId === null) {
            return 'bedrock';
        }
        $spec = BusinessEmbeddingSpecResolver::resolveSpec($businessId);

        return $spec['provider'];
    }

    public function getEmbeddingModel(?string $businessId = null): string
    {
        if ($businessId === null) {
            return 'amazon.titan-embed-text-v2:0';
        }
        $spec = BusinessEmbeddingSpecResolver::resolveSpec($businessId);

        return $spec['model'];
    }

    public function getEmbeddingDimension(?string $businessId = null): int
    {
        if ($businessId === null) {
            return 1024;
        }
        $spec = BusinessEmbeddingSpecResolver::resolveSpec($businessId);

        return $spec['dimension'];
    }

    /**
     * Generate structured embedding contract with explicit provider, model, and dimension.
     */
    public function generateEmbeddingResult(string $text, ?string $businessId = null): AiEmbeddingResult
    {
        $boundedText = mb_substr(trim($text), 0, self::MAX_QUERY_CHARS, 'UTF-8');

        return $this->embeddingClient->embedResult($boundedText, $businessId, 'RETRIEVAL_QUERY');
    }

    /**
     * Generate vector embedding for given text.
     */
    public function generateEmbedding(string $text, ?string $businessId = null): array
    {
        return $this->generateEmbeddingResult($text, $businessId)->vector;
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
        AiEmbeddingResult|array|null $queryEmbedding = null,
        ?float $minSimilarity = null,
        ?string $queryProvider = null,
        ?string $queryModel = null,
        ?int $queryDimension = null
    ): array {
        if (! app(\App\Domain\CommercialBilling\Entitlements\EnforcementGate::class)->allowsId($businessId, 'knowledge_faqs')) {
            return [];
        }
        $minSimilarity ??= (float) config('knowledge.retrieval.vector_min_similarity');
        $boundedQuery = mb_substr(trim($query), 0, self::MAX_QUERY_CHARS, 'UTF-8');
        if (empty($boundedQuery)) {
            return [];
        }

        if ($queryEmbedding instanceof AiEmbeddingResult) {
            $vector = $queryEmbedding->vector;
            $currentProvider = $queryEmbedding->provider;
            $currentModel = $queryEmbedding->model;
            $currentDimension = $queryEmbedding->dimension;
        } elseif (is_array($queryEmbedding)) {
            if (empty($queryProvider) || empty($queryModel) || empty($queryDimension)) {
                throw new \InvalidArgumentException('Precomputed query array embeddings require explicit provider, model, and dimension provenance.');
            }
            $vector = $queryEmbedding;
            $currentProvider = $queryProvider;
            $currentModel = $queryModel;
            $currentDimension = (int) $queryDimension;
        } else {
            try {
                $embeddingResult = $this->embeddingClient->embedResult($boundedQuery, $businessId, 'RETRIEVAL_QUERY');
                $vector = $embeddingResult->vector;
                $currentProvider = $embeddingResult->provider;
                $currentModel = $embeddingResult->model;
                $currentDimension = $embeddingResult->dimension;
            } catch (\Throwable $e) {
                $redacted = SensitiveDataRedactor::redact($e->getMessage());
                Log::warning('VectorSearchService query embedding failed, failing closed: '.$redacted);

                return [];
            }
        }

        $targetSpec = BusinessEmbeddingSpecResolver::resolveSpec($businessId);
        if (
            $currentProvider !== $targetSpec['provider'] ||
            $currentModel !== $targetSpec['model'] ||
            $currentDimension !== $targetSpec['dimension']
        ) {
            return [];
        }

        if (! $this->isValidVector($vector, $currentDimension)) {
            return [];
        }

        $finalLimit = min($limit, (int) config('knowledge.retrieval.vector_final_limit'));
        $candidateLimit = (int) config('knowledge.retrieval.vector_candidate_limit');

        if ($this->usesPostgresVectorSearch($currentDimension)) {
            return $this->searchPostgres(
                $businessId,
                $vector,
                $currentProvider,
                $currentModel,
                $currentDimension,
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
            ->where('knowledge_sources.status', '!=', 'reindex_required')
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
                || (string) $chunk->source->status === 'reindex_required'
                || empty($chunk->source->current_generation_id)
                || (string) $chunk->generation_id !== (string) $chunk->source->current_generation_id
            ) {
                continue;
            }

            $chunkEmbedding = $chunk->embedding;
            if (empty($chunkEmbedding) || ! is_array($chunkEmbedding) || count($chunkEmbedding) !== $currentDimension) {
                continue;
            }

            // Incompatible embedding space protection: calculate vector similarity ONLY when provider, model, and dimension match identically.
            $chunkProvider = $chunk->embedding_provider ?: 'local_semantic';
            $chunkModel = $chunk->embedding_model ?: 'semantic_ngram_768';
            $chunkDimension = (int) ($chunk->embedding_dimension ?? 768);

            if ($chunkProvider !== $currentProvider || $chunkModel !== $currentModel || $chunkDimension !== $currentDimension) {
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

    /**
     * Resolve PostgreSQL column and vector cast type for a supported dimension.
     *
     * @return array{column: string, cast: string}|null
     */
    public static function resolvePgVectorColumnAndCast(int $dimension): ?array
    {
        return match ($dimension) {
            768 => [
                'column' => 'embedding_vector',
                'cast' => 'vector(768)',
            ],
            1024 => [
                'column' => 'embedding_vector_1024',
                'cast' => 'vector(1024)',
            ],
            default => null,
        };
    }

    private function usesPostgresVectorSearch(int $dimension = 768): bool
    {
        $mapping = self::resolvePgVectorColumnAndCast($dimension);
        if ($mapping === null) {
            return false;
        }

        return DB::connection()->getDriverName() === 'pgsql'
            && Schema::hasColumn('knowledge_chunks', $mapping['column']);
    }

    private function searchPostgres(
        string $businessId,
        array $vector,
        string $provider,
        string $model,
        int $dimension,
        int $candidateLimit,
        int $finalLimit,
        float $minSimilarity,
    ): array {
        $mapping = self::resolvePgVectorColumnAndCast($dimension);
        if ($mapping === null) {
            return [];
        }

        $column = $mapping['column'];
        $cast = $mapping['cast'];
        $literal = self::toPgVectorLiteral($vector, $dimension);
        $distanceSql = "knowledge_chunks.{$column} <=> CAST(? AS {$cast})";

        $rows = DB::transaction(function () use ($businessId, $provider, $model, $dimension, $column, $candidateLimit, $literal, $distanceSql) {
            DB::statement("SET LOCAL hnsw.iterative_scan = 'relaxed_order'");

            return KnowledgeChunk::query()
                ->join('knowledge_sources', 'knowledge_chunks.source_id', '=', 'knowledge_sources.id')
                ->where('knowledge_chunks.business_id', $businessId)
                ->where('knowledge_sources.business_id', $businessId)
                ->whereIn('knowledge_sources.type', ['website', 'manual', 'faq'])
                ->where('knowledge_sources.status', '!=', 'reindex_required')
                ->whereNotNull('knowledge_sources.current_generation_id')
                ->whereColumn('knowledge_chunks.generation_id', 'knowledge_sources.current_generation_id')
                ->where('knowledge_chunks.embedding_provider', $provider)
                ->where('knowledge_chunks.embedding_model', $model)
                ->where('knowledge_chunks.embedding_dimension', $dimension)
                ->whereNotNull("knowledge_chunks.{$column}")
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

    private function isValidVector(array $vector, int $expectedDimension = 768): bool
    {
        if (! in_array($expectedDimension, [768, 1024], true)) {
            return false;
        }

        if (count($vector) !== $expectedDimension) {
            return false;
        }

        foreach ($vector as $value) {
            if (! is_numeric($value) || ! is_finite((float) $value)) {
                return false;
            }
        }

        return true;
    }

    public static function toPgVectorLiteral(array $vector, int $expectedDimension = 768): string
    {
        if (! in_array($expectedDimension, [768, 1024], true)) {
            throw new \InvalidArgumentException('Unsupported embedding dimension: '.$expectedDimension);
        }

        if (count($vector) !== $expectedDimension) {
            throw new \InvalidArgumentException('Embedding vector must contain exactly '.$expectedDimension.' values.');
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
