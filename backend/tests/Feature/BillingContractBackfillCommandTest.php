<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingPricingVersion;
use App\Models\Subscription;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class BillingContractBackfillCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlanSeeder::class);
    }

    public function test_default_command_is_dry_run_and_reports_safe_ppo_without_writing(): void
    {
        $business = $this->safePpoBusiness('dry-run');

        $this->artisan('billing:backfill-contracts')
            ->expectsOutput('Billing contract backfill (dry-run): scanned=1, safe_ppo=1, safe_monthly=0, ambiguous=0, unclassified=0, existing_contract=0, would_create=1, created=0, conflict=0, failed=0.')
            ->assertExitCode(0);

        $this->assertSame(0, $this->contractsFor($business));
    }

    public function test_apply_creates_contract_only_for_safe_ppo_with_backfill_fields(): void
    {
        $business = $this->safePpoBusiness('apply');

        $this->artisan('billing:backfill-contracts', ['--apply' => true])
            ->expectsOutputToContain('created=1')
            ->assertExitCode(0);

        $contract = BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->sole();
        $this->assertSame(BusinessBillingContract::MODEL_PAY_PER_ORDER, $contract->billing_model);
        $this->assertTrue($contract->effective_from->equalTo(Carbon::parse('2026-01-01 00:00:00 UTC')));
        $this->assertNull($contract->effective_until);
        $this->assertNull($contract->created_by);
        $this->assertSame('Historical Pay Per Order billing contract backfill', $contract->reason);
    }

    public function test_apply_skips_ambiguous_and_unclassified_businesses_without_monthly_contracts(): void
    {
        $ambiguous = $this->safePpoBusiness('ambiguous');
        $this->subscription($ambiguous, 'active', 9999.0);
        $unclassified = $this->business('unclassified');

        $this->artisan('billing:backfill-contracts', ['--apply' => true])
            ->expectsOutput('Billing contract backfill (apply): scanned=2, safe_ppo=0, safe_monthly=0, ambiguous=1, unclassified=1, existing_contract=0, would_create=0, created=0, conflict=0, failed=0.')
            ->assertExitCode(0);

        $this->assertSame(0, $this->contractsFor($ambiguous));
        $this->assertSame(0, $this->contractsFor($unclassified));
        $this->assertSame(0, BusinessBillingContract::withoutGlobalScopes()->where('billing_model', BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION)->count());
    }

    public function test_apply_is_idempotent_and_second_run_creates_no_duplicate(): void
    {
        $business = $this->safePpoBusiness('idempotent');

        Artisan::call('billing:backfill-contracts', ['--apply' => true]);
        $this->assertSame(1, $this->contractsFor($business));

        $this->artisan('billing:backfill-contracts', ['--apply' => true])
            ->expectsOutput('Billing contract backfill (apply): scanned=1, safe_ppo=0, safe_monthly=0, ambiguous=0, unclassified=0, existing_contract=1, would_create=0, created=0, conflict=0, failed=0.')
            ->assertExitCode(0);
        $this->assertSame(1, $this->contractsFor($business));
    }

    public function test_existing_contract_is_preserved(): void
    {
        $business = $this->safePpoBusiness('existing');
        $existing = BusinessBillingContract::withoutGlobalScopes()->create([
            'business_id' => $business->id,
            'billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER,
            'effective_from' => Carbon::parse('2026-01-01 00:00:00 UTC'),
            'reason' => 'Pre-existing contract',
        ]);

        $this->artisan('billing:backfill-contracts', ['--apply' => true])
            ->expectsOutputToContain('existing_contract=1')
            ->assertExitCode(0);

        $this->assertSame($existing->id, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->sole()->id);
    }

    public function test_multiple_businesses_continue_past_safe_classification_skips(): void
    {
        $safe = $this->safePpoBusiness('multi-safe');
        $ambiguous = $this->safePpoBusiness('multi-ambiguous');
        $this->subscription($ambiguous, 'grace_period', 5000.0);
        $unclassified = $this->business('multi-unclassified');

        $this->artisan('billing:backfill-contracts', ['--apply' => true])
            ->expectsOutput('Billing contract backfill (apply): scanned=3, safe_ppo=1, safe_monthly=0, ambiguous=1, unclassified=1, existing_contract=0, would_create=0, created=1, conflict=0, failed=0.')
            ->assertExitCode(0);

        $this->assertSame(1, $this->contractsFor($safe));
        $this->assertSame(0, $this->contractsFor($ambiguous));
        $this->assertSame(0, $this->contractsFor($unclassified));
    }

    private function safePpoBusiness(string $suffix): Business
    {
        $business = $this->business($suffix);
        BusinessBillingPricingVersion::create([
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
            'effective_from' => Carbon::parse('2026-01-10 00:00:00 UTC'),
            'effective_until' => null,
            'version' => 1,
        ]);

        return $business;
    }

    private function business(string $suffix): Business
    {
        $business = Business::create([
            'name' => 'Backfill '.$suffix.' '.uniqid(),
            'slug' => 'backfill-'.$suffix.'-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        $createdAt = Carbon::parse('2026-01-01 00:00:00 UTC');
        $business->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();

        return $business->fresh();
    }

    private function subscription(Business $business, string $status, float $amount): Subscription
    {
        return Subscription::create([
            'business_id' => $business->id,
            'plan_id' => 'plan-business',
            'status' => $status,
            'billing_cycle' => 'monthly',
            'amount' => $amount,
            'currency' => 'PKR',
            'starts_at' => Carbon::parse('2026-01-01 00:00:00 UTC'),
            'current_period_ends_at' => Carbon::parse('2026-02-01 00:00:00 UTC'),
        ]);
    }

    private function contractsFor(Business $business): int
    {
        return BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count();
    }
}
