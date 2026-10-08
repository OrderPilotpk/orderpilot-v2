<?php

namespace App\Console\Commands;

use App\Domain\Knowledge\Contracts\KnowledgeIndexer;
use App\Models\Business;
use App\Models\BusinessAiSetting;
use App\Models\KnowledgeSource;
use Illuminate\Console\Command;

class ReindexEmbeddingsCommand extends Command
{
    protected $signature = 'knowledge:reindex-embeddings
                            {--business= : Mandatory business UUID}
                            {--source= : Optional specific source UUID}
                            {--execute : Required flag to execute reindexing and provider spend}';

    protected $description = 'Safely re-index knowledge embeddings for a business using its active provider mode (Titan for Managed, Gemini for BYOK)';

    public function handle(KnowledgeIndexer $indexer): int
    {
        $businessId = trim((string) $this->option('business'));
        if (empty($businessId)) {
            $this->error('Error: --business option is mandatory.');

            return self::FAILURE;
        }

        $business = Business::find($businessId);
        if (! $business) {
            $this->error("Error: Business not found with ID {$businessId}.");

            return self::FAILURE;
        }

        $sourceId = trim((string) $this->option('source'));
        $query = KnowledgeSource::query()->where('business_id', $business->id)->whereIn('type', ['website', 'manual', 'faq']);
        if (! empty($sourceId)) {
            $specifiedSource = KnowledgeSource::query()
                ->where('business_id', $business->id)
                ->where('id', $sourceId)
                ->first();

            if (! $specifiedSource) {
                $this->error("Error: Specified source ID {$sourceId} does not exist for business {$business->id}.");

                return self::FAILURE;
            }

            $query->where('id', $sourceId);
        }

        $sources = $query->get();
        if ($sources->isEmpty()) {
            $this->info("No indexable knowledge sources found for business {$business->name} ({$business->id}).");

            return self::SUCCESS;
        }

        $aiSetting = $business->aiSetting;
        $providerMode = $aiSetting?->provider_mode ?: BusinessAiSetting::PROVIDER_MODE_MANAGED;
        $isByok = ($providerMode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API);
        $targetProvider = $isByok ? 'gemini' : 'bedrock';
        $targetModel = $isByok ? 'gemini-embedding-001' : 'amazon.titan-embed-text-v2:0';
        $targetDimension = $isByok ? 768 : 1024;

        $this->info("=== Knowledge Embedding Reindex ===");
        $this->info("Business: {$business->name} ({$business->id})");
        $this->info("Provider Mode: {$providerMode}");
        $this->info("Target Provider: {$targetProvider}");
        $this->info("Target Model: {$targetModel}");
        $this->info("Target Dimension: {$targetDimension}");
        $this->info("Sources to process: {$sources->count()}");
        $this->newLine();

        $headers = ['ID', 'Type', 'Name', 'Current Generation', 'Status'];
        $rows = $sources->map(fn ($s) => [
            $s->id,
            $s->type,
            $s->name,
            $s->current_generation_id ?: 'NONE',
            $s->status,
        ])->toArray();
        $this->table($headers, $rows);

        if (! $this->option('execute')) {
            $this->warn('DRY RUN ONLY. To execute reindexing and invoke AI provider spend, re-run with --execute.');

            return self::SUCCESS;
        }

        $this->info('Starting safe source-by-source reindexing...');
        $successCount = 0;
        $failedCount = 0;

        foreach ($sources as $source) {
            $this->line("Processing source [{$source->id}] '{$source->name}'...");
            $result = $indexer->index($source);

            if (($result['status'] ?? '') === 'ready') {
                $this->info("  -> SUCCESS: Source {$source->id} re-indexed cleanly (generation: {$result['generation_id']}, chunks: {$result['chunks_indexed']}).");
                $successCount++;
            } else {
                $this->error("  -> FAILED: Source {$source->id} indexing failed. Error: ".($result['error_message'] ?? $result['error_code'] ?? 'Unknown error'));
                $failedCount++;
            }
        }

        $this->newLine();
        $this->info("Reindex Complete: {$successCount} succeeded, {$failedCount} failed out of {$sources->count()} total sources.");

        return $failedCount === 0 ? self::SUCCESS : self::FAILURE;
    }
}
