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
    protected $signature = 'business:purge-all {--force : Force the operation to run without confirmation}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Purge all businesses, their connected data, and non-superadmin user accounts from the system';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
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

            foreach ($tablesToClean as $table) {
                if (Schema::hasTable($table)) {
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
