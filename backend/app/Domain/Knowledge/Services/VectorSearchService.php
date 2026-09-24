<?php

namespace App\Domain\Knowledge\Services;

use App\Models\KnowledgeChunk;
use App\Services\SensitiveDataRedactor;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class VectorSearchService
{
    public const VECTOR_DIMENSION = 768;

    public function getEmbeddingProvider(): string
    {
        $geminiKey = Config::get('services.gemini.api_key') ?: env('GEMINI_API_KEY');
        return !empty($geminiKey) ? 'gemini' : 'local_semantic';
    }

    public function getEmbeddingModel(): string
    {
        $geminiKey = Config::get('services.gemini.api_key') ?: env('GEMINI_API_KEY');
        return !empty($geminiKey) ? 'text-embedding-004' : 'semantic_ngram_768';
    }

    /**
     * Generate structured embedding contract with explicit provider, model, and dimension.
     *
     * @return array{vector: array<float>, provider: string, model: string, dimension: int}
     */
    public function generateEmbeddingResult(string $text): array
    {
        $geminiKey = Config::get('services.gemini.api_key') ?: env('GEMINI_API_KEY');

        if (!empty($geminiKey)) {
            try {
                $response = Http::timeout(10)
                    ->withHeaders([
                        'Content-Type' => 'application/json',
                        'Accept' => 'application/json',
                        'x-goog-api-key' => $geminiKey,
                    ])
                    ->post(
                    'https://generativelanguage.googleapis.com/v1beta/models/text-embedding-004:embedContent',
                    [
                        'model' => 'models/text-embedding-004',
                        'content' => [
                            'parts' => [['text' => $text]],
                        ],
                    ]
                );

                if ($response->successful()) {
                    $values = $response->json('embedding.values');
                    if (is_array($values) && count($values) === self::VECTOR_DIMENSION) {
                        return [
                            'vector' => $values,
                            'provider' => 'gemini',
                            'model' => 'text-embedding-004',
                            'dimension' => self::VECTOR_DIMENSION,
                        ];
                    }
                }
            } catch (\Throwable $e) {
                $redacted = SensitiveDataRedactor::redact($e->getMessage());
                Log::warning('Gemini embedding API call failed, falling back to local vector generator: ' . $redacted);
            }
        }

        $localVector = $this->generateLocalSemanticVector($text);
        return [
            'vector' => $localVector,
            'provider' => 'local_semantic',
            'model' => 'semantic_ngram_768',
            'dimension' => self::VECTOR_DIMENSION,
        ];
    }

    /**
     * Generate 768-dimensional vector embedding for given text.
     */
    public function generateEmbedding(string $text): array
    {
        return $this->generateEmbeddingResult($text)['vector'];
    }

    /**
     * Perform business-scoped vector similarity search.
     * Guaranteed to NEVER mutate stored database records during read queries (Item 16).
     * Guaranteed to keep Generation A searchable while Generation B is processing (Item 17).
     */
    public function search(
        string $businessId,
        string $query,
        int $limit = 5,
        ?array $queryEmbedding = null,
        float $minSimilarity = 0.10
    ): array {
        $embeddingResult = $queryEmbedding ? null : $this->generateEmbeddingResult($query);
        $vector = $queryEmbedding ?: ($embeddingResult['vector'] ?? []);
        $currentProvider = $embeddingResult['provider'] ?? $this->getEmbeddingProvider();

        // Fetch candidate chunks strictly belonging to current active generation of ready sources for this tenant
        $chunks = KnowledgeChunk::query()
            ->join('knowledge_sources', 'knowledge_chunks.source_id', '=', 'knowledge_sources.id')
            ->where('knowledge_chunks.business_id', $businessId)
            ->where('knowledge_sources.business_id', $businessId)
            ->whereNotNull('knowledge_sources.current_generation_id')
            ->whereColumn('knowledge_chunks.generation_id', 'knowledge_sources.current_generation_id')
            ->whereIn('knowledge_sources.status', ['ready', 'indexing', 'processing'])
            ->select('knowledge_chunks.*')
            ->with('source')
            ->get();

        $scoredChunks = [];

        foreach ($chunks as $chunk) {
            // Strict defense-in-depth: chunk MUST belong to business, source must be ready/indexing, and generation must match current_generation_id
            if (
                !$chunk->source
                || (string) $chunk->source->business_id !== (string) $businessId
                || !in_array($chunk->source->status, ['ready', 'indexing', 'processing'], true)
                || empty($chunk->source->current_generation_id)
                || (string) $chunk->generation_id !== (string) $chunk->source->current_generation_id
            ) {
                continue;
            }

            $chunkEmbedding = $chunk->embedding;
            if (empty($chunkEmbedding) || !is_array($chunkEmbedding)) {
                continue;
            }

            // Incompatible embedding space protection: calculate vector similarity ONLY when provider and model match identically (P0-9)
            $score = 0.0;
            $chunkProvider = $chunk->embedding_provider ?: 'local_semantic';
            $chunkModel = $chunk->embedding_model ?: 'semantic_ngram_768';
            $currentModel = $embeddingResult['model'] ?? $this->getEmbeddingModel();

            if ($chunkProvider === $currentProvider && $chunkModel === $currentModel) {
                $score = $this->cosineSimilarity($vector, $chunkEmbedding);
            } else {
                // Disparate embedding space: NEVER compare vectors across different spaces.
                // Fall back to lexical keyword similarity.
                $score = $this->calculateLexicalSimilarity($query, $chunk->content);
            }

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
        $qTokens = array_filter(preg_split('/\s+/', mb_strtolower(trim($query))));
        if (empty($qTokens)) return 0.0;

        $lowerContent = mb_strtolower($content);
        $matches = 0;
        foreach ($qTokens as $token) {
            if (strlen($token) > 2 && str_contains($lowerContent, $token)) {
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

    /**
     * 768-dimensional semantic embedding vector generator.
     * Uses n-gram hashing and tf-idf-like projections to ensure semantically
     * overlapping phrases yield high cosine similarity while distinct topics yield low.
     */
    private function generateLocalSemanticVector(string $text): array
    {
        $dim = self::VECTOR_DIMENSION;
        $vector = array_fill(0, $dim, 0.0);

        $clean = mb_strtolower(trim($text));
        $words = preg_split('/[\s,\.\?!;:\(\)\-_]+/', $clean, -1, PREG_SPLIT_NO_EMPTY);

        if (empty($words)) {
            return $vector;
        }

        $stopWords = ['is', 'in', 'and', 'the', 'to', 'for', 'of', 'hai', 'ho', 'ko', 'ka', 'ki', 'se', 'mein', 'side'];

        // 1. Unigrams with Stop-Word weighting
        foreach ($words as $w) {
            $weight = in_array($w, $stopWords, true) ? 0.2 : (strlen($w) > 4 ? 2.5 : 1.0);
            $idx = abs(crc32($w)) % $dim;
            $vector[$idx] += $weight;
        }

        // 2. Bigrams
        $wordCount = count($words);
        for ($i = 0; $i < $wordCount - 1; $i++) {
            $bi = $words[$i] . '_' . $words[$i + 1];
            $idx = abs(crc32($bi)) % $dim;
            $vector[$idx] += 2.0;
        }

        // 3. L2 Unit Normalization (sum of squares = 1.0)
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
