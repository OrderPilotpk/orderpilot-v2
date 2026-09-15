<?php

namespace App\Domain\Knowledge\Services;

use App\Domain\Knowledge\Contracts\KnowledgeIndexer;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class N8nKnowledgeIndexer implements KnowledgeIndexer
{
    public function __construct(
        private readonly VectorSearchService $vectorService
    ) {}

    public function index(KnowledgeSource $source): array
    {
        $source->update(['status' => 'processing']);

        $n8nIngestUrl = Config::get('services.n8n.knowledge_ingest_url');

        $content = $source->config['content'] ?? $source->config['text'] ?? '';

        // If website and URL is configured, fetch text if content is empty
        if ($source->type === 'website' && !empty($source->config['url'])) {
            $url = $source->config['url'];
            try {
                $resp = Http::timeout(8)->get($url);
                if ($resp->successful()) {
                    $html = $resp->body();
                    $cleanHtml = preg_replace('/<(script|style|nav|footer)\b[^>]*>(.*?)<\/\1>/is', '', $html);
                    $extractedText = trim(preg_replace('/\s+/', ' ', strip_tags($cleanHtml)));
                    if (strlen($extractedText) > 20) {
                        $content = $extractedText;
                    }
                }
            } catch (\Throwable $e) {
                Log::info("Website fetch for {$url}: " . $e->getMessage());
            }
        }

        if (empty($content)) {
            $content = $source->name;
        }

        // If n8n ingestion webhook is configured, dispatch to n8n
        if (!empty($n8nIngestUrl)) {
            try {
                $baseUrl = Config::get('app.url', 'http://localhost:8000');
                $callbackUrl = rtrim($baseUrl, '/') . '/api/internal/v1/knowledge/index-result';

                $response = Http::timeout(15)->post($n8nIngestUrl, [
                    'source_id' => $source->id,
                    'business_id' => $source->business_id,
                    'title' => $source->name,
                    'content' => $content,
                    'url' => $source->config['url'] ?? null,
                    'type' => $source->type,
                    'callback_url' => $callbackUrl,
                ]);

                if ($response->successful()) {
                    return [
                        'status' => 'processing',
                        'source_id' => $source->id,
                        'indexer' => 'n8n',
                    ];
                }
            } catch (\Throwable $e) {
                Log::warning('n8n Knowledge Ingestion webhook failed, indexing locally: ' . $e->getMessage());
            }
        }

        // Direct local embedding generation & chunk persistence (guaranteed execution)
        $chunks = $this->chunkContent($content, 400, 60);

        // Remove old chunks
        $source->chunks()->delete();

        $count = 0;
        foreach ($chunks as $index => $chunkText) {
            $embedding = $this->vectorService->generateEmbedding($chunkText);

            KnowledgeChunk::create([
                'business_id' => $source->business_id,
                'source_id' => $source->id,
                'content' => $chunkText,
                'chunk_index' => $index,
                'metadata' => [
                    'title' => $source->name,
                    'source_type' => $source->type,
                ],
                'embedding' => $embedding,
            ]);
            $count++;
        }

        $source->update(['status' => 'completed']);

        return [
            'status' => 'completed',
            'source_id' => $source->id,
            'chunks_indexed' => $count,
            'indexer' => 'embedded_rag',
        ];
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

            if ($end >= $length) break;
            $start += ($chunkSize - $overlap);
        }

        return !empty($chunks) ? $chunks : [$content];
    }
}
