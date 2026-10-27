<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Models\BillingAdjustment;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommercialWeeklyBillingSummaryTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_existing_monthly_overview_fields_remain_present_and_semantically_unchanged(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00 UTC'));
        [$owner, $business] = $this->businessWithMember('Asia/Karachi');
        $this->pricing($business);

        $this->createOrderWithFee($business, Carbon::parse('2026-10-10 10:00:00 UTC'), 12000, 1200);

        $response = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/overview')
            ->assertOk();

        // 1. Existing monthly overview fields remain present and unchanged
        $response->assertJsonStructure([
            'data' => [
                'period' => ['start', 'end', 'label'],
                'orders_handled',
                'eligible_order_value' => ['minor', 'formatted', 'currency'],
                'current_fee_rate' => ['configured', 'basis_points', 'percent', 'effective_from'],
                'estimated_charges' => ['minor', 'formatted', 'currency'],
                'pricing_explanation',
                'current_week' => [
                    'period' => ['start', 'end', 'semantics'],
                    'billable_orders',
                    'billable_sales' => ['minor', 'formatted', 'currency'],
                    'gross_fee' => ['minor', 'formatted', 'currency'],
                    'adjustments' => ['minor', 'formatted', 'currency'],
                    'estimated_fee' => ['minor', 'formatted', 'currency'],
                ],
                'receivables' => [
                    'amount_due' => ['minor', 'formatted', 'currency'],
                    'overdue' => ['minor', 'formatted', 'currency'],
                    'outstanding_bill_count',
                    'overdue_bill_count',
                    'next_due_at',
                ],
            ],
        ]);

        $response->assertJsonPath('data.period.label', 'October 2026')
            ->assertJsonPath('data.orders_handled', 1)
            ->assertJsonPath('data.eligible_order_value.minor', 12000)
            ->assertJsonPath('data.current_fee_rate.percent', '10.00%')
            ->assertJsonPath('data.estimated_charges.minor', 1200);
    }

    public function test_current_week_uses_monday_to_monday_business_local_boundaries_with_timezone(): void
    {
        // Business timezone is Asia/Karachi (UTC+5)
        // Mid-week: Wednesday 2026-10-07 14:00:00 UTC is Wednesday 2026-10-07 19:00:00+05:00
        Carbon::setTestNow(Carbon::parse('2026-10-07 14:00:00 UTC'));
        [$owner, $business] = $this->businessWithMember('Asia/Karachi');
        $this->pricing($business);

        $response = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/overview')
            ->assertOk();

        // Monday 00:00 in Asia/Karachi is 2026-10-05T00:00:00+05:00
        // Next Monday 00:00 in Asia/Karachi is 2026-10-12T00:00:00+05:00
        $response->assertJsonPath('data.current_week.period.semantics', '[start,end)')
            ->assertJsonPath('data.current_week.period.start', '2026-10-05T00:00:00+05:00')
            ->assertJsonPath('data.current_week.period.end', '2026-10-12T00:00:00+05:00');

        // Test boundary on a Monday itself: Monday 2026-10-05 00:00:00+05:00 (UTC 2026-10-04 19:00:00)
        Carbon::setTestNow(Carbon::parse('2026-10-04 19:00:00 UTC'));
        $mondayResponse = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/overview')
            ->assertOk();

        $mondayResponse->assertJsonPath('data.current_week.period.start', '2026-10-05T00:00:00+05:00')
            ->assertJsonPath('data.current_week.period.end', '2026-10-12T00:00:00+05:00');
    }

    public function test_business_timezone_boundary_includes_and_excludes_orders_accurately(): void
    {
        // Business in Asia/Karachi (UTC+5). Current week: 2026-10-05 00:00:00 to 2026-10-12 00:00:00 local
        // In UTC: 2026-10-04 19:00:00 UTC to 2026-10-11 19:00:00 UTC
        Carbon::setTestNow(Carbon::parse('2026-10-07 12:00:00 UTC'));
        [$owner, $business] = $this->businessWithMember('Asia/Karachi');
        $this->pricing($business);

        // 1. One second before week starts (Sunday 23:59:59 Karachi -> 2026-10-04 18:59:59 UTC): EXCLUDED from current week
        $this->createOrderWithFee($business, Carbon::parse('2026-10-04 18:59:59 UTC'), 5000, 500);

        // 2. Exactly at week start (Monday 00:00:00 Karachi -> 2026-10-04 19:00:00 UTC): INCLUDED
        $this->createOrderWithFee($business, Carbon::parse('2026-10-04 19:00:00 UTC'), 6000, 600);

        // 3. Right before week ends (Sunday 23:59:59 Karachi -> 2026-10-11 18:59:59 UTC): INCLUDED
        $this->createOrderWithFee($business, Carbon::parse('2026-10-11 18:59:59 UTC'), 7000, 700);

        // 4. Exactly at week end (Next Monday 00:00:00 Karachi -> 2026-10-11 19:00:00 UTC): EXCLUDED
        $this->createOrderWithFee($business, Carbon::parse('2026-10-11 19:00:00 UTC'), 8000, 800);

        $response = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/overview')
            ->assertOk();

        // Exactly 2 orders included: 6000 + 7000 = 13000 sales, 600 + 700 = 1300 fee
        $response->assertJsonPath('data.current_week.billable_orders', 2)
            ->assertJsonPath('data.current_week.billable_sales.minor', 13000)
            ->assertJsonPath('data.current_week.gross_fee.minor', 1300)
            ->assertJsonPath('data.current_week.estimated_fee.minor', 1300);
    }

    public function test_charged_entries_contribute_and_excluded_or_pending_entries_do_not_contribute_to_weekly(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 12:00:00 UTC'));
        [$owner, $business] = $this->businessWithMember('UTC');
        $this->pricing($business);

        // 1. Charged order
        $this->createOrderWithFee($business, Carbon::parse('2026-10-06 10:00:00 UTC'), 10000, 1000);

        // 2. Excluded order (manual source)
        $this->createExcludedOrder($business, Carbon::parse('2026-10-06 11:00:00 UTC'));

        // 3. Pending order (order not completed / pending status)
        $this->createPendingOrder($business, Carbon::parse('2026-10-06 12:00:00 UTC'));

        $response = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/overview')
            ->assertOk();

        // Only the 1 charged order is billable
        $response->assertJsonPath('data.current_week.billable_orders', 1)
            ->assertJsonPath('data.current_week.billable_sales.minor', 10000)
            ->assertJsonPath('data.current_week.gross_fee.minor', 1000)
            ->assertJsonPath('data.current_week.estimated_fee.minor', 1000);
    }

    public function test_weekly_gross_fee_is_exact_minor_unit_sum(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 12:00:00 UTC'));
        [$owner, $business] = $this->businessWithMember('UTC');
        $this->pricing($business);

        // Order 1: 15000 minor eligible, at 10% rate -> 1500 minor fee
        $this->createOrderWithFee($business, Carbon::parse('2026-10-06 10:00:00 UTC'), 15000, 1500);
        // Order 2: 25000 minor eligible, at 10% rate -> 2500 minor fee
        $this->createOrderWithFee($business, Carbon::parse('2026-10-06 11:00:00 UTC'), 25000, 2500);

        $response = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/overview')
            ->assertOk();

        $response->assertJsonPath('data.current_week.billable_orders', 2)
            ->assertJsonPath('data.current_week.billable_sales.minor', 40000)
            ->assertJsonPath('data.current_week.gross_fee.minor', 4000)
            ->assertJsonPath('data.current_week.gross_fee.formatted', 'Rs. 40.00');
    }

    public function test_weekly_adjustment_handling_adjusts_estimated_fee_correctly(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 12:00:00 UTC'));
        [$owner, $business] = $this->businessWithMember('UTC');
        $this->pricing($business);

        $order = $this->createOrderWithFee($business, Carbon::parse('2026-10-06 10:00:00 UTC'), 10000, 1000);

        // Add a credit adjustment (-300 minor) attached to this order billing entry
        BillingAdjustment::create([
            'business_id' => $business->id,
            'order_billing_entry_id' => $order->billingEntry->id,
            'adjustment_type' => BillingAdjustment::TYPE_REFUND,
            'currency' => 'PKR',
            'amount_minor' => -300,
            'reason' => 'Customer promotional discount refund',
        ]);

        $response = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/overview')
            ->assertOk();

        $response->assertJsonPath('data.current_week.gross_fee.minor', 1000)
            ->assertJsonPath('data.current_week.adjustments.minor', -300)
            ->assertJsonPath('data.current_week.estimated_fee.minor', 700);

        // Exceeding credit cannot make estimated_fee negative (capped at 0)
        BillingAdjustment::create([
            'business_id' => $business->id,
            'order_billing_entry_id' => $order->billingEntry->id,
            'adjustment_type' => BillingAdjustment::TYPE_REFUND,
            'currency' => 'PKR',
            'amount_minor' => -1000,
            'reason' => 'Excess credit adjustment',
        ]);

        $cappedResponse = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/overview')
            ->assertOk();

        $cappedResponse->assertJsonPath('data.current_week.gross_fee.minor', 1000)
            ->assertJsonPath('data.current_week.adjustments.minor', -1300)
            ->assertJsonPath('data.current_week.estimated_fee.minor', 0);
    }

    public function test_weekly_adjustment_attribution_strictly_includes_charged_and_excludes_non_billable_entry(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 12:00:00 UTC'));
        [$owner, $business] = $this->businessWithMember('UTC');
        $this->pricing($business);

        // A. Charged weekly entry (gross fee 1000 minor)
        $chargedOrder = $this->createOrderWithFee($business, Carbon::parse('2026-10-06 10:00:00 UTC'), 10000, 1000);

        // B. Excluded weekly entry (fee 0 minor, manual source)
        $excludedOrder = $this->createExcludedOrder($business, Carbon::parse('2026-10-06 11:00:00 UTC'));

        // C. Mix:
        // Adjustment on charged entry = -300 minor
        BillingAdjustment::create([
            'business_id' => $business->id,
            'order_billing_entry_id' => $chargedOrder->billingEntry->id,
            'adjustment_type' => BillingAdjustment::TYPE_REFUND,
            'currency' => 'PKR',
            'amount_minor' => -300,
            'reason' => 'Charged entry promotional adjustment',
        ]);

        // Adjustment on excluded entry = -700 minor (must NOT be included in current_week)
        BillingAdjustment::create([
            'business_id' => $business->id,
            'order_billing_entry_id' => $excludedOrder->billingEntry->id,
            'adjustment_type' => BillingAdjustment::TYPE_REFUND,
            'currency' => 'PKR',
            'amount_minor' => -700,
            'reason' => 'Excluded entry manual gesture',
        ]);

        $response = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/overview')
            ->assertOk();

        // D. Weekly adjustments must be exactly -300 (not -1000), and estimated_fee must be 700 (1000 - 300)
        $response->assertJsonPath('data.current_week.billable_orders', 1)
            ->assertJsonPath('data.current_week.gross_fee.minor', 1000)
            ->assertJsonPath('data.current_week.adjustments.minor', -300)
            ->assertJsonPath('data.current_week.estimated_fee.minor', 700);
    }

    public function test_valid_adjustment_attached_directly_to_open_weekly_statement_is_included(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 12:00:00 UTC'));
        [$owner, $business] = $this->businessWithMember('UTC');
        $this->pricing($business);

        $this->createOrderWithFee($business, Carbon::parse('2026-10-06 10:00:00 UTC'), 10000, 1000);

        // Open statement covering this week (Monday 2026-10-05 to Monday 2026-10-12)
        $openStatement = BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-OPEN-WEEK',
            'statement_status' => BusinessBillingStatement::STATUS_OPEN,
            'collection_status' => 'unpaid',
            'period_start' => Carbon::parse('2026-10-05 00:00:00 UTC'),
            'period_end' => Carbon::parse('2026-10-12 00:00:00 UTC'),
            'due_at' => null,
            'outstanding_minor' => 1000,
            'final_payable_minor' => 1000,
            'settled_minor' => 0,
            'gross_fee_minor' => 1000,
            'adjustments_minor' => 0,
            'eligible_order_value_minor' => 10000,
            'billable_orders' => 1,
            'currency' => 'PKR',
        ]);

        // E. Valid adjustment attached directly to an open weekly statement
        BillingAdjustment::create([
            'business_id' => $business->id,
            'business_billing_statement_id' => $openStatement->id,
            'order_billing_entry_id' => null,
            'adjustment_type' => BillingAdjustment::TYPE_MANUAL,
            'currency' => 'PKR',
            'amount_minor' => -250,
            'reason' => 'Statement-level courtesy discount',
        ]);

        $response = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/overview')
            ->assertOk();

        $response->assertJsonPath('data.current_week.gross_fee.minor', 1000)
            ->assertJsonPath('data.current_week.adjustments.minor', -250)
            ->assertJsonPath('data.current_week.estimated_fee.minor', 750);
    }

    public function test_receivables_only_counts_finalized_outstanding_statements_and_ignores_open(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00 UTC'));
        [$owner, $business] = $this->businessWithMember('UTC');

        // Finalized statement with outstanding = 5000
        BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-FIN-1',
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'unpaid',
            'period_start' => Carbon::parse('2026-09-28 00:00:00 UTC'),
            'period_end' => Carbon::parse('2026-10-05 00:00:00 UTC'),
            'due_at' => Carbon::parse('2026-10-20 00:00:00 UTC'),
            'outstanding_minor' => 5000,
            'final_payable_minor' => 5000,
            'settled_minor' => 0,
            'gross_fee_minor' => 5000,
            'adjustments_minor' => 0,
            'eligible_order_value_minor' => 50000,
            'billable_orders' => 5,
            'currency' => 'PKR',
        ]);

        // Open statement with outstanding = 8000 (must NOT contribute to receivables)
        BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-OPEN-1',
            'statement_status' => BusinessBillingStatement::STATUS_OPEN,
            'collection_status' => 'unpaid',
            'period_start' => Carbon::parse('2026-10-05 00:00:00 UTC'),
            'period_end' => Carbon::parse('2026-10-12 00:00:00 UTC'),
            'due_at' => null,
            'outstanding_minor' => 8000,
            'final_payable_minor' => 8000,
            'settled_minor' => 0,
            'gross_fee_minor' => 8000,
            'adjustments_minor' => 0,
            'eligible_order_value_minor' => 80000,
            'billable_orders' => 8,
            'currency' => 'PKR',
        ]);

        $response = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/overview')
            ->assertOk();

        // Amount due is only the 5000 from the finalized statement
        $response->assertJsonPath('data.receivables.amount_due.minor', 5000)
            ->assertJsonPath('data.receivables.outstanding_bill_count', 1);
    }

    public function test_receivables_overdue_and_future_due_and_next_due_at(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00 UTC'));
        [$owner, $business] = $this->businessWithMember('UTC');

        // Statement 1: Overdue (due_at in past: 2026-10-10) -> outstanding 3000
        BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-OVERDUE-1',
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'unpaid',
            'period_start' => Carbon::parse('2026-09-21 00:00:00 UTC'),
            'period_end' => Carbon::parse('2026-09-28 00:00:00 UTC'),
            'due_at' => Carbon::parse('2026-10-10 00:00:00 UTC'),
            'outstanding_minor' => 3000,
            'final_payable_minor' => 3000,
            'settled_minor' => 0,
            'gross_fee_minor' => 3000,
            'adjustments_minor' => 0,
            'eligible_order_value_minor' => 30000,
            'billable_orders' => 3,
            'currency' => 'PKR',
        ]);

        // Statement 2: Future due (due_at 2026-10-18) -> outstanding 4000
        BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-FUTURE-1',
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'unpaid',
            'period_start' => Carbon::parse('2026-09-28 00:00:00 UTC'),
            'period_end' => Carbon::parse('2026-10-05 00:00:00 UTC'),
            'due_at' => Carbon::parse('2026-10-18 00:00:00 UTC'),
            'outstanding_minor' => 4000,
            'final_payable_minor' => 4000,
            'settled_minor' => 0,
            'gross_fee_minor' => 4000,
            'adjustments_minor' => 0,
            'eligible_order_value_minor' => 40000,
            'billable_orders' => 4,
            'currency' => 'PKR',
        ]);

        // Statement 3: Future due later (due_at 2026-10-25) -> outstanding 5000
        BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-FUTURE-2',
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'unpaid',
            'period_start' => Carbon::parse('2026-10-05 00:00:00 UTC'),
            'period_end' => Carbon::parse('2026-10-12 00:00:00 UTC'),
            'due_at' => Carbon::parse('2026-10-25 00:00:00 UTC'),
            'outstanding_minor' => 5000,
            'final_payable_minor' => 5000,
            'settled_minor' => 0,
            'gross_fee_minor' => 5000,
            'adjustments_minor' => 0,
            'eligible_order_value_minor' => 50000,
            'billable_orders' => 5,
            'currency' => 'PKR',
        ]);

        // Statement 4: Fully paid (outstanding = 0) -> must not contribute
        BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-PAID-1',
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'paid',
            'period_start' => Carbon::parse('2026-09-14 00:00:00 UTC'),
            'period_end' => Carbon::parse('2026-09-21 00:00:00 UTC'),
            'due_at' => Carbon::parse('2026-09-30 00:00:00 UTC'),
            'outstanding_minor' => 0,
            'final_payable_minor' => 2000,
            'settled_minor' => 2000,
            'gross_fee_minor' => 2000,
            'adjustments_minor' => 0,
            'eligible_order_value_minor' => 20000,
            'billable_orders' => 2,
            'currency' => 'PKR',
        ]);

        $response = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/overview')
            ->assertOk();

        // Total amount due: 3000 + 4000 + 5000 = 12000
        $response->assertJsonPath('data.receivables.amount_due.minor', 12000)
            ->assertJsonPath('data.receivables.outstanding_bill_count', 3)
            // Overdue subset: 3000
            ->assertJsonPath('data.receivables.overdue.minor', 3000)
            ->assertJsonPath('data.receivables.overdue_bill_count', 1)
            // Next due at is earliest non-overdue: 2026-10-18T00:00:00+00:00
            ->assertJsonPath('data.receivables.next_due_at', '2026-10-18T00:00:00+00:00');
    }

    public function test_when_all_outstanding_statements_are_overdue_next_due_at_is_null(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00 UTC'));
        [$owner, $business] = $this->businessWithMember('UTC');

        BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-ALL-OVERDUE',
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'unpaid',
            'period_start' => Carbon::parse('2026-09-21 00:00:00 UTC'),
            'period_end' => Carbon::parse('2026-09-28 00:00:00 UTC'),
            'due_at' => Carbon::parse('2026-10-05 00:00:00 UTC'),
            'outstanding_minor' => 3000,
            'final_payable_minor' => 3000,
            'settled_minor' => 0,
            'gross_fee_minor' => 3000,
            'adjustments_minor' => 0,
            'eligible_order_value_minor' => 30000,
            'billable_orders' => 3,
            'currency' => 'PKR',
        ]);

        $response = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/overview')
            ->assertOk();

        $response->assertJsonPath('data.receivables.amount_due.minor', 3000)
            ->assertJsonPath('data.receivables.overdue.minor', 3000)
            ->assertJsonPath('data.receivables.outstanding_bill_count', 1)
            ->assertJsonPath('data.receivables.overdue_bill_count', 1)
            ->assertJsonPath('data.receivables.next_due_at', null);
    }

    public function test_pending_payment_claim_does_not_reduce_amount_due_until_verified(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00 UTC'));
        [$owner, $business] = $this->businessWithMember('UTC');

        $statement = BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-VERIFY-1',
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'unpaid',
            'period_start' => Carbon::parse('2026-09-28 00:00:00 UTC'),
            'period_end' => Carbon::parse('2026-10-05 00:00:00 UTC'),
            'due_at' => Carbon::parse('2026-10-20 00:00:00 UTC'),
            'outstanding_minor' => 10000,
            'final_payable_minor' => 10000,
            'settled_minor' => 0,
            'gross_fee_minor' => 10000,
            'adjustments_minor' => 0,
            'eligible_order_value_minor' => 100000,
            'billable_orders' => 10,
            'currency' => 'PKR',
        ]);

        // 1. Initial overview shows amount_due = 10000
        $response1 = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/overview')
            ->assertOk();
        $response1->assertJsonPath('data.receivables.amount_due.minor', 10000);

        // 2. Submit a payment claim (status = pending_verification)
        $paymentService = app(CommercialPaymentService::class);
        $payment = $paymentService->submit($business->id, [
            'amount_minor' => 10000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'external_reference' => 'TXN-TEST-1234',
        ], $owner->id);

        $this->assertSame('pending_verification', $payment->status);

        // Pending payment must NOT reduce amount_due
        $response2 = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/overview')
            ->assertOk();
        $response2->assertJsonPath('data.receivables.amount_due.minor', 10000)
            ->assertJsonPath('data.receivables.outstanding_bill_count', 1);

        // 3. SuperAdmin verifies the payment and allocates to the statement
        $paymentService->verify($payment->id, [
            ['statement_id' => $statement->id, 'amount_minor' => 10000],
        ], 'admin-1');

        // Now statement outstanding is 0, so amount_due reflects the verified settlement
        $response3 = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/overview')
            ->assertOk();
        $response3->assertJsonPath('data.receivables.amount_due.minor', 0)
            ->assertJsonPath('data.receivables.overdue.minor', 0)
            ->assertJsonPath('data.receivables.outstanding_bill_count', 0)
            ->assertJsonPath('data.receivables.next_due_at', null);
    }

    private function businessWithMember(string $timezone = 'UTC'): array
    {
        $business = Business::create([
            'name' => 'Weekly Billing Business '.uniqid(),
            'slug' => 'weekly-billing-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => $timezone,
            'is_active' => true,
            'approval_status' => 'approved',
            'commercial_billing_status' => 'active',
        ]);
        $this->provisionPayPerOrderContract($business);
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        return [$owner, $business];
    }

    private function pricing(Business $business): void
    {
        app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage',
            'rate_basis_points' => 1000,
            'billable_sources' => ['web'],
            'eligible_value_components' => ['items', 'delivery'],
            'discount_treatment' => 'after_discount',
            'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order',
            'currency' => 'PKR',
            'effective_from' => now()->subMonth(),
        ]);
    }

    private function createOrderWithFee(Business $business, Carbon $completedAt, int $eligibleMinor, int $feeMinor): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Cust '.uniqid(), 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $subtotal = number_format(($eligibleMinor - 2000) / 100, 2, '.', '');
        $total = number_format($eligibleMinor / 100, 2, '.', '');

        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'ORD-'.uniqid(),
            'status' => 'completed',
            'fulfillment_type' => 'delivery',
            'subtotal' => $subtotal,
            'delivery_fee' => '20.00',
            'discount' => '0.00',
            'total' => $total,
            'payment_method' => 'cod',
            'payment_status' => 'paid',
            'source' => 'web',
            'is_test' => false,
            'placed_at' => $completedAt->copy()->subMinutes(30),
            'completed_at' => $completedAt,
        ]);

        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id,
            'item_name_snapshot' => 'Pizza',
            'unit_price' => $subtotal,
            'quantity' => 1,
            'variant_price_adjustment' => '0.00',
            'line_total' => $subtotal,
        ]);

        app(CommercialOrderBillingService::class)->process($order->id);

        return $order->fresh('billingEntry');
    }

    private function createExcludedOrder(Business $business, Carbon $completedAt): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Cust '.uniqid(), 'phone' => '+92300'.random_int(1000000, 9999999)]);

        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'EXC-'.uniqid(),
            'status' => 'completed',
            'fulfillment_type' => 'delivery',
            'subtotal' => '100.00',
            'delivery_fee' => '20.00',
            'discount' => '0.00',
            'total' => '120.00',
            'payment_method' => 'cod',
            'payment_status' => 'paid',
            'source' => 'manual', // Manual is not billable -> excluded
            'is_test' => false,
            'placed_at' => $completedAt->copy()->subMinutes(30),
            'completed_at' => $completedAt,
        ]);

        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id,
            'item_name_snapshot' => 'Manual Item',
            'unit_price' => '100.00',
            'quantity' => 1,
            'variant_price_adjustment' => '0.00',
            'line_total' => '100.00',
        ]);

        app(CommercialOrderBillingService::class)->process($order->id);

        return $order->fresh('billingEntry');
    }

    private function createPendingOrder(Business $business, Carbon $placedAt): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Cust '.uniqid(), 'phone' => '+92300'.random_int(1000000, 9999999)]);

        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'PND-'.uniqid(),
            'status' => 'pending', // Not completed yet
            'fulfillment_type' => 'delivery',
            'subtotal' => '100.00',
            'delivery_fee' => '20.00',
            'discount' => '0.00',
            'total' => '120.00',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'source' => 'web',
            'is_test' => false,
            'placed_at' => $placedAt,
            'completed_at' => null,
        ]);

        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id,
            'item_name_snapshot' => 'Pending Item',
            'unit_price' => '100.00',
            'quantity' => 1,
            'variant_price_adjustment' => '0.00',
            'line_total' => '100.00',
        ]);

        return $order;
    }
}
