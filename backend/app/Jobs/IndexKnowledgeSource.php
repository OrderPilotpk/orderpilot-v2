<?php

namespace App\Jobs;

use App\Domain\CommercialBilling\Entitlements\EnforcementGate;
use App\Domain\Knowledge\Contracts\KnowledgeIndexer;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use App\Services\SensitiveDataRedactor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class IndexKnowledgeSource implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 120;

    public int $maxExceptions = 2;

    public function __construct(
        public string $sourceId
    ) {}

    public function handle(KnowledgeIndexer $indexer): void
    {
        $source = KnowledgeSource::withoutGlobalScopes()->find($this->sourceId);
        if (! $source) {
            Log::warning("IndexKnowledgeSource: Source {$this->sourceId} not found.");

            return;
        }

        // Not entitled (monthly plan without knowledge_faqs, or switched off): skip and keep every document, FAQ and chunk as is.
        // Re-indexing resumes by itself the next time the source is saved while the feature is allowed.
        if (! app(EnforcementGate::class)->allowsId((string) $source->business_id, 'knowledge_faqs')) {
            Log::info("IndexKnowledgeSource: skipped source {$this->sourceId}: knowledge_faqs not entitled.");

            return;
        }

        try {
            $indexer->index($source);
        } catch (\Throwable $e) {
            $sanitized = SensitiveDataRedactor::redact($e->getMessage());
            Log::error("IndexKnowledgeSource failed for {$this->sourceId}: ".$sanitized);

            // Clean up any partially created chunks for the failed pending generation
            $pendingGenId = $source->pending_generation_id;
            if ($pendingGenId) {
                KnowledgeChunk::where('source_id', $source->id)
                    ->where('generation_id', $pendingGenId)
                    ->delete();
            }

            // If source has a valid current generation, keep it ready and serving; never destroy existing searchable knowledge
            $hasActiveGeneration = ! empty($source->current_generation_id);

            $source->update([
                'status' => $hasActiveGeneration ? 'ready' : 'failed',
                'pending_generation_id' => null,
                'config' => array_merge($source->config ?? [], [
                    'last_error' => $sanitized,
                    'last_sync_failed_at' => now()->toIso8601String(),
                ]),
            ]);
        }
    }
}
