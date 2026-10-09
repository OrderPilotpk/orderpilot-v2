<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\SubscriptionBillingReadService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\Plan;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class SubscriptionPlanVersionProvisioningCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_dry_run_performs_zero_writes(): void
    {
        $plan = $this->plan('dry-run');
        $manifest = $this->manifest([$this->row($plan, $this->admin())]);

        $this->assertSame(0, Artisan::call('subscription:provision-plan-versions', ['--file' => $manifest]));
        $this->assertStringContainsString('WOULD_CREATE', Artisan::output());
        $this->assertDatabaseCount('subscription_plan_versions', 0);
    }

    public function test_apply_creates_one_approved_immutable_version(): void
    {
        $plan = $this->plan('create');
        $admin = $this->admin();
        $manifest = $this->manifest([$this->row($plan, $admin)]);

        $this->assertSame(0, Artisan::call('subscription:provision-plan-versions', ['--file' => $manifest, '--apply' => true]));
        $this->assertStringContainsString('CREATED', Artisan::output());
        $version = SubscriptionPlanVersion::query()->sole();
        $this->assertSame($plan->id, $version->plan_id);
        $this->assertSame(1299900, $version->price_minor);
        $this->assertSame('PKR', $version->currency);
        $this->assertSame(5, $version->staff_limit);
        $this->assertEquals(['analytics' => true, 'orders' => true], $version->features_snapshot);
        $this->assertSame($admin->id, $version->created_by);
        $this->assertSame('Commercial approval OP-2026-001', $version->reason);
    }

    public function test_repeated_apply_reports_existing_without_a_duplicate(): void
    {
        $manifest = $this->manifest([$this->row($this->plan('repeat'), $this->admin())]);

        $this->assertSame(0, Artisan::call('subscription:provision-plan-versions', ['--file' => $manifest, '--apply' => true]));
        $this->assertSame(0, Artisan::call('subscription:provision-plan-versions', ['--file' => $manifest, '--apply' => true]));
        $this->assertStringContainsString('EXISTING', Artisan::output());
        $this->assertDatabaseCount('subscription_plan_versions', 1);
    }

    public function test_conflicting_existing_terms_fail_closed(): void
    {
        $plan = $this->plan('conflict');
        $admin = $this->admin();
        $first = $this->manifest([$this->row($plan, $admin)]);
        $conflict = $this->manifest([$this->row($plan, $admin, ['price_minor' => 1499900])]);

        $this->assertSame(0, Artisan::call('subscription:provision-plan-versions', ['--file' => $first, '--apply' => true]));
        $this->assertSame(1, Artisan::call('subscription:provision-plan-versions', ['--file' => $conflict, '--apply' => true]));
        $this->assertStringContainsString('CONFLICT', Artisan::output());
        $this->assertDatabaseCount('subscription_plan_versions', 1);
        $this->assertSame(1299900, SubscriptionPlanVersion::query()->sole()->price_minor);
    }

    public function test_overlapping_manifest_windows_are_rejected_before_writes(): void
    {
        $plan = $this->plan('overlap');
        $admin = $this->admin();
        $manifest = $this->manifest([
            $this->row($plan, $admin, ['effective_until' => '2026-04-01T00:00:00Z']),
            $this->row($plan, $admin, ['effective_from' => '2026-03-01T00:00:00Z', 'price_minor' => 1499900]),
        ]);

        $this->assertSame(1, Artisan::call('subscription:provision-plan-versions', ['--file' => $manifest, '--apply' => true]));
        $this->assertStringContainsString('CONFLICT', Artisan::output());
        $this->assertDatabaseCount('subscription_plan_versions', 0);
    }

    public function test_invalid_currency_missing_plan_and_malformed_features_are_rejected(): void
    {
        $plan = $this->plan('invalid');
        $admin = $this->admin();
        $manifest = $this->manifest([
            $this->row($plan, $admin, ['currency' => 'pkr']),
            $this->row($plan, $admin, ['plan_id' => 'missing-plan', 'effective_from' => '2026-02-01T00:00:00Z']),
            $this->row($plan, $admin, ['features_snapshot' => ['not-an-object'], 'effective_from' => '2026-03-01T00:00:00Z']),
        ]);

        $this->assertSame(1, Artisan::call('subscription:provision-plan-versions', ['--file' => $manifest, '--apply' => true]));
        $this->assertStringContainsString('error=3', Artisan::output());
        $this->assertDatabaseCount('subscription_plan_versions', 0);
    }

    public function test_conflicting_reprovision_does_not_change_historical_invoice_pricing(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-01-01T00:00:00Z'));
        $plan = $this->plan('invoice');
        $admin = $this->admin();
        $manifest = $this->manifest([$this->row($plan, $admin)]);
        $this->assertSame(0, Artisan::call('subscription:provision-plan-versions', ['--file' => $manifest, '--apply' => true]));
        $version = SubscriptionPlanVersion::query()->sole();
        $business = $this->monthlyBusiness('invoice');
        $subscription = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::now());
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->sole();

        $conflict = $this->manifest([$this->row($plan, $admin, ['price_minor' => 9999999])]);
        $this->assertSame(1, Artisan::call('subscription:provision-plan-versions', ['--file' => $conflict, '--apply' => true]));

        $this->assertSame(1299900, $invoice->fresh()->plan_snapshot['price_minor']);
        $this->assertSame(1299900, $version->fresh()->price_minor);
    }

    public function test_public_catalog_exposes_only_current_effective_versions(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        $admin = $this->admin();
        $current = $this->plan('current');
        $future = $this->plan('future');
        $manifest = $this->manifest([
            $this->row($current, $admin),
            $this->row($future, $admin, ['effective_from' => '2026-07-01T00:00:00Z']),
        ]);

        $this->assertSame(0, Artisan::call('subscription:provision-plan-versions', ['--file' => $manifest, '--apply' => true]));
        $catalog = app(SubscriptionBillingReadService::class)->publicPlans();

        $this->assertCount(1, $catalog);
        $this->assertSame($current->id, $catalog[0]['plan_id']);
    }

    public function test_private_and_inactive_plans_are_not_exposed_publicly(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        $admin = $this->admin();
        $private = $this->plan('private', false, true);
        $inactive = $this->plan('inactive', true, false);
        $manifest = $this->manifest([$this->row($private, $admin), $this->row($inactive, $admin)]);

        $this->assertSame(0, Artisan::call('subscription:provision-plan-versions', ['--file' => $manifest, '--apply' => true]));
        $this->assertDatabaseCount('subscription_plan_versions', 2);
        $this->assertSame([], app(SubscriptionBillingReadService::class)->publicPlans());
    }

    public function test_partial_validation_failure_rolls_back_the_entire_manifest(): void
    {
        $admin = $this->admin();
        $valid = $this->plan('atomic');
        $manifest = $this->manifest([
            $this->row($valid, $admin),
            $this->row($valid, $admin, ['plan_id' => 'missing-plan', 'effective_from' => '2026-02-01T00:00:00Z']),
        ]);

        $this->assertSame(1, Artisan::call('subscription:provision-plan-versions', ['--file' => $manifest, '--apply' => true]));
        $this->assertStringContainsString('VALID', Artisan::output());
        $this->assertStringNotContainsString('CREATED', Artisan::output());
        $this->assertDatabaseCount('subscription_plan_versions', 0);
    }

    private function admin(): User
    {
        return User::factory()->create(['is_superadmin' => true]);
    }

    private function plan(string $suffix, bool $public = true, bool $active = true): Plan
    {
        return Plan::create([
            'id' => 'plan-'.$suffix,
            'name' => 'Plan '.$suffix,
            'slug' => 'plan-'.$suffix,
            'price_monthly' => 0,
            'price_yearly' => 0,
            'currency' => 'PKR',
            'max_staff_users' => 1,
            'features' => [],
            'is_public' => $public,
            'is_active' => $active,
        ]);
    }

    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private function row(Plan $plan, User $admin, array $overrides = []): array
    {
        return array_replace([
            'plan_id' => $plan->id,
            'price_minor' => 1299900,
            'currency' => 'PKR',
            'staff_limit' => 5,
            'features_snapshot' => (object) ['orders' => true, 'analytics' => true],
            'effective_from' => '2026-01-01T00:00:00Z',
            'effective_until' => null,
            'reason' => 'Commercial approval OP-2026-001',
            'approved_actor_id' => $admin->id,
        ], $overrides);
    }

    /** @param array<int,array<string,mixed>> $versions */
    private function manifest(array $versions): string
    {
        $path = tempnam(sys_get_temp_dir(), 'orderpilot-plan-manifest-');
        $this->assertNotFalse($path);
        file_put_contents($path, json_encode(['versions' => $versions], JSON_THROW_ON_ERROR));
        $this->beforeApplicationDestroyed(static function () use ($path): void {
            if (is_file($path)) {
                unlink($path);
            }
        });

        return $path;
    }

    private function monthlyBusiness(string $suffix): Business
    {
        $business = Business::create([
            'name' => 'Monthly '.$suffix,
            'slug' => 'monthly-'.$suffix,
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            CarbonImmutable::parse('2026-01-01T00:00:00Z'),
            'Monthly provisioning test',
        );

        return $business;
    }
}
