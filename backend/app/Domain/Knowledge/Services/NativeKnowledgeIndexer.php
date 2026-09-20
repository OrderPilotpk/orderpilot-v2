<?php

namespace App\Domain\Knowledge\Services;

use App\Domain\Knowledge\Contracts\KnowledgeIndexer;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use App\Services\SafeExternalUrlValidator;
use App\Services\SensitiveDataRedactor;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class NativeKnowledgeIndexer implements KnowledgeIndexer
{
    public function __construct(
        private readonly VectorSearchService $vectorService
    ) {}

    public function index(KnowledgeSource $source): array
    {
        $content = $source->config['content'] ?? $source->config['text'] ?? '';

        // If website and URL is configured, fetch text using SafeExternalUrlValidator
        if ($source->type === 'website' && !empty($source->config['url'])) {
            $url = $source->config['url'];
            try {
                $resp = !empty($source->config['html_override'])
                    ? ['status' => 200, 'body' => $source->config['html_override'], 'content_type' => 'text/html']
                    : SafeExternalUrlValidator::safeFetch($url);
                if ($resp['status'] < 200 || $resp['status'] >= 300) {
                    $source->update([
                        'status' => $source->current_generation_id ? 'ready' : 'failed',
                        'pending_generation_id' => null,
                        'config' => array_merge($source->config ?? [], [
                            'last_error' => 'HTTP_ERROR_' . $resp['status'],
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
                if (!empty($contentType) && !str_contains($contentType, 'text') && !str_contains($contentType, 'html') && !str_contains($contentType, 'json') && !str_contains($contentType, 'xml')) {
                    $source->update([
                        'status' => $source->current_generation_id ? 'ready' : 'failed',
                        'pending_generation_id' => null,
                        'config' => array_merge($source->config ?? [], [
                            'last_error' => 'UNSUPPORTED_CONTENT_TYPE: ' . $contentType,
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
                $extractedText = trim(preg_replace('/\s+/', ' ', strip_tags($cleanHtml)));

                // Quality check: exclude meaningless boilerplate (404, login, etc.) or empty content
                $isBoilerplate = (bool) preg_match('/^(?:404\s*not\s*found|page\s*not\s*found|access\s*denied|forbidden|login|sign\s*in)$/iu', $extractedText);
                if (strlen($extractedText) >= 30 && !$isBoilerplate) {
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
                Log::warning("Website fetch failed for {$url}: " . $sanitized);
                $source->update([
                    'status' => $source->current_generation_id ? 'ready' : 'failed',
                    'pending_generation_id' => null,
                    'config' => array_merge($source->config ?? [], [
                        'last_error' => 'FETCH_FAILED: ' . $sanitized,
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

        if (empty(trim((string)$content))) {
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

        // Generate a new atomic generation ID and persist pending_generation_id
        $newGenerationId = (string) Str::uuid();
        $source->update([
            'pending_generation_id' => $newGenerationId,
            'status' => $source->current_generation_id ? 'ready' : 'processing',
        ]);

        try {
            $chunks = $this->chunkContent($content, 400, 60);

            if (empty($chunks)) {
                throw new \RuntimeException('NO_VALID_CHUNKS');
            }

            $count = 0;
            foreach ($chunks as $index => $chunkText) {
                $embedResult = $this->vectorService->generateEmbeddingResult($chunkText);

                KnowledgeChunk::create([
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
                ]);
                $count++;
            }

            // Atomic switch inside database transaction
            \Illuminate\Support\Facades\DB::transaction(function () use ($source, $newGenerationId, $count) {
                $source->update([
                    'status' => 'ready',
                    'current_generation_id' => $newGenerationId,
                    'pending_generation_id' => null,
                    'config' => array_merge($source->config ?? [], [
                        'last_indexed_at' => now()->toIso8601String(),
                        'chunks_count' => $count,
                        'last_error' => null,
                    ]),
                ]);

                // Atomically delete all chunks for this source that are not part of the active new generation
                KnowledgeChunk::where('source_id', $source->id)
                    ->where('generation_id', '!=', $newGenerationId)
                    ->delete();
            });

            return [
                'status' => 'ready',
                'source_id' => $source->id,
                'generation_id' => $newGenerationId,
                'chunks_indexed' => $count,
                'indexer' => 'native',
            ];
        } catch (\Throwable $e) {
            // Clean up any partially created chunks for the failed new generation
            if (!empty($newGenerationId)) {
                KnowledgeChunk::where('source_id', $source->id)
                    ->where('generation_id', $newGenerationId)
                    ->delete();
            }

            $sanitized = SensitiveDataRedactor::redact($e->getMessage());
            Log::error("Native knowledge indexing failed for source {$source->id}: " . $sanitized);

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

    private function chunkContent(string $content, int $chunkSize = 400, int $overlap = 60): array
    {
        $chunks = [];
        $length = strlen($content);
        $start = 0;

        while ($start < $length) {
            $end = min($start + $chunkSize, $length);
            $chunk = trim(substr($content, $start, $end - $start));

            if (strlen($chunk) > 10) {
                $chunks[] = $chunk;
            }

            if ($end >= $length) {
                break;
            }
            $start += ($chunkSize - $overlap);
        }

        return !empty($chunks) ? $chunks : [$content];
    }
}
