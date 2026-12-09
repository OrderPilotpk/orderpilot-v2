<?php

namespace Tests\Feature\MonthlyPhase1;

use App\Models\Subscription;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** No code reads the old billing-mode table for the current model; the jobs and commands follow the shared scope; flags default off. */
class ModelSurfaceAndJobsTest extends TestCase
{
    use MonthlyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_only_the_resolver_and_the_shared_scope_read_the_billing_mode_table(): void
    {
        $allowed = ['Domain/CommercialBilling/BillingModeService.php', 'Domain/CommercialBilling/CommercialModelScope.php', 'Models/BusinessBillingMode.php'];
        $root = dirname(__DIR__, 3).'/app';
        $offenders = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (in_array($relative, $allowed, true)) {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            if (preg_match('/business_billing_modes|BusinessBillingMode::(query|where|create|first|find|all)\b/', $source)) {
                $offenders[] = $relative;
            }
        }
        $this->assertSame([], $offenders, 'These files read the billing-mode table directly; use BillingModeService::modelFor() or CommercialModelScope instead.');
    }

    public function test_the_five_monthly_controls_are_all_off_by_default(): void
    {
        $this->assertSame(
            ['onboarding_enabled' => false, 'plan_publication_enabled' => false, 'transitions_enabled' => false, 'servicing_enabled' => false, 'notices_mode' => 'off'],
            config('commercial_billing.monthly'),
        );
    }

    public function test_the_legacy_subscription_expiry_job_touches_only_weekly_restaurants(): void
    {
        $weekly = $this->makeBusiness();
        $payg = $this->makeBusiness();
        $this->markPrepaid($payg);
        $monthly = $this->makeBusiness();
        $this->addHistory($monthly, 1, 'monthly_subscription', now()->subDay());
        $corrupt = $this->makeBusiness();
        $this->addCorruptHistory($corrupt, 1, 'bogus', now()->subDay());

        $ids = [];
        foreach (['weekly' => $weekly, 'payg' => $payg, 'monthly' => $monthly, 'corrupt' => $corrupt] as $name => $b) {
            $ids[$name] = $this->expiredSubscription($b)->id;
        }

        Artisan::call('app:check-subscription-expirations');

        $this->assertSame('expired', Subscription::query()->find($ids['weekly'])->status, 'weekly behaviour is unchanged');
        foreach (['payg', 'monthly', 'corrupt'] as $name) {
            $this->assertSame('active', Subscription::query()->find($ids[$name])->status, "{$name} must not be touched");
        }
    }

    public function test_the_weekly_statement_schedule_and_readiness_list_never_look_at_payg_or_monthly(): void
    {
        $weekly = $this->makeBusiness();
        $monthly = $this->makeBusiness();
        $this->addHistory($monthly, 1, 'monthly_subscription', now()->subDay());
        $payg = $this->makeBusiness();
        $this->markPrepaid($payg);

        // The readiness list shows a restaurant only when it is weekly AND has fee history: give all three a fee record.
        foreach ([$weekly, $monthly, $payg] as $b) {
            $order = $this->makeOrder($b);
            \App\Models\OrderBillingEntry::query()->create([
                'business_id' => $b->id, 'restaurant_order_id' => $order->id, 'order_number_snapshot' => $order->order_number, 'source_snapshot' => 'whatsapp_ai',
                'order_value_minor' => 100000, 'eligible_value_minor' => 100000, 'fee_amount_minor' => 0, 'currency' => 'PKR', 'billing_status' => 'excluded', 'exclusion_reason' => 'x',
            ]);
        }

        $this->assertSame(0, Artisan::call('commercial:payg-readiness'));
        $out = Artisan::output();
        $this->assertStringContainsString($weekly->id, $out, 'the weekly restaurant is listed (control)');
        $this->assertStringNotContainsString($monthly->id, $out);
        $this->assertStringNotContainsString($payg->id, $out);
    }

    public function test_the_weekly_statement_generator_skips_payg_and_monthly(): void
    {
        $weekly = $this->makeBusiness();
        $monthly = $this->makeBusiness();
        $this->addHistory($monthly, 1, 'monthly_subscription', now()->subDay());
        $payg = $this->makeBusiness();
        $this->markPrepaid($payg);
        foreach ([$weekly, $monthly, $payg] as $b) {
            DB::table('businesses')->where('id', $b->id)->update(['commercial_billing_status' => 'active']);
        }

        $query = \App\Domain\CommercialBilling\CommercialModelScope::whereLegacyWeekly(\App\Models\Business::query()->where('commercial_billing_status', 'active'), 'businesses.id');
        $this->assertSame([$weekly->id], $query->pluck('id')->all());
    }

    public function test_the_audit_command_is_read_only_and_fails_only_on_ambiguous_or_unresolvable_orders(): void
    {
        $b = $this->makeBusiness();
        $this->makeOrder($b);
        $this->assertSame(0, Artisan::call('orders:audit-commercial-model'));
        $this->assertStringContainsString('No ambiguous or unresolvable orders', Artisan::output());

        $corrupt = $this->makeBusiness();
        $this->markPrepaid($corrupt);
        $this->addCorruptHistory($corrupt, 1, 'bogus', now()->subDay());
        $bad = $this->makeOrder($corrupt);
        $before = DB::table('restaurant_orders')->count();

        $this->assertSame(1, Artisan::call('orders:audit-commercial-model'));
        $this->assertStringContainsString($bad->id, Artisan::output());
        $this->assertSame($before, DB::table('restaurant_orders')->count());
        $this->assertNull(DB::table('restaurant_orders')->where('id', $bad->id)->value('commercial_model'), 'the audit never writes a pin');
    }

    public function test_the_rollback_check_blocks_a_rollback_below_phase_one_only_when_monthly_records_exist(): void
    {
        $this->assertSame(0, Artisan::call('commercial:monthly-rollback-check'));

        $b = $this->makeBusiness();
        $this->addHistory($b, 1, 'monthly_subscription', now()->subDay());

        $this->assertSame(1, Artisan::call('commercial:monthly-rollback-check'));
        $this->assertStringContainsString('Do NOT deploy a build older than the Phase 1 release', Artisan::output());
        $this->assertTrue(Schema::hasTable('business_commercial_models'));
    }

    private function expiredSubscription(\App\Models\Business $business): Subscription
    {
        DB::table('plans')->insertOrIgnore(['id' => 'plan-test', 'name' => 'T', 'slug' => 'plan-test', 'price_monthly' => 0, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $planId = 'plan-test';

        return Subscription::query()->create([
            'business_id' => $business->id, 'plan_id' => $planId, 'status' => 'active', 'billing_cycle' => 'monthly', 'amount' => 0,
            'current_period_starts_at' => now()->subDays(40), 'current_period_ends_at' => now()->subDays(20),
        ]);
    }
}
