<?php

namespace App\Domain\Knowledge\Services;

use App\Domain\AI\Clients\GeminiEmbeddingClient;
use App\Domain\Knowledge\Contracts\KnowledgeIndexer;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use App\Services\SafeExternalUrlValidator;
use App\Services\SensitiveDataRedactor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class NativeKnowledgeIndexer implements KnowledgeIndexer
{
    public const MAX_SOURCE_CHARS = 100_000;

    public const MAX_CHUNKS = 250;

    public const MAX_BATCH_REQUESTS = 15;

    public function __construct(
        private readonly VectorSearchService $vectorService,
        private ?GeminiEmbeddingClient $embeddingClient = null
    ) {
        $this->embeddingClient = $embeddingClient ?? app(GeminiEmbeddingClient::class);
    }

    public function index(KnowledgeSource $source): array
    {
        // Fail-closed protection: Document/PDF knowledge is permanently unsupported
        if ($source->type === 'document') {
            $source->update([
                'status' => 'failed',
                'pending_generation_id' => null,
                'config' => array_merge($source->config ?? [], [
                    'last_error' => 'UNSUPPORTED_SOURCE_TYPE: Document/PDF knowledge is unsupported.',
                    'last_sync_failed_at' => now()->toIso8601String(),
                ]),
            ]);

            return [
                'status' => 'failed',
                'error_code' => 'UNSUPPORTED_SOURCE_TYPE',
                'error_message' => 'Document/PDF knowledge is unsupported.',
                'source_id' => $source->id,
            ];
        }

        // Source-level concurrency lock: prevent overlapping indexing executions for the same source (TTL 300s > worker timeout 120s)
        $lockKey = "knowledge_source_lock_{$source->id}";
        $lock = Cache::lock($lockKey, 300);

        if (! $lock->get()) {
            return [
                'status' => 'busy',
                'error_code' => 'SOURCE_INDEXING_IN_PROGRESS',
                'error_message' => 'An indexing process is already running for this source.',
                'source_id' => $source->id,
            ];
        }

        try {
            return $this->executeIndexing($source);
        } finally {
            $lock->release();
        }
    }

    private function executeIndexing(KnowledgeSource $source): array
    {
        $source->update([
            'config' => array_merge($source->config ?? [], [
                'last_attempt_at' => now()->toIso8601String(),
            ]),
        ]);
        $content = $source->config['content'] ?? $source->config['text'] ?? '';

        // If website and URL is configured, fetch text using SafeExternalUrlValidator
        if ($source->type === 'website' && ! empty($source->config['url'])) {
            $url = $source->config['url'];
            try {
                $resp = ! empty($source->config['html_override'])
                    ? ['status' => 200, 'body' => $source->config['html_override'], 'content_type' => 'text/html']
                    : SafeExternalUrlValidator::safeFetch($url);
                if ($resp['status'] < 200 || $resp['status'] >= 300) {
                    $source->update([
                        'status' => $source->current_generation_id ? 'ready' : 'failed',
                        'pending_generation_id' => null,
                        'config' => array_merge($source->config ?? [], [
                            'last_error' => 'HTTP_ERROR_'.$resp['status'],
                            'last_sync_failed_at' => now()->toIso8601String(),
                        ]),
                    ]);

                    return [
                        'status' => 'failed',
                        'error_code' => 'HTTP_ERROR',
                        'source_id' => $source->id,
                    ];
                }

                $contentType = strtolower((string) ($resp['content_type'] ?? ''));
                if (! empty($contentType) && ! str_contains($contentType, 'text') && ! str_contains($contentType, 'html') && ! str_contains($contentType, 'json') && ! str_contains($contentType, 'xml')) {
                    $source->update([
                        'status' => $source->current_generation_id ? 'ready' : 'failed',
                        'pending_generation_id' => null,
                        'config' => array_merge($source->config ?? [], [
                            'last_error' => 'UNSUPPORTED_CONTENT_TYPE: '.$contentType,
                            'last_sync_failed_at' => now()->toIso8601String(),
                        ]),
                    ]);

                    return [
                        'status' => 'failed',
                        'error_code' => 'UNSUPPORTED_CONTENT_TYPE',
                        'source_id' => $source->id,
                    ];
                }

                $html = $resp['body'];
                $cleanHtml = preg_replace('/<(script|style|nav|footer|header|noscript|svg)\b[^>]*>(.*?)<\/\1>/is', '', $html);
                $extractedText = trim(preg_replace('/\s+/u', ' ', strip_tags($cleanHtml)));

                // Quality check: exclude meaningless boilerplate (404, login, etc.) or empty content
                $isBoilerplate = (bool) preg_match('/^(?:404\s*not\s*found|page\s*not\s*found|access\s*denied|forbidden|login|sign\s*in)$/iu', $extractedText);
                if (mb_strlen($extractedText, 'UTF-8') >= 30 && ! $isBoilerplate) {
                    $content = $extractedText;
                } else {
                    $errorCode = $isBoilerplate ? 'BOILERPLATE_CONTENT' : 'EMPTY_CONTENT';
                    $source->update([
                        'status' => $source->current_generation_id ? 'ready' : 'failed',
                        'pending_generation_id' => null,
                        'config' => array_merge($source->config ?? [], [
                            'last_error' => $errorCode,
                            'last_sync_failed_at' => now()->toIso8601String(),
                        ]),
                    ]);

                    return [
                        'status' => 'failed',
                        'error_code' => $errorCode,
                        'source_id' => $source->id,
                    ];
                }
            } catch (\Throwable $e) {
                $sanitized = SensitiveDataRedactor::redact($e->getMessage());
                Log::warning("Website fetch failed for {$url}: ".$sanitized);
                $source->update([
                    'status' => $source->current_generation_id ? 'ready' : 'failed',
                    'pending_generation_id' => null,
                    'config' => array_merge($source->config ?? [], [
                        'last_error' => 'FETCH_FAILED: '.$sanitized,
                        'last_sync_failed_at' => now()->toIso8601String(),
                    ]),
                ]);

                return [
                    'status' => 'failed',
                    'error_code' => 'FETCH_FAILED',
                    'error_message' => $sanitized,
                    'source_id' => $source->id,
                ];
            }
        }

        if (empty(trim((string) $content))) {
            $source->update([
                'status' => $source->current_generation_id ? 'ready' : 'failed',
                'pending_generation_id' => null,
                'config' => array_merge($source->config ?? [], [
                    'last_error' => 'EMPTY_CONTENT',
                    'last_sync_failed_at' => now()->toIso8601String(),
                ]),
            ]);

            return [
                'status' => 'failed',
                'error_code' => 'EMPTY_CONTENT',
                'source_id' => $source->id,
            ];
        }

        // Bounded Indexing Pre-Flight Calculation: reject BEFORE provider spend
        $charCount = mb_strlen($content, 'UTF-8');
        if ($charCount > self::MAX_SOURCE_CHARS) {
            $errorMsg = "Content character count ({$charCount}) exceeds maximum allowed of ".self::MAX_SOURCE_CHARS;
            $source->update([
                'status' => $source->current_generation_id ? 'ready' : 'failed',
                'pending_generation_id' => null,
                'config' => array_merge($source->config ?? [], [
                    'last_error' => 'KNOWLEDGE_INDEX_LIMIT_EXCEEDED: '.$errorMsg,
                    'last_sync_failed_at' => now()->toIso8601String(),
                ]),
            ]);

            return [
                'status' => 'failed',
                'error_code' => 'KNOWLEDGE_INDEX_LIMIT_EXCEEDED',
                'error_message' => $errorMsg,
                'source_id' => $source->id,
            ];
        }

        $chunks = $this->chunkContent($content, 400, 60);
        $chunkCount = count($chunks);

        if ($chunkCount > self::MAX_CHUNKS) {
            $errorMsg = "Generated chunk count ({$chunkCount}) exceeds maximum allowed of ".self::MAX_CHUNKS;
            $source->update([
                'status' => $source->current_generation_id ? 'ready' : 'failed',
                'pending_generation_id' => null,
                'config' => array_merge($source->config ?? [], [
                    'last_error' => 'KNOWLEDGE_INDEX_LIMIT_EXCEEDED: '.$errorMsg,
                    'last_sync_failed_at' => now()->toIso8601String(),
                ]),
            ]);

            return [
                'status' => 'failed',
                'error_code' => 'KNOWLEDGE_INDEX_LIMIT_EXCEEDED',
                'error_message' => $errorMsg,
                'source_id' => $source->id,
            ];
        }

        $expectedBatches = (int) ceil($chunkCount / GeminiEmbeddingClient::BATCH_SIZE);
        if ($expectedBatches > self::MAX_BATCH_REQUESTS) {
            $errorMsg = "Expected provider batch requests ({$expectedBatches}) exceeds maximum allowed of ".self::MAX_BATCH_REQUESTS;
            $source->update([
                'status' => $source->current_generation_id ? 'ready' : 'failed',
                'pending_generation_id' => null,
                'config' => array_merge($source->config ?? [], [
                    'last_error' => 'KNOWLEDGE_INDEX_LIMIT_EXCEEDED: '.$errorMsg,
                    'last_sync_failed_at' => now()->toIso8601String(),
                ]),
            ]);

            return [
                'status' => 'failed',
                'error_code' => 'KNOWLEDGE_INDEX_LIMIT_EXCEEDED',
                'error_message' => $errorMsg,
                'source_id' => $source->id,
            ];
        }

        // Generate a new atomic generation ID and persist pending_generation_id
        $newGenerationId = (string) Str::uuid();
        $source->update([
            'pending_generation_id' => $newGenerationId,
            'status' => $source->current_generation_id ? 'ready' : 'processing',
        ]);

        try {
            if (empty($chunks)) {
                throw new \RuntimeException('NO_VALID_CHUNKS');
            }

            // Execute bounded batch embeddings
            $embedResults = $this->embeddingClient->batchEmbedResults($chunks, (string) $source->business_id);

            if (count($embedResults) !== count($chunks)) {
                throw new \RuntimeException('BATCH_COUNT_MISMATCH: Expected '.count($chunks).' vectors, got '.count($embedResults));
            }

            $count = 0;
            foreach ($chunks as $index => $chunkText) {
                $embedResult = $embedResults[$index];

                $chunkAttributes = [
                    'business_id' => $source->business_id,
                    'source_id' => $source->id,
                    'generation_id' => $newGenerationId,
                    'embedding_provider' => $embedResult['provider'],
                    'embedding_model' => $embedResult['model'],
                    'content' => $chunkText,
                    'chunk_index' => $index,
                    'metadata' => [
                        'title' => $source->name,
                        'source_type' => $source->type,
                    ],
                    'embedding' => $embedResult['vector'],
                ];

                if (
                    DB::connection()->getDriverName() === 'pgsql'
                    && Schema::hasColumn('knowledge_chunks', 'embedding_vector')
                ) {
                    if (
                        ($embedResult['provider'] ?? null) !== 'gemini'
                        || ($embedResult['model'] ?? null) !== GeminiEmbeddingClient::DEFAULT_MODEL
                        || (int) ($embedResult['dimension'] ?? 0) !== VectorSearchService::VECTOR_DIMENSION
                    ) {
                        throw new \RuntimeException('INCOMPATIBLE_VECTOR_CONTRACT: PostgreSQL indexing requires the Gemini 768-dimensional retrieval contract.');
                    }

                    $chunkAttributes['embedding_vector'] = VectorSearchService::toPgVectorLiteral($embedResult['vector']);
                }

                KnowledgeChunk::create($chunkAttributes);
                $count++;
            }

            // Atomic CAS switch inside database transaction
            $activated = DB::transaction(function () use ($source, $newGenerationId, $count) {
                $freshSource = KnowledgeSource::where('id', $source->id)->lockForUpdate()->first();

                // Stale job protection: ensure pending_generation_id matches our newGenerationId
                if (! $freshSource || (string) $freshSource->pending_generation_id !== (string) $newGenerationId) {
                    Log::warning("Stale indexing job prevented from activating superseded generation {$newGenerationId} for source {$source->id}.");
                    KnowledgeChunk::where('source_id', $source->id)
                        ->where('generation_id', $newGenerationId)
                        ->delete();

                    return false;
                }

                $freshSource->update([
                    'status' => 'ready',
                    'current_generation_id' => $newGenerationId,
                    'pending_generation_id' => null,
                    'config' => array_merge($freshSource->config ?? [], [
                        'last_indexed_at' => now()->toIso8601String(),
                        'chunks_count' => $count,
                        'last_error' => null,
                    ]),
                ]);

                // Atomically delete all stale chunks for this source (NULL generation or older inactive generations)
                KnowledgeChunk::where('source_id', $freshSource->id)
                    ->where('business_id', $freshSource->business_id)
                    ->where(function ($q) use ($newGenerationId) {
                        $q->whereNull('generation_id')
                            ->orWhere('generation_id', '!=', $newGenerationId);
                    })
                    ->delete();

                return true;
            });

            if (! $activated) {
                return [
                    'status' => 'stale',
                    'error_code' => 'SUPERSEDED_GENERATION',
                    'error_message' => 'Generation was superseded before activation.',
                    'source_id' => $source->id,
                ];
            }

            return [
                'status' => 'ready',
                'source_id' => $source->id,
                'generation_id' => $newGenerationId,
                'chunks_indexed' => $count,
                'indexer' => 'native',
            ];
        } catch (\Throwable $e) {
            // Clean up any partially created chunks for the failed new generation
            if (! empty($newGenerationId)) {
                KnowledgeChunk::where('source_id', $source->id)
                    ->where('generation_id', $newGenerationId)
                    ->delete();
            }

            $sanitized = SensitiveDataRedactor::redact($e->getMessage());
            Log::error("Native knowledge indexing failed for source {$source->id}: ".$sanitized);

            $source->update([
                'status' => $source->current_generation_id ? 'ready' : 'failed',
                'pending_generation_id' => null,
                'config' => array_merge($source->config ?? [], [
                    'last_error' => $sanitized,
                    'last_sync_failed_at' => now()->toIso8601String(),
                ]),
            ]);

            return [
                'status' => 'failed',
                'error_code' => 'INDEXING_FAILED',
                'error_message' => $sanitized,
                'source_id' => $source->id,
            ];
        }
    }

    public function delete(KnowledgeSource $source): bool
    {
        $source->chunks()->delete();

        return true;
    }

    public function chunkContent(string $content, int $chunkSize = 400, int $overlap = 60): array
    {
        $chunks = [];
        $length = mb_strlen($content, 'UTF-8');
        $start = 0;

        while ($start < $length) {
            $end = min($start + $chunkSize, $length);
            $chunk = trim(mb_substr($content, $start, $end - $start, 'UTF-8'));

            if (mb_strlen($chunk, 'UTF-8') > 10) {
                $chunks[] = $chunk;
            }

            if ($end >= $length) {
                break;
            }
            $start += ($chunkSize - $overlap);
        }

        return ! empty($chunks) ? $chunks : [$content];
    }
}
