<?php

namespace App\Domain\Business;

use App\Models\Business;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Tenant retention and deletion policy (docs/billing/TENANT_LIFECYCLE_RETENTION.md).
 *
 *  - A business that owns retained financial records (monthly subscriptions, invoices, payments, periods, refunds, exceptions, status
 *    transitions, feature grants, or a monthly commercial-model history) is NEVER hard-deleted by code. Those tables are immutable by
 *    database trigger and hold the ledger the platform must keep; a delete would be refused half way, or leave dangling rows.
 *  - Instead the tenant is closed and ANONYMISED: deactivated and archived, personal and operational data removed or scrubbed, the
 *    financial ledger and the invoice/receipt snapshots left exactly as they are.
 *  - Phase 6: the PAYG ledgers (wallet transactions, top-ups, per-order billing entries, payments, allocations, statements, collections)
 *    are retained exactly like the monthly records.
 *  - A tenant without any retained financial record can still be purged (existing behaviour), after the same authorisation.
 *  - Hard deletion of retained records is an offline, documented procedure and is not implemented here.
 */
final class TenantRetentionService
{
    /** Tables holding retained financial / commercial-history rows (business_id column). A new immutable table MUST be added here (a test enforces it). */
    public const RETAINED_TABLES = [
        'business_subscriptions',
        'subscription_periods',
        'subscription_invoices',
        'subscription_payments',
        'subscription_payment_exceptions',
        'subscription_refunds',
        'subscription_status_transitions',
        'business_feature_grants',
    ];

    /**
     * Phase 6: the PAYG financial records get the SAME protection as the monthly ones. A tenant with any wallet ledger entry, top-up,
     * per-order billing entry, payment, allocation, statement document or collection is closed and anonymised, never hard-deleted.
     * (The wallet balance row itself is not listed: it is a mutable balance, covered by the funds check; the history behind it is.)
     */
    public const PAYG_LEDGER_TABLES = [
        'wallet_transactions',
        'wallet_topups',
        'order_billing_entries',
        'commercial_payments',
        'commercial_payment_allocations',
        'commercial_statement_documents',
        'commercial_billing_collections',
    ];

    /** Operational tables emptied on anonymisation (all have business_id and no retained table references them). */
    private const OPERATIONAL_DELETE = [
        'messages', 'conversations', 'whatsapp_gateway_events', 'whatsapp_session_secrets', 'whatsapp_connections',
        'knowledge_chunks', 'knowledge_faqs', 'knowledge_sources', 'business_ai_credentials', 'menu_import_logs', 'menu_flyers',
    ];

    /** Customer and order columns holding personal data; scrubbed in place (the rows stay: orders may back PAYG billing entries). */
    private const CUSTOMER_PII = ['name' => 'Anonymised customer', 'whatsapp_jid' => null, 'email' => null, 'notes' => null, 'delivery_address' => null, 'delivery_area' => null, 'address' => null, 'area' => null];

    private const ORDER_PII = ['delivery_address' => null, 'notes' => null, 'tracking_token_hash' => null, 'encrypted_tracking_token' => null];

    /** @return array<string, int> table => row count, only tables with rows; 'business_commercial_models(monthly_subscription)' for monthly model history */
    public function retainedRecords(string $businessId): array
    {
        $found = [];
        foreach ([...self::RETAINED_TABLES, ...self::PAYG_LEDGER_TABLES] as $table) {
            if (Schema::hasTable($table)) {
                $count = DB::table($table)->where('business_id', $businessId)->count();
                if ($count > 0) {
                    $found[$table] = $count;
                }
            }
        }
        if (Schema::hasTable('business_commercial_models')) {
            $monthly = DB::table('business_commercial_models')->where('business_id', $businessId)->where('model', 'monthly_subscription')->count();
            if ($monthly > 0) {
                $found['business_commercial_models(monthly_subscription)'] = $monthly;
            }
        }

        return $found;
    }

    public function hasRetainedRecords(string $businessId): bool
    {
        return $this->retainedRecords($businessId) !== [];
    }

    public function isAnonymised(Business $business): bool
    {
        return ! empty(($business->metadata ?? [])['anonymised_at']);
    }

