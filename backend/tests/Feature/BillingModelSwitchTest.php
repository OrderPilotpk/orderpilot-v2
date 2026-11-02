<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\Billing\BillingModelSwitchService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialCutoffReconciliationService;
use App\Domain\SubscriptionBilling\NoTrialSubscriptionInitializer;
use App\Domain\SubscriptionBilling\SubscriptionLifecycleService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentService;
use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessSubscription;
use App\Models\CommercialAuditRecord;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAllocation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BillingModelSwitchTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_ppo_to_monthly_closes_ppo_and_issues_one_unpaid_no_trial_invoice_atomically(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-03-11 12:00:00 UTC'));
        [$business, $admin, $version] = $this->fixture('pay_per_order');
        $service = app(BillingModelSwitchService::class);
        $preview = $service->preview($business, 'monthly_subscription', $version);
        $this->assertTrue($preview['financially_safe'], implode(' ', $preview['blocking_reasons']));
        $key = (string) Str::uuid();
        $first = $service->confirm($business, 'monthly_subscription', $version, 'Approved model switch', $key, $preview['state_version'], $admin->id);
        $second = $service->confirm($business, 'monthly_subscription', $version, 'Approved model switch', $key, $preview['state_version'], $admin->id);
        $this->assertSame($first, $second);
        $this->assertSame(2, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(1, BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->where('statement_status', 'finalized')->count());
        $sub = BusinessSubscription::where('business_id', $business->id)->sole();
        $this->assertSame('awaiting_payment', $sub->status);
        $this->assertNull($sub->trial_ends_at);
        $this->assertSame(1, SubscriptionInvoice::where('business_id', $business->id)->count());
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', 'billing_model_switch')->count());
    }

    public function test_monthly_to_ppo_uses_paid_boundary_and_lifecycle_cancels_at_boundary(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-03-11 12:00:00 UTC'));
        [$business, $admin, $version] = $this->fixture('monthly_subscription');
        $sub = app(NoTrialSubscriptionInitializer::class)->initialize($business->id, $version, CarbonImmutable::now()->subDay(), $admin->id);
        $invoice = SubscriptionInvoice::where('subscription_id', $sub->id)->sole();
        $invoice->update(['settled_minor' => $invoice->final_payable_minor, 'outstanding_minor' => 0, 'collection_status' => 'paid']);
        $payment = SubscriptionPayment::create(['business_id' => $business->id, 'amount_minor' => $invoice->final_payable_minor,
            'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'status' => 'verified', 'submitted_at' => CarbonImmutable::now(),
            'submitted_by_type' => 'user', 'submitted_by_id' => $admin->id,
            'verified_at' => CarbonImmutable::now(), 'verified_by_type' => 'user', 'verified_by_id' => $admin->id]);
        SubscriptionPaymentAllocation::create(['business_id' => $business->id, 'subscription_payment_id' => $payment->id,
            'subscription_invoice_id' => $invoice->id, 'amount_minor' => $invoice->final_payable_minor]);
        $sub->update(['status' => 'active']);
        $service = app(BillingModelSwitchService::class);
        $preview = $service->preview($business, 'pay_per_order');
        $this->assertTrue($preview['financially_safe'], implode(' ', $preview['blocking_reasons']));
        $result = $service->confirm($business, 'pay_per_order', null, 'Paid term boundary', (string) Str::uuid(), $preview['state_version'], $admin->id);
        $this->assertSame($preview['effective_at'], $result['effective_at']);
        $this->assertTrue($sub->fresh()->cancel_at_period_end);
        $this->assertSame(2, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame('finalized', $invoice->fresh()->invoice_status);
        $this->assertSame('paid', $invoice->fresh()->collection_status);
        $ended = app(SubscriptionLifecycleService::class)->evaluate($sub->id, CarbonImmutable::parse($result['effective_at']));
        $this->assertSame('cancelled', $ended->status);
    }

    public function test_unpaid_monthly_and_unauthorized_owner_are_blocked(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-03-11 12:00:00 UTC'));
        [$business, $admin, $version] = $this->fixture('monthly_subscription');
        app(NoTrialSubscriptionInitializer::class)->initialize($business->id, $version, CarbonImmutable::now()->subDay(), $admin->id);
        $url = '/api/v1/superadmin/subscription-billing/businesses/'.$business->id.'/model-switch/preview';
        $this->actingAs(User::factory()->create(['is_superadmin' => false]))->postJson($url, ['target_model' => 'pay_per_order'])->assertForbidden();
        $this->actingAs($admin)->postJson($url, ['target_model' => 'pay_per_order'])->assertOk()->assertJsonPath('data.financially_safe', false);
        $this->assertSame(1, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_reversal_atomically_unschedules_unfunded_monthly_to_ppo_switch_and_replay_is_blocked(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-03-11 12:00:00 UTC'));
        [$business, $admin, $version] = $this->fixture('monthly_subscription');
        $sub = app(NoTrialSubscriptionInitializer::class)->initialize($business->id, $version, CarbonImmutable::now()->subDay(), $admin->id);
        $invoice = SubscriptionInvoice::where('subscription_id', $sub->id)->sole();
        $payment = SubscriptionPayment::create(['business_id' => $business->id, 'amount_minor' => $invoice->final_payable_minor,
            'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'status' => 'verified', 'submitted_at' => now(),
            'submitted_by_type' => 'user', 'submitted_by_id' => $admin->id, 'verified_at' => now(),
            'verified_by_type' => 'user', 'verified_by_id' => $admin->id]);
        SubscriptionPaymentAllocation::create(['business_id' => $business->id, 'subscription_payment_id' => $payment->id,
            'subscription_invoice_id' => $invoice->id, 'amount_minor' => $invoice->final_payable_minor]);
        $invoice->update(['settled_minor' => $invoice->final_payable_minor, 'outstanding_minor' => 0, 'collection_status' => 'paid']);
        $sub->update(['status' => 'active']);
        $service = app(BillingModelSwitchService::class);
        $preview = $service->preview($business, 'pay_per_order');
        $key = (string) Str::uuid();
        $service->confirm($business, 'pay_per_order', null, 'Paid boundary', $key, $preview['state_version'], $admin->id);
        $this->assertTrue($sub->fresh()->cancel_at_period_end);

        try {
            DB::transaction(function () use ($payment, $admin): void {
                app(SubscriptionPaymentService::class)->reverse($payment->id, 'Bank reversal', $admin->id);
                throw new \RuntimeException('ROLLBACK');
            });
        } catch (\RuntimeException $exception) { $this->assertSame('ROLLBACK', $exception->getMessage()); }
        $this->assertSame('verified', $payment->fresh()->status);
        $this->assertSame(2, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());

        app(SubscriptionPaymentService::class)->reverse($payment->id, 'Bank reversal', $admin->id);
        app(SubscriptionPaymentService::class)->reverse($payment->id, 'Bank reversal', $admin->id);
        $this->assertSame('reversed', $payment->fresh()->status);
        $this->assertSame('unpaid', $invoice->fresh()->collection_status);
        $this->assertSame((int) $invoice->final_payable_minor, (int) $invoice->fresh()->outstanding_minor);
        $this->assertSame(1, SubscriptionPaymentAllocation::where('subscription_payment_id', $payment->id)->count());
        $this->assertFalse($sub->fresh()->cancel_at_period_end);
        $this->assertSame(1, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertNull(BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->sole()->effective_until);
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', 'billing_model_switch_cancelled')->count());
        $this->expectExceptionMessage('BILLING_SWITCH_CANCELLED');
        $service->confirm($business, 'pay_per_order', null, 'Paid boundary', $key, $preview['state_version'], $admin->id);
    }

    public function test_stale_confirmation_rolls_back_without_touching_other_business(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-03-11 12:00:00 UTC'));
        [$business, $admin, $version] = $this->fixture('pay_per_order');
        [$other] = $this->fixture('pay_per_order');
        $service = app(BillingModelSwitchService::class);
        $preview = $service->preview($business, 'monthly_subscription', $version);
        $this->assertTrue($preview['financially_safe']);
        try {
            $service->confirm($business, 'monthly_subscription', $version, 'Stale request', (string) Str::uuid(), str_repeat('0', 64), $admin->id);
            $this->fail('A stale preview must not switch contracts.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('STALE_PREVIEW', $exception->getMessage());
        }
        $this->assertSame(1, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(0, BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(0, BusinessSubscription::where('business_id', $business->id)->count());
        $this->assertSame(1, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $other->id)->count());
        $service->confirm($business, 'monthly_subscription', $version, 'Only this business', (string) Str::uuid(),
            $service->preview($business, 'monthly_subscription', $version)['state_version'], $admin->id);
        $this->assertSame(1, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $other->id)->count());
        $this->assertSame(0, SubscriptionInvoice::where('business_id', $other->id)->count());
    }

    public function test_unknown_ppo_fee_blocks_switch_until_reconciliation_makes_amount_reviewable(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-03-11 12:00:00 UTC'));
        [$business, $admin, $version] = $this->fixture('pay_per_order');
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Customer', 'phone' => '+923001234567']);
        $order = RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id,
            'order_number' => 'SW-'.Str::random(8), 'status' => 'completed', 'fulfillment_type' => 'delivery',
            'subtotal' => '100.00', 'delivery_fee' => '0', 'discount' => '0', 'total' => '100.00',
            'payment_method' => 'cod', 'payment_status' => 'paid', 'source' => 'web', 'is_test' => false,
            'placed_at' => CarbonImmutable::now()->subHour(), 'completed_at' => CarbonImmutable::now()->subHour()]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Meal', 'unit_price' => '100', 'quantity' => 1, 'line_total' => '100']);
        $service = app(BillingModelSwitchService::class);
        $preview = $service->preview($business, 'monthly_subscription', $version);
        $this->assertFalse($preview['financially_safe']);
        $this->assertNull($preview['ppo_cutoff']['proposed_statement_payable_minor']);
        try {
            $service->confirm($business, 'monthly_subscription', $version, 'Review fees', (string) Str::uuid(), $preview['state_version'], $admin->id);
            $this->fail('Unknown fee must block model switching.');
        } catch (\LogicException $exception) { $this->assertStringContainsString('BILLING_SWITCH_BLOCKED', $exception->getMessage()); }
        $start = CarbonImmutable::now()->setTimezone('Asia/Karachi')->startOfWeek(\Carbon\CarbonInterface::MONDAY)->utc();
        app(CommercialCutoffReconciliationService::class)->reconcile($business, $start, CarbonImmutable::now(), $admin->id, 'Review PPO fee');
        $reviewed = $service->preview($business, 'monthly_subscription', $version);
        $this->assertTrue($reviewed['financially_safe'], implode(' ', $reviewed['blocking_reasons']));
        $this->assertSame(1000, $reviewed['ppo_cutoff']['proposed_statement_payable_minor']);
        $service->confirm($business, 'monthly_subscription', $version, 'Review fees', (string) Str::uuid(), $reviewed['state_version'], $admin->id);
        $this->assertSame(1, BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->where('statement_status', 'finalized')->count());
    }

    private function fixture(string $model): array
    {
        $business = Business::create(['name' => 'Switch Test', 'slug' => 'switch-'.Str::random(8), 'type' => 'restaurant',
            'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'Asia/Karachi', 'is_active' => true, 'approval_status' => 'approved']);
        $admin = User::factory()->create(['is_superadmin' => true]);
        app(BillingContractService::class)->create($business->id, $model, CarbonImmutable::parse('2026-01-01 UTC'), 'Initial model', null, $admin->id);
        app(CommercialPricingVersionService::class)->create($business->id, ['rate_basis_points' => 1000, 'billable_sources' => ['web'],
            'eligible_value_components' => ['items'], 'discount_treatment' => 'after_discount', 'currency' => 'PKR', 'effective_from' => '2026-01-01 UTC']);
        $plan = Plan::create(['id' => 'plan-'.Str::random(8), 'name' => 'Standard', 'slug' => 'standard-'.Str::random(8),
            'price_monthly' => 0, 'currency' => 'PKR', 'max_staff_users' => 5, 'features' => [], 'is_public' => true, 'is_active' => true]);
        $version = app(SubscriptionPlanVersionService::class)->create($plan->id,
            ['price_minor' => 500000, 'currency' => 'PKR', 'staff_limit' => 5, 'features_snapshot' => []],
            CarbonImmutable::parse('2026-01-01 UTC'), 'Standard v1', null, $admin->id);
        return [$business, $admin, $version->id];
    }
}
