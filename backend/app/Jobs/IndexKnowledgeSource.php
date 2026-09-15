<?php

namespace App\Jobs;

use App\Domain\Knowledge\Contracts\KnowledgeIndexer;
use App\Models\KnowledgeSource;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class IndexKnowledgeSource implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public string $sourceId
    ) {}

    public function handle(KnowledgeIndexer $indexer): void
    {
        $source = KnowledgeSource::withoutGlobalScopes()->find($this->sourceId);
        if (!$source) {
            Log::warning("IndexKnowledgeSource: Source {$this->sourceId} not found.");
            return;
        }

        try {
            $indexer->index($source);
        } catch (\Throwable $e) {
            Log::error("IndexKnowledgeSource failed for {$this->sourceId}: " . $e->getMessage());
            $source->update([
                'status' => 'failed',
                'config' => array_merge($source->config ?? [], ['error' => $e->getMessage()]),
            ]);
        }
    }
}
