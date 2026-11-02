<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\Billing\ExistingBusinessBillingClassifier;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialPayment;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\Subscription;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExistingBusinessBillingClassifierTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlanSeeder::class);
    }

    public function test_pricing_version_is_strong_pay_per_order_evidence(): void
    {
        $business = $this->business('pricing');
        $this->pricing($business, Carbon::parse('2026-01-10 00:00:00 UTC'));

        $result = $this->classify($business);

        $this->assertSame(ExistingBusinessBillingClassifier::SAFE_PPO, $result['classification']);
        $this->assertContains('COMMERCIAL_PRICING_EXISTS', $result['evidence']);
    }

    public function test_charged_entry_is_strong_pay_per_order_evidence(): void
    {
        $business = $this->business('charged-entry');
        $this->entry($business, OrderBillingEntry::STATUS_CHARGED, Carbon::parse('2026-01-05 00:00:00 UTC'));

        $result = $this->classify($business);

        $this->assertSame(ExistingBusinessBillingClassifier::SAFE_PPO, $result['classification']);
        $this->assertContains('CHARGED_COMMERCIAL_ENTRY_EXISTS', $result['evidence']);
    }

    public function test_finalized_statement_is_strong_pay_per_order_evidence(): void
    {
        $business = $this->business('finalized-statement');
        $this->statement($business);

        $result = $this->classify($business);

        $this->assertSame(ExistingBusinessBillingClassifier::SAFE_PPO, $result['classification']);
        $this->assertContains('FINALIZED_COMMERCIAL_STATEMENT_EXISTS', $result['evidence']);
    }

    public function test_verified_payment_is_strong_pay_per_order_evidence(): void
    {
        $business = $this->business('verified-payment');
        $this->verifiedPayment($business);

        $result = $this->classify($business);

        $this->assertSame(ExistingBusinessBillingClassifier::SAFE_PPO, $result['classification']);
        $this->assertContains('VERIFIED_COMMERCIAL_PAYMENT_EXISTS', $result['evidence']);
    }

    public function test_active_commercial_status_alone_is_unclassified(): void
    {
        $business = $this->business('active-only');
        $business->update(['commercial_billing_status' => 'active']);

        $this->assertSame(ExistingBusinessBillingClassifier::UNCLASSIFIED, $this->classify($business)['classification']);
    }

    public function test_pending_missing_pricing_entry_alone_is_unclassified(): void
    {
        $business = $this->business('pending-only');
        $this->entry($business, OrderBillingEntry::STATUS_PENDING, Carbon::parse('2026-01-05 00:00:00 UTC'));

        $result = $this->classify($business);

        $this->assertSame(ExistingBusinessBillingClassifier::UNCLASSIFIED, $result['classification']);
        $this->assertContains('PENDING_COMMERCIAL_ENTRY_ONLY', $result['evidence']);
    }

    public function test_excluded_entry_alone_is_unclassified(): void
    {
        $business = $this->business('excluded-only');
        $this->entry($business, OrderBillingEntry::STATUS_EXCLUDED, Carbon::parse('2026-01-05 00:00:00 UTC'));

        $result = $this->classify($business);

        $this->assertSame(ExistingBusinessBillingClassifier::UNCLASSIFIED, $result['classification']);
        $this->assertContains('EXCLUDED_COMMERCIAL_ENTRY_ONLY', $result['evidence']);
    }

    public function test_zero_amount_trial_subscription_does_not_conflict_with_strong_ppo_evidence(): void
    {
        $business = $this->business('trial-compatible');
        $this->pricing($business, Carbon::parse('2026-01-10 00:00:00 UTC'));
        $this->subscription($business, 'trialing', 0.0, 'monthly');

        $result = $this->classify($business);

        $this->assertSame(ExistingBusinessBillingClassifier::SAFE_PPO, $result['classification']);
        $this->assertContains('ZERO_AMOUNT_TRIAL_SUBSCRIPTION', $result['evidence']);
    }

    public function test_paid_monthly_looking_subscription_makes_strong_ppo_evidence_ambiguous(): void
    {
        $business = $this->business('paid-conflict');
        $this->pricing($business, Carbon::parse('2026-01-10 00:00:00 UTC'));
        $this->subscription($business, 'active', 9999.0, 'monthly');

        $result = $this->classify($business);

        $this->assertSame(ExistingBusinessBillingClassifier::AMBIGUOUS, $result['classification']);
        $this->assertContains('PAID_MONTHLY_LOOKING_SUBSCRIPTION', $result['conflicts']);
    }

    public function test_paid_monthly_looking_subscription_without_strong_evidence_is_ambiguous_not_safe_monthly(): void
    {
        $business = $this->business('monthly-only');
        $this->subscription($business, 'grace_period', 9999.0, 'monthly');

        $this->assertSame(ExistingBusinessBillingClassifier::AMBIGUOUS, $this->classify($business)['classification']);
    }

    public function test_no_evidence_is_unclassified(): void
    {
        $this->assertSame(ExistingBusinessBillingClassifier::UNCLASSIFIED, $this->classify($this->business('none'))['classification']);
    }

    public function test_existing_canonical_contract_is_not_eligible_for_backfill(): void
    {
        $business = $this->business('existing-contract');
        $this->pricing($business, Carbon::parse('2026-01-10 00:00:00 UTC'));
        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            Carbon::parse('2026-01-01 00:00:00 UTC'),
            'Existing canonical contract',
        );

        $result = $this->classify($business);

        $this->assertSame(ExistingBusinessBillingClassifier::UNCLASSIFIED, $result['classification']);
        $this->assertContains('EXISTING_BILLING_CONTRACT', $result['evidence']);
    }

    public function test_safe_ppo_effective_from_preserves_pre_pricing_operational_history(): void
    {
        $createdAt = Carbon::parse('2026-01-01 00:00:00 UTC');
        $business = $this->business('historical-start', $createdAt);
        $this->entry($business, OrderBillingEntry::STATUS_CHARGED, Carbon::parse('2026-01-05 00:00:00 UTC'));
        $this->pricing($business, Carbon::parse('2026-01-10 00:00:00 UTC'));

        $result = $this->classify($business);

        $this->assertSame(ExistingBusinessBillingClassifier::SAFE_PPO, $result['classification']);
        $this->assertTrue($result['effective_from']->equalTo($createdAt));
    }

    public function test_material_timeline_conflict_is_ambiguous(): void
    {
        $business = $this->business('timeline-conflict', Carbon::parse('2026-01-10 00:00:00 UTC'));
        $this->pricing($business, Carbon::parse('2026-01-01 00:00:00 UTC'));

        $result = $this->classify($business);

        $this->assertSame(ExistingBusinessBillingClassifier::AMBIGUOUS, $result['classification']);
        $this->assertContains('TIMELINE_CONFLICT', $result['conflicts']);
    }

    private function classify(Business $business): array
    {
        return app(ExistingBusinessBillingClassifier::class)->classify($business->fresh());
    }

    private function business(string $suffix, ?Carbon $createdAt = null): Business
    {
        $business = Business::create([
            'name' => 'Classifier '.$suffix.' '.uniqid(),
            'slug' => 'classifier-'.$suffix.'-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        $createdAt ??= Carbon::parse('2026-01-01 00:00:00 UTC');
        $business->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();

        return $business->fresh();
    }

    private function pricing(Business $business, Carbon $effectiveFrom): BusinessBillingPricingVersion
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
            'effective_from' => $effectiveFrom,
            'effective_until' => null,
            'version' => 1,
        ]);
    }

    private function entry(Business $business, string $status, Carbon $completedAt): OrderBillingEntry
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Classifier Customer '.uniqid(), 'phone' => '+923001234567']);
        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'CLS-'.uniqid(),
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
            'billing_status' => $status,
            'exclusion_reason' => $status === OrderBillingEntry::STATUS_PENDING ? 'missing_pricing' : null,
            'calculation_breakdown' => [],
            'calculated_at' => $completedAt,
            'finalized_at' => $status === OrderBillingEntry::STATUS_PENDING ? null : $completedAt,
        ]);
    }

    private function statement(Business $business): BusinessBillingStatement
    {
        return BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'CLS-STMT-'.uniqid(),
            'period_start' => Carbon::parse('2026-01-02 00:00:00 UTC'),
            'period_end' => Carbon::parse('2026-01-09 00:00:00 UTC'),
            'billable_orders' => 1,
            'eligible_order_value_minor' => 10000,
            'gross_fee_minor' => 1000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 1000,
            'settled_minor' => 0,
            'outstanding_minor' => 1000,
            'currency' => 'PKR',
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => BusinessBillingStatement::COLLECTION_UNPAID,
            'finalized_at' => Carbon::parse('2026-01-09 00:00:00 UTC'),
        ]);
    }

    private function verifiedPayment(Business $business): CommercialPayment
    {
        return CommercialPayment::create([
            'business_id' => $business->id,
            'amount_minor' => 1000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'status' => CommercialPayment::STATUS_VERIFIED,
            'submitted_at' => Carbon::parse('2026-01-10 00:00:00 UTC'),
            'submitted_by_type' => 'user',
            'verified_at' => Carbon::parse('2026-01-10 01:00:00 UTC'),
            'verified_by_type' => 'user',
            'verified_by_id' => 'system',
        ]);
    }

    private function subscription(Business $business, string $status, float $amount, string $cycle): Subscription
    {
        return Subscription::create([
            'business_id' => $business->id,
            'plan_id' => 'plan-business',
            'status' => $status,
            'billing_cycle' => $cycle,
            'amount' => $amount,
            'currency' => 'PKR',
            'starts_at' => Carbon::parse('2026-01-01 00:00:00 UTC'),
            'current_period_ends_at' => Carbon::parse('2026-02-01 00:00:00 UTC'),
        ]);
    }
}
