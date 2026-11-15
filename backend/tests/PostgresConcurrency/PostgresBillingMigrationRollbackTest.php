<?php

namespace Tests\PostgresConcurrency;

use App\Models\Business;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Phase 10 release validation on real PostgreSQL (disposable container only — run through scripts/disposable-pg-test.sh):
 * every billing migration of the stack (2026_11_12 .. 2026_11_18: PAYG pricing settings, Meta billing capture, add-on catalog,
 * commercial access lifecycle, ...) can be rolled back and re-applied, rollback removes only what the stack added, and
 * pre-existing business data survives both directions. The guard refuses this test on anything but the verified container.
 */
class PostgresBillingMigrationRollbackTest extends TestCase
{
    private const FIRST_BILLING_MIGRATION = '2026_11_12_000001';

    /** Tables created by Phases 1-7 (everything the stack added; none existed before it). */
    private const ADDED_TABLES = [
        'payg_pricing_settings', 'whatsapp_message_billing_events', 'ai_provider_invoice_records', 'whatsapp_number_billing_owners',
        'whatsapp_rate_versions', 'addon_catalog_versions', 'business_addon_purchases',
        'business_commercial_access_states', 'business_commercial_access_transitions', 'commercial_finance_incidents',
        'commercial_notification_events', 'commercial_notification_deliveries',
    ];

    /** @return list<string> */
    private function billingMigrationNames(): array
    {
        $names = collect(glob(database_path('migrations/*.php')))
            ->map(fn (string $f) => basename($f, '.php'))
            ->filter(fn (string $n) => $n >= self::FIRST_BILLING_MIGRATION)
            ->sort()->values()->all();
        $this->assertNotEmpty($names);

        return $names;
    }

    public function test_billing_migrations_roll_back_and_re_apply_without_touching_existing_data(): void
    {
        $names = $this->billingMigrationNames();
        $business = Business::create([
            'name' => 'Rollback Probe '.uniqid(), 'slug' => 'rollback-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        foreach (self::ADDED_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} must exist before the rollback");
        }
        $this->assertTrue(Schema::hasColumn('businesses', 'trial_started_at'));
        $ran = fn () => DB::table('migrations')->whereIn('migration', $names)->count();
        $this->assertSame(count($names), $ran());

        try {
            // ---- roll back every billing migration of the stack, newest first
            $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => count($names), '--force' => true]), Artisan::output());
            $this->assertSame(0, $ran(), 'every billing migration was rolled back');
            foreach (self::ADDED_TABLES as $table) {
                $this->assertFalse(Schema::hasTable($table), "{$table} must be gone after the rollback");
            }
            $this->assertFalse(Schema::hasColumn('businesses', 'trial_started_at'));
            // Nothing that existed before the stack was removed.
            foreach (['businesses', 'business_wallets', 'wallet_transactions', 'wallet_topups', 'business_billing_pricing_versions', 'business_billing_modes', 'users'] as $table) {
                $this->assertTrue(Schema::hasTable($table), "{$table} pre-dates the stack and must survive");
            }
            $this->assertSame(1, Business::withoutGlobalScopes()->whereKey($business->id)->count(), 'business data survived the rollback');
        } finally {
            // ---- re-apply (also the recovery path if an assertion above failed)
            $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
        }

        $this->assertSame(count($names), $ran(), 'every billing migration re-applied');
        foreach (self::ADDED_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} must be back");
        }
        $this->assertTrue(Schema::hasColumn('businesses', 'trial_started_at'));
        $this->assertSame(1, Business::withoutGlobalScopes()->whereKey($business->id)->count());

        // Re-running is a no-op (idempotent), and the partial unique index of the incident table is back.
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->assertSame(1, (int) DB::selectOne("select count(*) as c from pg_indexes where indexname = 'commercial_finance_incident_open_unique'")->c);
    }
}
