<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialAdminReadService;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingStatement;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class CommercialBillingContractIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_monthly_completed_order_creates_no_commercial_entry_even_with_pricing(): void
    {
        $business = $this->business('monthly-order');
        $at = Carbon::parse('2026-10-05 12:00:00 UTC');
        $this->contract($business, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, $at->copy()->subDay());
        $this->pricing($business, $at->copy()->subWeek());
        $order = $this->order($business, $at);

        $this->assertNull(app(CommercialOrderBillingService::class)->process($order->id));
        $this->assertSame(0, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());
    }

    public function test_contractless_completed_order_creates_no_commercial_entry(): void
    {
        $business = $this->business('no-contract-order');
        $at = Carbon::parse('2026-10-05 12:00:00 UTC');
        $this->pricing($business, $at->copy()->subWeek());
        $order = $this->order($business, $at);

        $this->assertNull(app(CommercialOrderBillingService::class)->process($order->id));
        $this->assertSame(0, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());
    }

    public function test_missing_completion_timestamp_creates_nothing_and_preserves_pending_entry(): void
    {
        $business = $this->business('missing-completed-at');
        $this->contract($business, BusinessBillingContract::MODEL_PAY_PER_ORDER, now()->subDay());
        $this->pricing($business, now()->subWeek());
        $order = $this->order($business, now());
        $order->update(['completed_at' => null]);

        $this->assertNull(app(CommercialOrderBillingService::class)->process($order->id));
        $this->assertSame(0, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());

        $pending = $this->pendingEntry($order);
        $this->assertSame($pending->id, app(CommercialOrderBillingService::class)->process($order->id)->id);
        $this->assertSame(OrderBillingEntry::STATUS_PENDING, $pending->fresh()->billing_status);
    }

    public function test_non_completed_order_without_completion_timestamp_creates_no_entry(): void
    {
        $business = $this->business('non-completed-no-timestamp');
        $this->contract($business, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, now()->subDay());
        $this->pricing($business, now()->subWeek());
        $order = $this->order($business, now());
        $order->update(['status' => 'cancelled', 'completed_at' => null]);

        $this->assertNull(app(CommercialOrderBillingService::class)->process($order->id));
        $this->assertSame(0, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());
    }

    public function test_open_monthly_or_contractless_statement_cannot_be_finalized_even_with_adjustment(): void
    {
        $business = $this->business('open-monthly-statement');
        $start = Carbon::parse('2026-10-05 UTC');
        $end = $start->copy()->addWeek();
        $this->contract($business, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, Carbon::parse('2026-10-01 UTC'));
        $statement = BusinessBillingStatement::create(['business_id' => $business->id, 'statement_number' => 'OPEN-'.uniqid(), 'period_start' => $start, 'period_end' => $end, 'currency' => 'PKR', 'statement_status' => BusinessBillingStatement::STATUS_OPEN, 'collection_status' => BusinessBillingStatement::COLLECTION_UNPAID]);
        \App\Models\BillingAdjustment::create(['business_id' => $business->id, 'business_billing_statement_id' => $statement->id, 'amount_minor' => 100, 'adjustment_type' => 'correction', 'currency' => 'PKR', 'reason' => 'Audit fixture']);

        $this->expectException(CommercialAccountingException::class);
        $this->expectExceptionMessage('COMMERCIAL_STATEMENT_PERIOD_NOT_PPO');
        app(CommercialStatementService::class)->finalize($statement);
    }

    public function test_ppo_completed_order_preserves_fee_calculation(): void
    {
        $business = $this->business('ppo-order');
        $at = Carbon::parse('2026-10-05 12:00:00 UTC');
        $this->contract($business, BusinessBillingContract::MODEL_PAY_PER_ORDER, $at->copy()->subWeek());
        $this->pricing($business, $at->copy()->subWeek());

        $entry = app(CommercialOrderBillingService::class)->process($this->order($business, $at)->id);

        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, $entry->billing_status);
        $this->assertSame(10000, $entry->eligible_value_minor);
        $this->assertSame(1000, $entry->fee_amount_minor);
    }

    public function test_contract_boundary_uses_half_open_completed_at_resolution(): void
    {
        $business = $this->business('boundary');
        $cutover = Carbon::parse('2026-10-06 00:00:00 UTC');
        $this->contract($business, BusinessBillingContract::MODEL_PAY_PER_ORDER, $cutover->copy()->subWeek(), $cutover);
        $this->contract($business, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, $cutover);
        $this->pricing($business, $cutover->copy()->subWeek());
        $before = $this->order($business, $cutover->copy()->subSecond());
        $at = $this->order($business, $cutover);

        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, app(CommercialOrderBillingService::class)->process($before->id)->billing_status);
        $this->assertNull(app(CommercialOrderBillingService::class)->process($at->id));
        $this->assertSame(0, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $at->id)->count());
    }

    public function test_reconciliation_skips_monthly_and_contractless_orders_but_recovers_ppo(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-10 12:00:00 UTC'));
        $at = now()->subHour();
        $monthly = $this->business('reconcile-monthly');
        $none = $this->business('reconcile-none');
        $ppo = $this->business('reconcile-ppo');
        $this->contract($monthly, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, now()->subDay());
        $this->contract($ppo, BusinessBillingContract::MODEL_PAY_PER_ORDER, now()->subDay());
        foreach ([$monthly, $none, $ppo] as $business) {
            $this->pricing($business, now()->subWeek());
        }
        $monthlyOrder = $this->order($monthly, $at);
        $noneOrder = $this->order($none, $at);
        $ppoOrder = $this->order($ppo, $at);

        Artisan::call('commercial:reconcile-order-billing');

        $this->assertSame(0, OrderBillingEntry::withoutGlobalScopes()->whereIn('restaurant_order_id', [$monthlyOrder->id, $noneOrder->id])->count());
        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $ppoOrder->id)->sole()->billing_status);
    }

    public function test_pending_entry_reconciliation_preserves_ppo_and_skips_monthly_and_contractless_history(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-10 12:00:00 UTC'));
        $at = now()->subHour();
        $ppo = $this->business('pending-ppo');
        $monthly = $this->business('pending-monthly');
        $none = $this->business('pending-none');
        $this->contract($ppo, BusinessBillingContract::MODEL_PAY_PER_ORDER, now()->subDay());
        $this->contract($monthly, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, now()->subDay());
        $this->pricing($ppo, now()->subWeek());
        $ppoEntry = $this->pendingEntry($this->order($ppo, $at));
        $monthlyEntry = $this->pendingEntry($this->order($monthly, $at));
        $noneEntry = $this->pendingEntry($this->order($none, $at));

        Artisan::call('commercial:reconcile-order-billing');

        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, $ppoEntry->fresh()->billing_status);
        $this->assertSame(OrderBillingEntry::STATUS_PENDING, $monthlyEntry->fresh()->billing_status);
        $this->assertSame(OrderBillingEntry::STATUS_PENDING, $noneEntry->fresh()->billing_status);
    }

    public function test_monthly_era_charged_anomaly_is_not_statemented(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-14 12:00:00 UTC'));
        $business = $this->business('monthly-statement');
        $completedAt = Carbon::parse('2026-10-06 12:00:00 UTC');
        $this->contract($business, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, Carbon::parse('2026-10-01 00:00:00 UTC'));
        $this->pricing($business, Carbon::parse('2026-09-01 00:00:00 UTC'));
        $this->chargedEntry($this->order($business, $completedAt));

        Artisan::call('commercial:generate-statements', ['--business' => $business->id]);

        $this->assertSame(0, BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_closed_monday_period_and_direct_monthly_only_draft_create_no_statement(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-13 12:00:00 UTC'));
        $business = $this->business('monthly-explicit-period');
        $start = Carbon::parse('2026-10-05 00:00:00 UTC');
        $end = $start->copy()->addWeek();
        $this->contract($business, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, Carbon::parse('2026-10-01 00:00:00 UTC'));
        $this->pricing($business, Carbon::parse('2026-09-01 00:00:00 UTC'));

        $this->assertSame(0, Artisan::call('commercial:generate-statements', ['--business' => $business->id, '--period' => '2026-10-05']), Artisan::output());
        $this->assertSame(0, BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->count());

        try {
            app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
            $this->fail('Monthly-only periods must not create commercial drafts.');
        } catch (CommercialAccountingException $exception) {
            $this->assertStringContainsString('COMMERCIAL_STATEMENT_PERIOD_NOT_PPO', $exception->getMessage());
        }
        $this->assertSame(0, BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_overview_excludes_monthly_anomaly_but_preserves_historical_ppo_accrual_and_receivable(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-21 12:00:00 UTC'));
        $business = $this->business('overview-isolation');
        $cutover = Carbon::parse('2026-10-13 00:00:00 UTC');
        $this->contract($business, BusinessBillingContract::MODEL_PAY_PER_ORDER, Carbon::parse('2026-10-01 00:00:00 UTC'), $cutover);
        $this->contract($business, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, $cutover);
        $this->pricing($business, Carbon::parse('2026-10-01 00:00:00 UTC'));
        $this->chargedEntry($this->order($business, Carbon::parse('2026-10-06 12:00:00 UTC')));
        $this->chargedEntry($this->order($business, Carbon::parse('2026-10-14 12:00:00 UTC')));
        BusinessBillingStatement::create(['business_id' => $business->id, 'statement_number' => 'RECV-'.uniqid(), 'period_start' => Carbon::parse('2026-10-05 UTC'), 'period_end' => Carbon::parse('2026-10-12 UTC'), 'currency' => 'PKR', 'statement_status' => BusinessBillingStatement::STATUS_FINALIZED, 'collection_status' => BusinessBillingStatement::COLLECTION_UNPAID, 'final_payable_minor' => 1000, 'outstanding_minor' => 1000, 'settled_minor' => 0]);

        $overview = app(CommercialAdminReadService::class)->overview(['period_start' => '2026-10-01', 'period_end' => '2026-11-01']);

        $this->assertSame(1, $overview['billable_orders']);
        $this->assertSame(1000, $overview['accrued_gross_fee']['minor']);
        $this->assertSame(1000, $overview['receivables']['amount_due']['minor']);
        $this->assertSame(1, app(CommercialAdminReadService::class)->allStatements(['business_id' => $business->id])->total());
    }

    public function test_historical_ppo_entry_remains_statementable_after_monthly_switch(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-21 12:00:00 UTC'));
        $business = $this->business('ppo-backlog');
        $cutover = Carbon::parse('2026-10-13 00:00:00 UTC');
        $completedAt = Carbon::parse('2026-10-06 12:00:00 UTC');
        $this->contract($business, BusinessBillingContract::MODEL_PAY_PER_ORDER, Carbon::parse('2026-09-01 00:00:00 UTC'), $cutover);
        $this->contract($business, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, $cutover);
        $this->pricing($business, Carbon::parse('2026-09-01 00:00:00 UTC'));
        $entry = app(CommercialOrderBillingService::class)->process($this->order($business, $completedAt)->id);

        Artisan::call('commercial:generate-statements', ['--business' => $business->id]);

        $statement = BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->sole();
        $this->assertTrue($statement->items()->where('order_billing_entry_id', $entry->id)->exists());
    }

    public function test_finalized_historical_ppo_statement_remains_payable_after_monthly_switch(): void
    {
        $business = $this->business('payable-history');
        $cutover = Carbon::parse('2026-10-10 00:00:00 UTC');
        $this->contract($business, BusinessBillingContract::MODEL_PAY_PER_ORDER, Carbon::parse('2026-09-01 00:00:00 UTC'), $cutover);
        $this->contract($business, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, $cutover);
        $statement = BusinessBillingStatement::create([
            'business_id' => $business->id, 'statement_number' => 'HIST-'.uniqid(),
            'period_start' => Carbon::parse('2026-10-01 UTC'), 'period_end' => Carbon::parse('2026-10-08 UTC'),
            'currency' => 'PKR', 'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => BusinessBillingStatement::COLLECTION_UNPAID, 'final_payable_minor' => 1000,
            'outstanding_minor' => 1000, 'settled_minor' => 0,
        ]);

        $payment = app(CommercialPaymentService::class)->submit($business->id, ['amount_minor' => 1000, 'currency' => 'PKR', 'payment_method' => 'bank_transfer'], 'admin');
        app(CommercialPaymentService::class)->verify($payment->id, [['statement_id' => $statement->id, 'amount_minor' => 1000]], 'admin');

        $this->assertSame(0, $statement->fresh()->outstanding_minor);
        $this->assertSame('paid', $statement->fresh()->collection_status);
    }

    private function business(string $suffix): Business
    {
        return Business::create(['name' => 'Isolation '.$suffix, 'slug' => 'isolation-'.$suffix.'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved']);
    }

    private function contract(Business $business, string $model, Carbon $from, ?Carbon $until = null): void
    {
        app(BillingContractService::class)->create($business->id, $model, $from, 'Phase 2 isolation test fixture', $until);
    }

    private function pricing(Business $business, Carbon $from): void
    {
        app(CommercialPricingVersionService::class)->create($business->id, ['billing_model' => 'percentage', 'rate_basis_points' => 1000, 'billable_sources' => ['web'], 'eligible_value_components' => ['items'], 'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed', 'billing_cycle' => 'per_order', 'currency' => 'PKR', 'effective_from' => $from]);
    }

    private function order(Business $business, Carbon $completedAt): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Fixture', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'ISO-'.uniqid(), 'status' => 'completed', 'fulfillment_type' => 'delivery', 'subtotal' => '100.00', 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => '100.00', 'payment_method' => 'cod', 'payment_status' => 'paid', 'source' => 'web', 'is_test' => false, 'placed_at' => $completedAt->copy()->subHour(), 'completed_at' => $completedAt]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Fixture item', 'unit_price' => '100.00', 'quantity' => 1, 'line_total' => '100.00']);

        return $order;
    }

    private function pendingEntry(RestaurantOrder $order): OrderBillingEntry
    {
        return OrderBillingEntry::create(['business_id' => $order->business_id, 'restaurant_order_id' => $order->id, 'order_number_snapshot' => $order->order_number, 'source_snapshot' => 'web', 'order_value_minor' => 10000, 'eligible_value_minor' => 0, 'fee_amount_minor' => 0, 'currency' => 'PKR', 'billing_status' => OrderBillingEntry::STATUS_PENDING, 'exclusion_reason' => 'missing_pricing']);
    }

    private function chargedEntry(RestaurantOrder $order): OrderBillingEntry
    {
        return OrderBillingEntry::create(['business_id' => $order->business_id, 'restaurant_order_id' => $order->id, 'order_number_snapshot' => $order->order_number, 'source_snapshot' => 'web', 'order_value_minor' => 10000, 'eligible_value_minor' => 10000, 'fee_amount_minor' => 1000, 'currency' => 'PKR', 'billing_status' => OrderBillingEntry::STATUS_CHARGED, 'calculated_at' => $order->completed_at, 'finalized_at' => $order->completed_at]);
    }
}
