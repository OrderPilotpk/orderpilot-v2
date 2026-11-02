<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractResolver;
use App\Domain\Billing\BillingContractService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingPricingVersion;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\Subscription;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BillingContractRolloutReadinessTest extends TestCase
{
    use RefreshDatabase;

    private const ROLLOUT_AT = '2026-10-09T12:00:00Z';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlanSeeder::class);
    }

    public function test_safe_ppo_business_without_contract_fails_readiness(): void
    {
        $business = $this->business('safe-ppo');
        $this->pricing($business);

        $this->assertSame(1, $this->readiness());
        $output = Artisan::output();
        $this->assertStringContainsString($business->id, $output);
        $this->assertStringContainsString('SAFE_PPO_NEEDS_BACKFILL', $output);
    }

    public function test_same_business_passes_after_approved_backfill(): void
    {
        $business = $this->business('backfilled');
        $this->pricing($business);

        $this->assertSame(0, Artisan::call('billing:backfill-contracts', ['--apply' => true]));
        $this->assertSame(1, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(0, $this->readiness());
        $output = Artisan::output();
        $this->assertStringContainsString('READY', $output);
        $this->assertStringContainsString('blocking=0', $output);
    }

    public function test_ambiguous_active_business_fails_readiness_without_monthly_inference(): void
    {
        $business = $this->business('ambiguous');
        $this->pricing($business);
        Subscription::create([
            'business_id' => $business->id,
            'plan_id' => 'plan-business',
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'amount' => 9999,
            'currency' => 'PKR',
            'starts_at' => Carbon::parse('2026-01-01 UTC'),
            'current_period_ends_at' => Carbon::parse('2026-02-01 UTC'),
        ]);

        $this->assertSame(1, $this->readiness());
        $this->assertStringContainsString('AMBIGUOUS', Artisan::output());
        $this->assertDatabaseMissing('business_billing_contracts', ['business_id' => $business->id]);
    }

    public function test_active_unclassified_business_fails_readiness(): void
    {
        $business = $this->business('unclassified');

        $this->assertSame(1, $this->readiness());
        $output = Artisan::output();
        $this->assertStringContainsString($business->id, $output);
        $this->assertStringContainsString('UNCLASSIFIED_ACTIVE', $output);
    }

    public function test_inactive_and_pending_businesses_are_reported_without_blocking(): void
    {
        $inactive = $this->business('inactive', false, 'approved');
        $pending = $this->business('pending', true, 'pending');

        $this->assertSame(0, $this->readiness());
        $output = Artisan::output();
        $this->assertStringContainsString($inactive->id, $output);
        $this->assertStringContainsString($pending->id, $output);
        $this->assertStringContainsString('out_of_scope=2', $output);
        $this->assertStringContainsString('blocking=0', $output);
    }

    public function test_valid_monthly_contract_is_ready_without_ppo_backfill(): void
    {
        $business = $this->business('monthly');
        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            Carbon::parse('2026-01-01 UTC'),
            'Approved Monthly contract',
        );

        $this->assertSame(0, $this->readiness());
        $this->assertStringContainsString('READY', Artisan::output());
        $this->assertStringNotContainsString('SAFE_PPO_NEEDS_BACKFILL', Artisan::output());
    }

    public function test_overlapping_or_historically_incomplete_contract_coverage_fails_closed(): void
    {
        $overlap = $this->business('overlap');
        $this->rawContract($overlap, BusinessBillingContract::MODEL_PAY_PER_ORDER, '2026-01-01', null);
        $this->rawContract($overlap, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, '2026-06-01', null);

        $uncovered = $this->business('uncovered');
        $this->entry($uncovered, Carbon::parse('2026-02-01 UTC'));
        $this->rawContract($uncovered, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, '2026-06-01', null);

        $this->assertSame(1, $this->readiness());
        $output = Artisan::output();
        $this->assertStringContainsString('OVERLAPPING_CONTRACT_PERIODS', $output);
        $this->assertStringContainsString('COMMERCIAL_ENTRY_OUTSIDE_PPO_CONTRACT', $output);
        $this->assertStringContainsString('contract_conflict=2', $output);
    }

    public function test_historical_ppo_entry_is_covered_after_backfill(): void
    {
        $business = $this->business('historical');
        $completedAt = Carbon::parse('2026-01-05 UTC');
        $this->entry($business, $completedAt);

        $this->assertSame(0, Artisan::call('billing:backfill-contracts', ['--apply' => true]));
        $this->assertSame(0, $this->readiness());
        $contract = app(BillingContractResolver::class)->resolveForBusinessAt($business->id, $completedAt);
        $this->assertNotNull($contract);
        $this->assertSame(BusinessBillingContract::MODEL_PAY_PER_ORDER, $contract->billing_model);
    }

    public function test_readiness_command_performs_zero_database_writes(): void
    {
        $business = $this->business('read-only');
        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            Carbon::parse('2026-01-01 UTC'),
            'Existing approved PPO contract',
        );
        $writes = [];
        DB::listen(function (QueryExecuted $query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop|truncate)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        $this->assertSame(0, $this->readiness());
        $this->assertSame([], $writes);
    }

    public function test_repeated_readiness_runs_are_idempotent(): void
    {
        $business = $this->business('repeat');
        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            Carbon::parse('2026-01-01 UTC'),
            'Existing approved PPO contract',
        );
        $before = BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count();

        $this->assertSame(0, $this->readiness());
        $firstOutput = Artisan::output();
        $this->assertSame(0, $this->readiness());
        $this->assertSame($firstOutput, Artisan::output());
        $this->assertSame($before, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_staging_workflow_runs_read_only_gate_before_any_service_promotion(): void
    {
        $workflow = file_get_contents(base_path('../.github/workflows/deploy-staging.yml'));
        $this->assertNotFalse($workflow);
        $migration = strpos($workflow, 'Run One-Off Staging Database Migration Task');
        $gate = strpos($workflow, 'Assert Billing Contract Rollout Readiness');
        $apiPromotion = strpos($workflow, 'Deploy Staging API Service to ECS Fargate');
        $workerPromotion = strpos($workflow, 'Deploy Staging Worker Service to ECS Fargate');
        $schedulerPromotion = strpos($workflow, 'Deploy Staging Scheduler Service to ECS Fargate');

        $this->assertIsInt($migration);
        $this->assertIsInt($gate);
        $this->assertIsInt($apiPromotion);
        $this->assertIsInt($workerPromotion);
        $this->assertIsInt($schedulerPromotion);
        $this->assertLessThan($gate, $migration);
        $this->assertLessThan($apiPromotion, $gate);
        $this->assertLessThan($workerPromotion, $gate);
        $this->assertLessThan($schedulerPromotion, $gate);

        $gateBlock = substr($workflow, $gate, $apiPromotion - $gate);
        $this->assertStringContainsString('php artisan billing:backfill-contracts && php artisan billing:assert-contract-rollout-ready', $gateBlock);
        $this->assertStringNotContainsString('billing:backfill-contracts --apply', $gateBlock);
        $this->assertStringNotContainsString('|| true', $gateBlock);
        $this->assertStringContainsString('if [ "$EXIT_CODE" != "0" ]', $gateBlock);
    }

    private function readiness(): int
    {
        return Artisan::call('billing:assert-contract-rollout-ready', ['--at' => self::ROLLOUT_AT]);
    }

    private function business(string $suffix, bool $active = true, ?string $approval = 'approved'): Business
    {
        $business = Business::create([
            'name' => 'Rollout '.$suffix,
            'slug' => 'rollout-'.$suffix,
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'is_active' => $active,
            'approval_status' => $approval,
        ]);
        $createdAt = Carbon::parse('2026-01-01 UTC');
        $business->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();

        return $business->fresh();
    }

    private function pricing(Business $business): BusinessBillingPricingVersion
    {
        return BusinessBillingPricingVersion::create([
            'business_id' => $business->id,
            'billing_model' => 'percentage',
            'rate_basis_points' => 1000,
            'minimum_fee_minor' => null,
            'maximum_fee_minor' => null,
            'billable_sources' => ['web'],
            'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount',
            'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order',
            'currency' => 'PKR',
            'effective_from' => Carbon::parse('2026-01-10 UTC'),
            'effective_until' => null,
            'version' => 1,
        ]);
    }

    private function entry(Business $business, Carbon $completedAt): OrderBillingEntry
    {
        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Rollout customer',
            'phone' => '+923001234567',
        ]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'ROLLOUT-'.uniqid(),
            'status' => 'completed',
            'fulfillment_type' => 'delivery',
            'subtotal' => '100.00',
            'delivery_fee' => '0.00',
            'discount' => '0.00',
            'total' => '100.00',
            'payment_method' => 'cod',
            'payment_status' => 'paid',
            'source' => 'web',
            'is_test' => false,
            'placed_at' => $completedAt->copy()->subMinute(),
            'completed_at' => $completedAt,
        ]);

        return OrderBillingEntry::create([
            'business_id' => $business->id,
            'restaurant_order_id' => $order->id,
            'order_number_snapshot' => $order->order_number,
            'source_snapshot' => 'web',
            'order_value_minor' => 10000,
            'eligible_value_minor' => 10000,
            'fee_amount_minor' => 1000,
            'currency' => 'PKR',
            'billing_status' => OrderBillingEntry::STATUS_CHARGED,
            'calculation_breakdown' => [],
            'calculated_at' => $completedAt,
            'finalized_at' => $completedAt,
        ]);
    }

    private function rawContract(Business $business, string $model, string $from, ?string $until): BusinessBillingContract
    {
        return BusinessBillingContract::withoutGlobalScopes()->create([
            'business_id' => $business->id,
            'billing_model' => $model,
            'effective_from' => Carbon::parse($from.' UTC'),
            'effective_until' => $until ? Carbon::parse($until.' UTC') : null,
            'reason' => 'Readiness conflict fixture',
        ]);
    }
}
