<?php

namespace App\Console\Commands;

use App\Domain\Business\TenantRetentionService;
use App\Models\Business;
use App\Models\MenuFlyer;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PurgeAllBusinessesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'business:purge-all {confirmation? : In production, the exact text PURGE-ALL-BUSINESSES} {--force : Force the operation to run without confirmation} {--dry-run : List what would be purged and what is refused, change nothing} {--skip-retained : Purge only businesses without retained financial records and skip the others} {--reason= : Why (recorded in the audit trail; required in production)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Purge all businesses, their connected data, and non-superadmin user accounts from the system';

    /**
     * Execute the console command.
     */
    public const PRODUCTION_CONFIRMATION = 'PURGE-ALL-BUSINESSES';

    public function handle(): int
    {
        // DB-005: this deletes every tenant. In production it needs an explicit switch AND a typed confirmation;
        // --force only skips the interactive prompt, never these.
        if (app()->environment('production')) {
            if (! config('app.allow_purge_all')) {
                $this->error('Refused: business:purge-all is disabled in production (set ALLOW_PURGE_ALL=true to allow it).');

                return 1;
            }
            if ($this->argument('confirmation') !== self::PRODUCTION_CONFIRMATION) {
                $this->error('Refused: pass the confirmation argument '.self::PRODUCTION_CONFIRMATION.' to purge all businesses in production.');

                return 1;
            }
        }

        $retention = app(TenantRetentionService::class);
        $dryRun = (bool) $this->option('dry-run');
        $reason = trim((string) $this->option('reason'));

        // P4d: a business with retained financial records is never hard-deleted (the ledger is immutable by database trigger and must be
        // kept). Decide for EVERY business before anything is touched, so a refusal never leaves a half-deleted tenant.
        $all = Business::withTrashed()->get();
        $retainedByBusiness = [];
        foreach ($all as $candidate) {
            $retained = $retention->retainedRecords((string) $candidate->id);
            if ($retained !== []) {
                $retainedByBusiness[(string) $candidate->id] = $retained;
            }
        }
        if ($retainedByBusiness !== []) {
            $this->warn(count($retainedByBusiness).' business(es) have retained financial records and cannot be hard-deleted:');
            foreach ($all as $candidate) {
                if (isset($retainedByBusiness[(string) $candidate->id])) {
                    $this->line("  - {$candidate->name} ({$candidate->id}): ".json_encode($retainedByBusiness[(string) $candidate->id]));
                }
            }
            $this->line('Close and anonymise them instead (POST /api/v1/superadmin/businesses/{id}/anonymise). See docs/billing/TENANT_LIFECYCLE_RETENTION.md.');
            if (! $this->option('skip-retained')) {
                $this->error('Refused: nothing was deleted. Re-run with --skip-retained to purge only the businesses without retained records.');
                foreach ($retainedByBusiness as $businessId => $retained) {
                    $retention->event($businessId, (string) $all->firstWhere('id', $businessId)?->name, 'purge_refused', $dryRun ? 'dry_run' : 'refused', null, $reason ?: 'cli business:purge-all', ['retained' => $retained]);
                }

                return 1;
            }
        }

        if ($dryRun) {
            $eligible = $all->reject(fn ($b) => isset($retainedByBusiness[(string) $b->id]));
            $this->info('Dry run: '.$eligible->count().' business(es) would be purged, '.count($retainedByBusiness).' skipped. Nothing was changed.');
            foreach ($eligible as $b) {
                $this->line("  - {$b->name} ({$b->id})");
            }

            return 0;
        }

        if (! $this->option('force')) {
            if (! $this->confirm('WARNING: This will permanently delete ALL businesses, orders, messages, connections, and non-superadmin users. Do you wish to continue?')) {
                $this->info('Operation cancelled.');

                return 1;
            }
        }

        $businesses = $all->reject(fn ($b) => isset($retainedByBusiness[(string) $b->id]))->values();
        $count = $businesses->count();

        $this->info("Found {$count} business(es) to purge.");

        $failed = 0;
        foreach ($businesses as $business) {
            $this->info("Purging business: {$business->name} ({$business->id})...");

            // One transaction per business: a refusal or failure (for example an immutable record) never leaves a half-deleted tenant.
            // Files are removed only after the commit.
            $afterCommit = [];
            try {
                DB::transaction(function () use ($business, &$afterCommit) {
                // 1. Revoke tokens & delete non-superadmin users associated with this business
                $users = $business->users()->get();
                foreach ($users as $user) {
                    $user->tokens()->delete();

                    if (! $user->isSuperAdmin()) {
                        $otherBusinessesCount = $user->businesses()
                            ->where('businesses.id', '!=', $business->id)
                            ->count();

                        if ($otherBusinessesCount === 0) {
                            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
                            $user->businesses()->detach();
                            $user->delete();
                        }
                    }
                }

                // 2. Clean up media & audio files on disk
                $messages = Message::where('business_id', $business->id)->get();
                foreach ($messages as $msg) {
                    $voicePath = $msg->metadata['voice_file_path'] ?? null;
                    if (! empty($voicePath) && file_exists($voicePath)) {
                        $afterCommit[] = fn () => @unlink($voicePath);
                    }
                }

                $flyers = MenuFlyer::where('business_id', $business->id)->get();
                foreach ($flyers as $flyer) {
                    if ($flyer->file_path && Storage::disk('public')->exists($flyer->file_path)) {
                        $p = $flyer->file_path; $afterCommit[] = fn () => Storage::disk('public')->delete($p);
                    }
                }

                if ($business->logo_url && str_contains($business->logo_url, 'business-logos/')) {
                    $logoPath = 'business-logos/'.basename($business->logo_url);
                    if (Storage::disk('public')->exists($logoPath)) {
                        $afterCommit[] = fn () => Storage::disk('public')->delete($logoPath);
                    }
                }

                $menuItems = MenuItem::where('business_id', $business->id)->get();
                foreach ($menuItems as $item) {
                    if ($item->image_url && str_contains($item->image_url, 'storage/')) {
                        $relativePath = Str::after($item->image_url, 'storage/');
                        if (Storage::disk('public')->exists($relativePath)) {
                            $p = $relativePath; $afterCommit[] = fn () => Storage::disk('public')->delete($p);
                        }
                    }
                }

                if (Schema::hasTable('knowledge_sources')) {
                    $ksList = DB::table('knowledge_sources')->where('business_id', $business->id)->get();
                    foreach ($ksList as $ks) {
                        if (! empty($ks->file_path) && Storage::disk('public')->exists($ks->file_path)) {
                            $p = $ks->file_path; $afterCommit[] = fn () => Storage::disk('public')->delete($p);
                        }
                    }
                }

                $baileysSessionDir = storage_path("app/baileys_sessions/{$business->id}");
                if (is_dir($baileysSessionDir)) {
                    $afterCommit[] = fn () => File::deleteDirectory($baileysSessionDir);
                }

                // 3. Delete records from all business-scoped tables
                $tablesToClean = [
                    'restaurant_order_sequences',
                    'restaurant_order_items',
                    'restaurant_orders',
                    'cart_items',
                    'carts',
                    'menu_deal_items',
                    'menu_deals',
                    'menu_flyers',
                    'menu_item_add_ons',
                    'menu_item_variants',
                    'menu_items',
                    'menu_categories',
                    'ai_provider_calls',
                    'business_ai_budget_entries',
                    'business_ai_billing_events',
                    'business_ai_spend_reservations',
                    'business_ai_billing_statements',
                    'business_ai_statement_sequences',
                    'business_ai_statement_collections',
                    'business_ai_settings',
                    'business_ai_credentials',
                    'business_ai_billing_settings',
                    'ai_tool_calls',
                    'ai_runs',
                    'ai_daily_usage_counters',
                    'knowledge_chunks',
                    'knowledge_faqs',
                    'knowledge_sources',
                    'messages',
                    'conversations',
                    'customers',
                    'whatsapp_gateway_events',
                    'whatsapp_session_secrets',
                    'whatsapp_connections',
                    'business_hours',
                    'subscriptions',
                    'business_members',
                ];

                // Child tables without their own business_id column are cleared through their parent first.
                $children = [
                    ['restaurant_order_items', 'restaurant_order_id', 'restaurant_orders', 'id'],
                    ['cart_items', 'cart_id', 'carts', 'id'],
                    ['menu_deal_items', 'menu_deal_id', 'menu_deals', 'id'],
                    ['menu_item_variants', 'item_id', 'menu_items', 'id'],
                    ['menu_item_add_ons', 'item_id', 'menu_items', 'id'],
                    ['ai_tool_calls', 'ai_run_id', 'ai_runs', 'id'],
                    ['business_ai_statement_collections', 'billing_statement_id', 'business_ai_billing_statements', 'id'],
                ];
                foreach ($children as [$child, $fk, $parent, $pk]) {
                    if (Schema::hasTable($child) && Schema::hasTable($parent) && ! Schema::hasColumn($child, 'business_id')) {
                        DB::table($child)->whereIn($fk, fn ($q) => $q->select($pk)->from($parent)->where('business_id', $business->id))->delete();
                    }
                }

                foreach ($tablesToClean as $table) {
                    if (Schema::hasTable($table) && Schema::hasColumn($table, 'business_id')) {
                        DB::table($table)->where('business_id', $business->id)->delete();
                    }
                }

                // 4. Force delete business record
                $business->forceDelete();
                });
            } catch (\Throwable $e) {
                $this->error("Failed to purge {$business->name} ({$business->id}): rolled back, nothing of it was deleted. ".class_basename($e));
                $retention->event((string) $business->id, (string) $business->name, 'purge', 'failed', null, $reason ?: 'cli business:purge-all', []);
                $failed++;

                continue;
            }
            foreach ($afterCommit as $fileOp) {
                try {
                    $fileOp();
                } catch (\Throwable) {
                    // a missing file does not undo a committed purge
                }
            }
            $retention->event((string) $business->id, (string) $business->name, 'purge', 'completed', null, $reason ?: 'cli business:purge-all', []);
        }

        // 5. Clean up any remaining non-superadmin users without businesses
        $orphanedUsers = User::where('is_superadmin', false)
            ->whereDoesntHave('businesses')
            ->get();

        foreach ($orphanedUsers as $orphan) {
            $orphan->tokens()->delete();
            DB::table('password_reset_tokens')->where('email', $orphan->email)->delete();
            $orphan->delete();
        }

        if ($failed > 0) {
            $this->error("{$failed} business(es) could not be purged and were left intact.");

            return 1;
        }

        $this->info('✅ All businesses, associated data, and non-superadmin users have been successfully purged.');

        return 0;
    }
}