    /**
     * Closes and anonymises a tenant. Retained financial records are never touched.
     *
     * @return array{dry_run: bool, already_anonymised: bool, retained: array<string,int>, removed: array<string,int>, scrubbed: array<string,int>}
     */
    public function anonymise(Business $business, string $actorId, string $reason, bool $dryRun = false): array
    {
        $id = (string) $business->id;
        $retained = $this->retainedRecords($id);

        if ($this->isAnonymised($business) && ! $dryRun) {
            return ['dry_run' => false, 'already_anonymised' => true, 'retained' => $retained, 'removed' => [], 'scrubbed' => []];
        }

        $exclusiveUsers = $this->exclusiveUserIds($business);
        $removed = [];
        foreach (self::OPERATIONAL_DELETE as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'business_id')) {
                $removed[$table] = DB::table($table)->where('business_id', $id)->count();
            }
        }
        $scrubbed = [
            'users' => count($exclusiveUsers),
            'customers' => Schema::hasTable('customers') ? DB::table('customers')->where('business_id', $id)->count() : 0,
            'restaurant_orders' => Schema::hasTable('restaurant_orders') ? DB::table('restaurant_orders')->where('business_id', $id)->count() : 0,
        ];

        if ($dryRun) {
            $this->event($id, (string) $business->name, 'dry_run_anonymise', 'dry_run', $actorId, $reason, ['retained' => $retained, 'would_remove' => $removed, 'would_scrub' => $scrubbed]);

            return ['dry_run' => true, 'already_anonymised' => false, 'retained' => $retained, 'removed' => $removed, 'scrubbed' => $scrubbed];
        }

        $files = $this->collectFiles($business);
        $originalName = (string) $business->name;

        DB::transaction(function () use ($business, $id, $exclusiveUsers, $reason, $actorId) {
            // Sessions end: every member's tokens are revoked and this membership is switched off (rows stay for the ledger's references).
            foreach ($business->users()->get() as $user) {
                $user->tokens()->delete();
            }
            DB::table('business_members')->where('business_id', $id)->update(['is_active' => false, 'updated_at' => now()]);

            foreach (self::OPERATIONAL_DELETE as $table) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, 'business_id')) {
                    DB::table($table)->where('business_id', $id)->delete();
                }
            }
            // Carts hold no retained reference either; items go first (child table without business_id).
            if (Schema::hasTable('cart_items') && Schema::hasTable('carts')) {
                DB::table('cart_items')->whereIn('cart_id', fn ($q) => $q->select('id')->from('carts')->where('business_id', $id))->delete();
                DB::table('carts')->where('business_id', $id)->delete();
            }

            $this->scrub('customers', $id, self::CUSTOMER_PII, true);
            $this->scrub('restaurant_orders', $id, self::ORDER_PII, false);

            foreach ($exclusiveUsers as $userId) {
                $email = DB::table('users')->where('id', $userId)->value('email');
                if ($email !== null) {
                    DB::table('password_reset_tokens')->where('email', $email)->delete();
                }
                DB::table('users')->where('id', $userId)->update([
                    'name' => 'Removed user', 'email' => 'removed-'.$userId.'@anonymised.invalid', 'phone' => null, 'avatar_url' => null,
                    'password' => Hash::make(Str::random(48)), 'remember_token' => null,
                    'two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'updated_at' => now(),
                ]);
            }

            // The business row itself: scrubbed, switched off, archived, soft-deleted. It is never hard-deleted here.
            // Through the model (never the query builder) so its guards run; the trial dates are not touched.
            $row = [
                'name' => 'Closed business '.substr($id, 0, 8), 'slug' => 'closed-'.$id, 'phone' => null, 'logo_url' => null,
                'payment_settings' => null, 'is_active' => false, 'approval_status' => 'archived',
                'metadata' => ['anonymised_at' => now()->toIso8601String(), 'anonymised_by' => $actorId],
            ];
            $model = Business::withTrashed()->whereKey($id)->firstOrFail();
            $model->forceFill(array_filter($row, fn ($v, $c) => Schema::hasColumn('businesses', $c), ARRAY_FILTER_USE_BOTH))->save();
            if (! $model->trashed()) {
                $model->delete();
            }
        });

        $this->deleteFiles($files);
        $this->event($id, $originalName, 'anonymise', 'completed', $actorId, $reason, ['retained' => $retained, 'removed' => $removed, 'scrubbed' => $scrubbed]);

        return ['dry_run' => false, 'already_anonymised' => false, 'retained' => $retained, 'removed' => $removed, 'scrubbed' => $scrubbed];
    }

    /** Append-only audit row (no foreign key: it outlives a purge). The name is stored only as a hash. */
    public function event(string $businessId, string $businessName, string $action, string $outcome, ?string $actorId, ?string $reason, array $details = []): void
    {
        if (! Schema::hasTable('tenant_lifecycle_events')) {
            return;
        }
        DB::table('tenant_lifecycle_events')->insert([
            'id' => (string) Str::uuid(), 'business_id' => $businessId, 'business_name_hash' => hash('sha256', $businessName), 'action' => $action,
            'outcome' => $outcome, 'actor_id' => $actorId, 'reason' => $reason, 'details' => json_encode($details), 'created_at' => now(),
        ]);
    }

    /** @return list<string> ids of non-superadmin members who belong to no other business */
    private function exclusiveUserIds(Business $business): array
    {
        $ids = [];
        foreach ($business->users()->get() as $user) {
            if ($user->isSuperAdmin()) {
                continue;
            }
            if ($user->businesses()->where('businesses.id', '!=', $business->id)->count() === 0) {
                $ids[] = (string) $user->id;
            }
        }

        return $ids;
    }

    /** @param array<string, mixed> $columns */
    private function scrub(string $table, string $businessId, array $columns, bool $uniquePhone): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }
        $set = [];
        foreach ($columns as $column => $value) {
            if (Schema::hasColumn($table, $column)) {
                $set[$column] = $value;
            }
        }
        if ($set === []) {
            return;
        }
        if (Schema::hasColumn($table, 'updated_at')) {
            $set['updated_at'] = now();
        }
        DB::table($table)->where('business_id', $businessId)->update($set);
        if ($uniquePhone && Schema::hasColumn($table, 'phone')) {
            // phone is unique per business: replace it with a value derived from the row id.
            DB::table($table)->where('business_id', $businessId)->update(['phone' => DB::raw("'anon-' || substr(CAST(id AS TEXT), 1, 12)")]);
        }
    }

    /** @return array{local: list<string>, public: list<string>, dirs: list<string>} */
    private function collectFiles(Business $business): array
    {
        $id = (string) $business->id;
        $files = ['local' => [], 'public' => [], 'dirs' => []];
        foreach (DB::table('messages')->where('business_id', $id)->get(['metadata']) as $m) {
            $meta = is_string($m->metadata) ? (json_decode($m->metadata, true) ?: []) : [];
            if (! empty($meta['voice_file_path'])) {
                $files['local'][] = $meta['voice_file_path'];
            }
        }
        foreach (DB::table('menu_flyers')->where('business_id', $id)->whereNotNull('file_path')->pluck('file_path') as $path) {
            $files['public'][] = $path;
        }
        if ($business->logo_url && str_contains($business->logo_url, 'business-logos/')) {
            $files['public'][] = 'business-logos/'.basename($business->logo_url);
        }
        if (Schema::hasTable('knowledge_sources') && Schema::hasColumn('knowledge_sources', 'file_path')) {
            foreach (DB::table('knowledge_sources')->where('business_id', $id)->whereNotNull('file_path')->pluck('file_path') as $path) {
                $files['public'][] = $path;
            }
        }
        $dir = storage_path("app/baileys_sessions/{$id}");
        if (is_dir($dir)) {
            $files['dirs'][] = $dir;
        }

        return $files;
    }

    /** @param array{local: list<string>, public: list<string>, dirs: list<string>} $files Removed only after the transaction committed. */
    private function deleteFiles(array $files): void
    {
        foreach ($files['local'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        foreach (array_unique($files['public']) as $file) {
            try {
                if (Storage::disk('public')->exists($file)) {
                    Storage::disk('public')->delete($file);
                }
            } catch (\Throwable) {
                // a missing file is not a reason to fail a committed anonymisation
            }
        }
        foreach ($files['dirs'] as $dir) {
            File::deleteDirectory($dir);
        }
    }
}
