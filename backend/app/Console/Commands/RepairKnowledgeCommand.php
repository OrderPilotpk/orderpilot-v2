<?php

namespace App\Console\Commands;

use App\Domain\Knowledge\Services\NativeKnowledgeIndexer;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use Illuminate\Console\Command;

class RepairKnowledgeCommand extends Command
{
    protected $signature = 'orderpilot:repair-knowledge
                            {--dry-run : Inspect and report anomalies without executing re-indexing}
                            {--tenant= : Target a specific business UUID}';

    protected $description = 'Audit and repair knowledge sources, ensuring atomic generation integrity and resolving legacy or stale states.';

    public function handle(NativeKnowledgeIndexer $indexer): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $tenantId = $this->option('tenant');

        $this->info('=================================================');
        $this->info('OrderPilot Knowledge Repair & Audit'.($isDryRun ? ' [DRY-RUN]' : ''));
        $this->info('=================================================');

        $query = KnowledgeSource::withoutGlobalScopes();
        if (! empty($tenantId)) {
            $query->where('business_id', $tenantId);
            $this->info("Filtering by tenant: {$tenantId}");
        }

        $sources = $query->get();
        $scanned = 0;
        $healthy = 0;
        $repaired = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($sources as $source) {
            $scanned++;
            $anomalies = [];

            // 1. Check legacy status 'completed'
            if ($source->status === 'completed') {
                $anomalies[] = "Legacy status 'completed' detected (expected 'ready')";
            }

            // 2. Check ready status with null current_generation_id
            if (in_array($source->status, ['ready', 'completed'], true) && empty($source->current_generation_id)) {
                $anomalies[] = "Source marked '{$source->status}' but current_generation_id is NULL";
            }

            // 3. Check chunk generation consistency
            $chunksCount = KnowledgeChunk::where('source_id', $source->id)->count();
            if ($chunksCount > 0 && ! empty($source->current_generation_id)) {
                $activeChunks = KnowledgeChunk::where('source_id', $source->id)
                    ->where('generation_id', $source->current_generation_id)
                    ->count();
                if ($activeChunks === 0) {
                    $anomalies[] = "{$chunksCount} chunks exist but 0 match current_generation_id '{$source->current_generation_id}'";
                }
            } elseif ($chunksCount === 0 && in_array($source->status, ['ready', 'completed'], true)) {
                $anomalies[] = 'Source marked ready but 0 chunks exist in database';
            }

            // 4. Check pending generation (guard against stomping on active in-progress jobs)
            if (! empty($source->pending_generation_id)) {
                $isRecent = $source->updated_at && $source->updated_at->gt(now()->subMinutes(10));
                if ($isRecent) {
                    $this->line("  [INFO] Source ID {$source->id} ('{$source->name}') has pending_generation_id but was updated recently ({$source->updated_at->diffForHumans()}). Active indexing job may be in progress. Skipping to prevent race.");
                    $skipped++;

                    continue;
                }
                $anomalies[] = "Stale pending_generation_id '{$source->pending_generation_id}' detected (inactive since {$source->updated_at})";
            }

            if (empty($anomalies)) {
                $healthy++;

                continue;
            }

            $this->warn("Source ID: {$source->id} ('{$source->name}') [Tenant: {$source->business_id}]");
            foreach ($anomalies as $anomaly) {
                $this->line("  - {$anomaly}");
            }

            // Verify if source has ingestible content
            $hasContent = ! empty($source->config['content'])
                || ! empty($source->config['text'])
                || (! empty($source->config['url']) && $source->type === 'website');

            if (! $hasContent) {
                $this->error('  -> SKIPPED: No content or URL configured for this source.');
                $skipped++;

                continue;
            }

            if ($isDryRun) {
                $this->info('  -> [DRY-RUN] Would re-index source through NativeKnowledgeIndexer.');
                $repaired++;

                continue;
            }

            $this->info('  -> Re-indexing through native pipeline...');
            try {
                $res = $indexer->index($source);
                if ($res['status'] === 'ready') {
                    $this->info("  -> SUCCESS: Activated generation '{$res['generation_id']}' with {$res['chunks_indexed']} chunks.");
                    $repaired++;
                } else {
                    $this->error('  -> FAILED: '.($res['error_message'] ?? $res['error_code'] ?? 'Unknown error'));
                    $failed++;
                }
            } catch (\Throwable $e) {
                $this->error('  -> EXCEPTION: '.$e->getMessage());
                $failed++;
            }
        }

        $this->newLine();
        $this->table(
            ['Metric', 'Count'],
            [
                ['Scanned', $scanned],
                ['Healthy', $healthy],
                ['Repaired', $repaired],
                ['Failed', $failed],
                ['Skipped', $skipped],
            ]
        );

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
