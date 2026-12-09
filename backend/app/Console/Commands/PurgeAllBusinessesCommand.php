<?php

namespace App\Console\Commands;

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
    protected $signature = 'business:purge-all {confirmation? : In production, the exact text PURGE-ALL-BUSINESSES} {--force : Force the operation to run without confirmation}';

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

        if (! $this->option('force')) {
            if (! $this->confirm('WARNING: This will permanently delete ALL businesses, orders, messages, connections, and non-superadmin users. Do you wish to continue?')) {
                $this->info('Operation cancelled.');

                return 1;
            }
        }

        $businesses = Business::withTrashed()->get();
        $count = $businesses->count();

        $this->info("Found {$count} business(es) to purge.");

        foreach ($businesses as $business) {
            $this->info("Purging business: {$business->name} ({$business->id})...");

            // 1. Revoke tokens & delete non-superadmin users associated with this business
            $users = $business->users;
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
                    @unlink($voicePath);
                }
            }

            $flyers = MenuFlyer::where('business_id', $business->id)->get();
            foreach ($flyers as $flyer) {
                if ($flyer->file_path && Storage::disk('public')->exists($flyer->file_path)) {
                    Storage::disk('public')->delete($flyer->file_path);
                }
            }

            if ($business->logo_url && str_contains($business->logo_url, 'business-logos/')) {
                $logoPath = 'business-logos/'.basename($business->logo_url);
                if (Storage::disk('public')->exists($logoPath)) {
                    Storage::disk('public')->delete($logoPath);
                }
            }

            $menuItems = MenuItem::where('business_id', $business->id)->get();
            foreach ($menuItems as $item) {
                if ($item->image_url && str_contains($item->image_url, 'storage/')) {
                    $relativePath = Str::after($item->image_url, 'storage/');
                    if (Storage::disk('public')->exists($relativePath)) {
                        Storage::disk('public')->delete($relativePath);
                    }
                }
            }

            if (Schema::hasTable('knowledge_sources')) {
                $ksList = DB::table('knowledge_sources')->where('business_id', $business->id)->get();
                foreach ($ksList as $ks) {
                    if (! empty($ks->file_path) && Storage::disk('public')->exists($ks->file_path)) {
                        Storage::disk('public')->delete($ks->file_path);
                    }
                }
            }

            $baileysSessionDir = storage_path("app/baileys_sessions/{$business->id}");
            if (is_dir($baileysSessionDir)) {
                File::deleteDirectory($baileysSessionDir);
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

        $this->info('✅ All businesses, associated data, and non-superadmin users have been successfully purged.');

        return 0;
    }
}
