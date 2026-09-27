<?php

namespace App\Console\Commands;

use App\Domain\Knowledge\Services\NativeKnowledgeIndexer;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RepairKnowledgeCommand extends Command
{
    protected $signature = 'orderpilot:repair-knowledge
                            {--dry-run : Inspect and report anomalies without applying state reconciliation}
                            {--tenant= : Target a specific business UUID}';

    protected $description = 'Audit and reconcile knowledge source states, resolving stuck pending/processing states, stale generations, and orphaned chunks with zero provider spend.';

    public function handle(): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $tenantId = $this->option('tenant');

        $this->info('=================================================');
        $this->info('OrderPilot Knowledge State Reconciliation'.($isDryRun ? ' [DRY-RUN]' : ''));
        $this->info('=================================================');

        $query = KnowledgeSource::withoutGlobalScopes();
        if (!empty($tenantId)) {
            $query->where('business_id', $tenantId);
            $this->info("Filtering by tenant: {$tenantId}");
        }

        $sources = $query->get();
        $scanned = 0;
        $healthy = 0;
        $reconciled = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($sources as $source) {
            $scanned++;
            $anomalies = [];
            $action = null;

            // Check if there is an active recent in-progress indexing job (< 15 mins old)
            $isRecent = $source->updated_at && $source->updated_at->gt(now()->subMinutes(15));
            if (!empty($source->pending_generation_id)) {
                if ($isRecent) {
                    $this->line("  [INFO] Source ID {$source->id} ('{$source->name}') has pending_generation_id but was updated recently ({$source->updated_at->diffForHumans()}). Active indexing job may be in progress. Skipping to prevent race.");
                    $skipped++;
                    continue;
                }
                $anomalies[] = "Stale pending_generation_id '{$source->pending_generation_id}' detected (inactive since {$source->updated_at})";
            }

            // 1. Detect legacy status 'completed' or 'ready' with null current_generation_id
            if ($source->status === 'completed') {
                $anomalies[] = "Legacy status 'completed' detected (expected 'ready')";
                $action = 'mark_legacy_failed';
            }

            if (in_array($source->status, ['ready', 'completed'], true) && empty($source->current_generation_id)) {
                $anomalies[] = "Source marked '{$source->status}' but current_generation_id is NULL";
                $action = 'mark_legacy_failed';
            }

            // 2. Detect stuck pending or processing sources
            if (in_array($source->status, ['pending', 'processing'], true)) {
                if (!empty($source->current_generation_id)) {
                    $activeChunks = KnowledgeChunk::where('source_id', $source->id)
                        ->where('business_id', $source->business_id)
                        ->where('generation_id', $source->current_generation_id)
                        ->count();

                    if ($activeChunks > 0) {
                        $anomalies[] = "Stuck in '{$source->status}' but valid active generation '{$source->current_generation_id}' exists with {$activeChunks} chunks";
                        $action = 'restore_ready';
                    } else {
                        $anomalies[] = "Stuck in '{$source->status}' with current_generation_id but 0 active chunks in DB";
                        $action = 'mark_failed_no_chunks';
                    }
                } else {
                    if (!$isRecent || empty($source->pending_generation_id)) {
                        $anomalies[] = "Stale orphan in '{$source->status}' state with no active generation";
                        $action = 'mark_failed_orphan';
                    }
                }
            }

            // 3. Stale NULL-generation chunks check
            $nullGenChunksCount = KnowledgeChunk::where('source_id', $source->id)->whereNull('generation_id')->count();
            if ($nullGenChunksCount > 0) {
                $anomalies[] = "{$nullGenChunksCount} stale chunks found with NULL generation_id";
                if ($action === null) {
                    $action = 'cleanup_null_chunks';
                }
            }

            if (empty($anomalies)) {
                $healthy++;
                continue;
            }

            $this->warn("Source ID: {$source->id} ('{$source->name}') [Tenant: {$source->business_id}]");
            foreach ($anomalies as $anomaly) {
                $this->line("  - {$anomaly}");
            }

            if ($isDryRun) {
                $this->info("  -> [DRY-RUN] Would reconcile state via action '{$action}'.");
                $reconciled++;
                continue;
            }

            // Apply state reconciliation strictly without invoking external AI services or re-indexing
            try {
                DB::transaction(function () use ($source, $action) {
                    $freshSource = KnowledgeSource::where('id', $source->id)->lockForUpdate()->first();
                    if (!$freshSource) {
                        return;
                    }

                    // Clean up abandoned pending chunks if pending_generation_id was stale
                    if (!empty($freshSource->pending_generation_id)) {
                        KnowledgeChunk::where('source_id', $freshSource->id)
                            ->where('generation_id', $freshSource->pending_generation_id)
                            ->delete();
                    }

                    // Clean up any stale NULL-generation chunks for this source
                    KnowledgeChunk::where('source_id', $freshSource->id)
                        ->where('business_id', $freshSource->business_id)
                        ->whereNull('generation_id')
                        ->delete();

                    match ($action) {
                        'restore_ready' => $freshSource->update([
                            'status' => 'ready',
                            'pending_generation_id' => null,
                            'config' => array_merge($freshSource->config ?? [], [
                                'last_reconciled_at' => now()->toIso8601String(),
                                'last_error' => null,
                            ]),
                        ]),
                        'mark_failed_no_chunks' => $freshSource->update([
                            'status' => 'failed',
                            'current_generation_id' => null,
                            'pending_generation_id' => null,
                            'config' => array_merge($freshSource->config ?? [], [
                                'last_reconciled_at' => now()->toIso8601String(),
                                'last_error' => 'REPAIR_RECONCILIATION: No active indexed chunks found for generation.',
                            ]),
                        ]),
                        'mark_failed_orphan' => $freshSource->update([
                            'status' => 'failed',
                            'pending_generation_id' => null,
                            'config' => array_merge($freshSource->config ?? [], [
                                'last_reconciled_at' => now()->toIso8601String(),
                                'last_error' => 'STALE_UNINDEXED_ORPHAN: Indexing was interrupted or incomplete.',
                            ]),
                        ]),
                        'cleanup_null_chunks' => $freshSource->update([
                            'pending_generation_id' => null,
                            'config' => array_merge($freshSource->config ?? [], [
                                'last_reconciled_at' => now()->toIso8601String(),
                            ]),
                        ]),
                        'mark_legacy_failed' => $freshSource->update([
                            'status' => 'failed',
                            'pending_generation_id' => null,
                            'config' => array_merge($freshSource->config ?? [], [
                                'last_reconciled_at' => now()->toIso8601String(),
                                'last_error' => 'LEGACY_SOURCE_REQUIRES_REINDEX: Legacy generation or status detected.',
                            ]),
                        ]),
                        default => null,
                    };
                });

                $this->info("  -> SUCCESS: Reconciled state for source {$source->id}.");
                $reconciled++;
            } catch (\Throwable $e) {
                $this->error("  -> EXCEPTION during reconciliation: " . $e->getMessage());
                $failed++;
            }
        }

        $this->newLine();
        $this->table(
            ['Metric', 'Count'],
            [
                ['Scanned', $scanned],
                ['Healthy', $healthy],
                ['Reconciled', $reconciled],
                ['Failed', $failed],
                ['Skipped', $skipped],
            ]
        );

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
