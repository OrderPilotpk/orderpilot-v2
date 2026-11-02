<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessSubscription;
use App\Models\CommercialPayment;
use App\Models\CommercialPaymentProof;
use App\Models\OrderBillingEntry;
use App\Models\Plan;
use App\Models\RestaurantOrder;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentProof;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UnifiedFinanceAdminApiTest extends TestCase
{
    use RefreshDatabase;

    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->superadmin = User::factory()->create([
            'is_superadmin' => true,
        ]);
    }

    private function createTestBusiness(string $name): Business
    {
        return Business::create([
            'name' => $name,
            'slug' => 'test-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
    }

    public function test_superadmin_can_fetch_unified_finance_overview_with_authoritative_kpis(): void
    {
        $now = CarbonImmutable::parse('2026-10-15 12:00:00');
        CarbonImmutable::setTestNow($now);

        // 1. Create a PPO restaurant with finalized statement, overdue statement, and accrued order fee
        $ppoBiz = $this->createTestBusiness('Karachi Biryani House');
        $ppoBiz->update(['commercial_billing_status' => 'active']);
        BusinessBillingContract::create([
            'business_id' => $ppoBiz->id,
            'billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER,
            'effective_from' => $now->subMonths(2),
            'reason' => 'Test PPO contract',
        ]);

        // Finalized statement in period (due in future)
        BusinessBillingStatement::create([
            'id' => '11111111-1111-1111-1111-111111111111',
            'business_id' => $ppoBiz->id,
            'statement_number' => 'ST-PPO-001',
            'period_start' => $now->startOfMonth(),
            'period_end' => $now->endOfMonth(),
            'billable_orders' => 10,
            'included_order_count' => 10,
            'eligible_order_value_minor' => 1000000,
            'gross_fee_minor' => 50000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 50000,
            'settled_minor' => 20000,
            'outstanding_minor' => 30000,
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'partial',
            'finalized_at' => $now->subDays(5),
            'due_at' => $now->addDays(5),
            'currency' => 'PKR',
        ]);

        // Overdue finalized statement
        BusinessBillingStatement::create([
            'id' => '22222222-2222-2222-2222-222222222222',
            'business_id' => $ppoBiz->id,
            'statement_number' => 'ST-PPO-OVERDUE',
            'period_start' => $now->subMonth()->startOfMonth(),
            'period_end' => $now->subMonth()->endOfMonth(),
            'billable_orders' => 5,
            'included_order_count' => 5,
            'eligible_order_value_minor' => 500000,
            'gross_fee_minor' => 25000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 25000,
            'settled_minor' => 0,
            'outstanding_minor' => 25000,
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'unpaid',
            'finalized_at' => $now->subMonth(),
            'due_at' => $now->subDays(2), // Overdue!
            'currency' => 'PKR',
        ]);

        // Unfinalized completed order entry (PPO Accrued fee - NOT in Finalized Billed)
        $pricing = \App\Models\BusinessBillingPricingVersion::create([
            'business_id' => $ppoBiz->id,
            'version' => 1,
            'billing_model' => 'percentage',
            'rate_basis_points' => 500,
            'currency' => 'PKR',
            'billable_sources' => ['web'],
            'eligible_value_components' => ['total'],
            'discount_treatment' => 'after_discount',
            'effective_from' => $now->subMonths(2),
        ]);
        $customer = \App\Models\Customer::create([
            'business_id' => $ppoBiz->id,
            'name' => 'Test Customer',
            'phone' => '+923001234567',
        ]);
        $order = RestaurantOrder::create([
            'business_id' => $ppoBiz->id,
            'customer_id' => $customer->id,
            'order_number' => 'ORD-'.uniqid(),
            'status' => 'completed',
            'fulfillment_type' => 'delivery',
            'subtotal' => 1500,
            'total' => 1500,
            'placed_at' => $now->subDays(1),
            'completed_at' => $now->subDays(1),
        ]);
        OrderBillingEntry::create([
            'business_id' => $ppoBiz->id,
            'restaurant_order_id' => $order->id,
            'order_number_snapshot' => $order->order_number,
            'source_snapshot' => 'web',
            'pricing_version_id' => $pricing->id,
            'order_value_minor' => 150000,
            'eligible_value_minor' => 150000,
            'billing_model_snapshot' => 'percentage',
            'rate_snapshot_basis_points' => 500,
            'fee_amount_minor' => 7500,
            'currency' => 'PKR',
            'billing_status' => OrderBillingEntry::STATUS_CHARGED,
        ]);

        // 2. Create a Monthly restaurant with finalized invoice, overdue invoice, upcoming trial invoice, and void invoice
        $monthlyBiz = $this->createTestBusiness('Lahore Burger Co');
        BusinessBillingContract::create([
            'business_id' => $monthlyBiz->id,
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'effective_from' => $now->subMonths(2),
            'reason' => 'Test Monthly contract',
        ]);

        $plan = Plan::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'Pro Monthly',
            'slug' => 'pro-monthly-'.uniqid(),
            'price_monthly' => 5000,
            'price_yearly' => 50000,
            'currency' => 'PKR',
            'max_staff_users' => 5,
            'features' => ['whatsapp' => true],
            'is_active' => true,
        ]);
        $planVersion = SubscriptionPlanVersion::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'plan_id' => $plan->id,
            'version' => 1,
            'price_minor' => 500000,
            'currency' => 'PKR',
            'staff_limit' => 5,
            'features_snapshot' => ['whatsapp' => true],
            'reason' => 'Test plan version',
            'effective_from' => $now->subMonths(2),
        ]);

        $sub = BusinessSubscription::create([
            'business_id' => $monthlyBiz->id,
            'plan_id' => $plan->id,
            'plan_version_id' => $planVersion->id,
            'status' => BusinessSubscription::STATUS_ACTIVE,
            'currency' => 'PKR',
            'current_guard' => 'current',
            'current_period_start' => $now->startOfMonth(),
            'current_period_end' => $now->endOfMonth(),
        ]);

        // Finalized Monthly invoice in period (due in future)
        SubscriptionInvoice::create([
            'id' => '44444444-4444-4444-4444-444444444444',
            'business_id' => $monthlyBiz->id,
            'subscription_id' => $sub->id,
            'plan_version_id' => $planVersion->id,
            'invoice_number' => 'INV-2026-001',
            'period_start' => $now->startOfMonth(),
            'period_end' => $now->endOfMonth(),
            'amount_minor' => 500000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 500000,
            'settled_minor' => 200000,
            'outstanding_minor' => 300000,
            'currency' => 'PKR',
            'invoice_status' => 'finalized',
            'collection_status' => 'partial',
            'issued_at' => $now->startOfMonth(),
            'finalized_at' => $now->startOfMonth(),
            'due_at' => $now->addDays(10),
            'plan_snapshot' => [],
            'receiving_accounts_snapshot' => [],
        ]);

        // Overdue finalized Monthly invoice
        SubscriptionInvoice::create([
            'id' => '55555555-5555-5555-5555-555555555555',
            'business_id' => $monthlyBiz->id,
            'subscription_id' => $sub->id,
            'plan_version_id' => $planVersion->id,
            'invoice_number' => 'INV-2026-OVERDUE',
            'period_start' => $now->subMonth()->startOfMonth(),
            'period_end' => $now->subMonth()->endOfMonth(),
            'amount_minor' => 100000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 100000,
            'settled_minor' => 0,
            'outstanding_minor' => 100000,
            'currency' => 'PKR',
            'invoice_status' => 'finalized',
            'collection_status' => 'unpaid',
            'issued_at' => $now->subMonth(),
            'finalized_at' => $now->subMonth(),
            'due_at' => $now->subDays(3), // Past due!
            'plan_snapshot' => [],
            'receiving_accounts_snapshot' => [],
        ]);

        // Upcoming trial invoice (due in future - MUST NOT count as overdue)
        SubscriptionInvoice::create([
            'id' => '66666666-6666-6666-6666-666666666666',
            'business_id' => $monthlyBiz->id,
            'subscription_id' => $sub->id,
            'plan_version_id' => $planVersion->id,
            'invoice_number' => 'INV-2026-TRIAL',
            'period_start' => $now->addMonth()->startOfMonth(),
            'period_end' => $now->addMonth()->endOfMonth(),
            'amount_minor' => 500000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 500000,
            'settled_minor' => 0,
            'outstanding_minor' => 500000,
            'currency' => 'PKR',
            'invoice_status' => 'finalized',
            'collection_status' => 'unpaid',
            'issued_at' => $now->addMonth()->startOfMonth(),
            'finalized_at' => $now->addMonth()->startOfMonth(),
            'due_at' => $now->addMonth()->addDays(14), // Future due date in next month!
            'plan_snapshot' => [],
            'receiving_accounts_snapshot' => [],
        ]);

        // Void invoice (MUST NOT count in receivables or billed)
        SubscriptionInvoice::create([
            'id' => '77777777-7777-7777-7777-777777777777',
            'business_id' => $monthlyBiz->id,
            'subscription_id' => $sub->id,
            'plan_version_id' => $planVersion->id,
            'invoice_number' => 'INV-2026-VOID',
            'period_start' => $now->subDays(1),
            'period_end' => $now->addDays(29),
            'amount_minor' => 999999,
            'adjustments_minor' => 0,
            'final_payable_minor' => 999999,
            'settled_minor' => 0,
            'outstanding_minor' => 999999,
            'currency' => 'PKR',
            'invoice_status' => 'voided',
            'collection_status' => 'superseded',
            'issued_at' => $now->subDays(1),
            'finalized_at' => $now->subDays(1),
            'due_at' => $now->subDays(1),
            'plan_snapshot' => [],
            'receiving_accounts_snapshot' => [],
        ]);

        // Non-PKR receivable (USD) to verify currency isolation
        SubscriptionInvoice::create([
            'id' => '88888888-8888-8888-8888-888888888888',
            'business_id' => $monthlyBiz->id,
            'subscription_id' => $sub->id,
            'plan_version_id' => $planVersion->id,
            'invoice_number' => 'INV-USD-001',
            'period_start' => $now->subDays(2),
            'period_end' => $now->addDays(28),
            'amount_minor' => 5000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 5000,
            'settled_minor' => 0,
            'outstanding_minor' => 5000,
            'currency' => 'USD',
            'invoice_status' => 'finalized',
            'collection_status' => 'unpaid',
            'issued_at' => $now->subDays(2),
            'finalized_at' => $now->subDays(2),
            'due_at' => $now->addDays(7),
            'plan_snapshot' => [],
            'receiving_accounts_snapshot' => [],
        ]);

        // Payments: verified monthly payment in period
        SubscriptionPayment::create([
            'id' => '99999999-9999-9999-9999-999999999999',
            'business_id' => $monthlyBiz->id,
            'amount_minor' => 200000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'status' => 'verified',
            'submitted_at' => $now->subDays(3),
            'verified_at' => $now->subDays(3),
            'submitted_by_type' => 'business_user',
        ]);

        // Pending unverified claim (MUST NOT count in verified collected)
        CommercialPayment::create([
            'id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
            'business_id' => $ppoBiz->id,
            'amount_minor' => 15000,
            'currency' => 'PKR',
            'payment_method' => 'raast',
            'status' => 'pending_verification',
            'submitted_at' => $now->subHours(2),
            'submitted_by_type' => 'business_user',
        ]);

        // Query the unified endpoint
        $response = $this->actingAs($this->superadmin)->getJson('/api/v1/superadmin/finance/overview?model=all');
        $response->assertOk();
        $data = $response->json('data');

        // Verify Finalized Billed (PPO 50,000 + Monthly 500,000 = 550,000 minor)
        $this->assertSame(550000, $data['finalized_billed']['minor']);
        $this->assertSame(50000, $data['finalized_billed']['breakdown']['ppo_minor']);
        $this->assertSame(500000, $data['finalized_billed']['breakdown']['monthly_minor']);

        // Verify Verified Collected (PPO 20,000 + Monthly 200,000 = 220,000 minor)
        // Pending claim of 15,000 is NOT included!
        $this->assertSame(220000, $data['verified_collected']['minor']);

        // Verify Outstanding (PPO 30,000 + 25,000 = 55,000; Monthly 300,000 + 100,000 + 500,000 = 900,000; total = 955,000)
        // Void invoice (999,999) is excluded!
        $this->assertSame(955000, $data['outstanding']['minor']);
        $this->assertSame(55000, $data['outstanding']['breakdown']['ppo_minor']);
        $this->assertSame(900000, $data['outstanding']['breakdown']['monthly_minor']);

        // Verify Overdue (PPO 25,000 + Monthly 100,000 = 125,000 minor)
        // Upcoming trial invoice is NOT counted as overdue!
        $this->assertSame(125000, $data['overdue']['minor']);
        $this->assertSame(2, $data['overdue']['items_count']);
        $this->assertSame(25000, $data['overdue']['breakdown']['ppo_minor']);
        $this->assertSame(100000, $data['overdue']['breakdown']['monthly_minor']);

        // Verify PPO Accrued fee is separate and NOT in Finalized Billed
        $this->assertSame(7500, $data['ppo_accrued_fees']['minor']);

        // Verify Monthly Active Paid & Run Rate
        $this->assertSame(1, $data['monthly_active_paid']['active_paid_subscriptions']);
        $this->assertSame(500000, $data['monthly_run_rate']['minor']);

        // Verify Attention Queue
        $this->assertSame(2, $data['attention_queue']['overdue_bills']['total_count']);
        $this->assertSame(1, $data['attention_queue']['pending_claims']['total_count']);

        // Verify Multi-currency USD is isolated
        $this->assertNotEmpty($data['non_pkr_receivables']);
        $this->assertSame('USD', $data['non_pkr_receivables'][0]['currency']);
        $this->assertSame(5000, $data['non_pkr_receivables'][0]['outstanding_minor']);

        CarbonImmutable::setTestNow(null);
    }

    public function test_superadmin_can_paginate_unified_payments_queue_chronologically(): void
    {
        $now = CarbonImmutable::parse('2026-10-20 10:00:00');

        $bizA = $this->createTestBusiness('Pizza House');
        $bizB = $this->createTestBusiness('Burger House');

        // PPO Payment 1: 10:00 AM
        $payPpo1 = CommercialPayment::create([
            'business_id' => $bizA->id,
            'amount_minor' => 10000,
            'currency' => 'PKR',
            'payment_method' => 'raast',
            'external_reference' => 'REF-PPO-1',
            'status' => 'pending_verification',
            'submitted_at' => $now->subHours(2),
            'submitted_by_type' => 'business_user',
        ]);

        // Monthly Payment 1: 11:00 AM (Newer than PPO 1)
        $paySub1 = SubscriptionPayment::create([
            'business_id' => $bizB->id,
            'amount_minor' => 20000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'external_reference' => 'REF-SUB-1',
            'status' => 'pending_verification',
            'submitted_at' => $now->subHour(),
            'submitted_by_type' => 'business_user',
        ]);

        // PPO Payment 2: 12:00 PM (Newest)
        $payPpo2 = CommercialPayment::create([
            'business_id' => $bizA->id,
            'amount_minor' => 30000,
            'currency' => 'PKR',
            'payment_method' => 'easypaisa',
            'external_reference' => 'REF-PPO-2',
            'status' => 'pending_verification',
            'submitted_at' => $now,
            'submitted_by_type' => 'business_user',
        ]);

        // Query model=all, status=pending_verification
        $response = $this->actingAs($this->superadmin)->getJson('/api/v1/superadmin/finance/payments?model=all&status=pending_verification');
        $response->assertOk();
        $data = $response->json('data');
        $meta = $response->json('meta');

        // Total 3 records
        $this->assertSame(3, $meta['total']);
        $this->assertCount(3, $data);

        // Strict chronological descending order:
        // 1. PPO Payment 2 (12:00)
        // 2. Monthly Payment 1 (11:00)
        // 3. PPO Payment 1 (10:00)
        $this->assertSame($payPpo2->id, $data[0]['id']);
        $this->assertSame('pay_per_order', $data[0]['billing_model']);

        $this->assertSame($paySub1->id, $data[1]['id']);
        $this->assertSame('monthly_subscription', $data[1]['billing_model']);

        $this->assertSame($payPpo1->id, $data[2]['id']);
        $this->assertSame('pay_per_order', $data[2]['billing_model']);

        // Filter by model=ppo
        $ppoResponse = $this->actingAs($this->superadmin)->getJson('/api/v1/superadmin/finance/payments?model=ppo&status=pending_verification');
        $ppoResponse->assertOk();
        $this->assertSame(2, $ppoResponse->json('meta.total'));

        // Filter by model=monthly
        $monthlyResponse = $this->actingAs($this->superadmin)->getJson('/api/v1/superadmin/finance/payments?model=monthly&status=pending_verification');
        $monthlyResponse->assertOk();
        $this->assertSame(1, $monthlyResponse->json('meta.total'));
    }

    public function test_cross_model_historical_debts_remain_intact_and_payable_after_billing_switch(): void
    {
        $now = CarbonImmutable::parse('2026-10-25 12:00:00');
        CarbonImmutable::setTestNow($now);

        // Restaurant A: Switched from PPO to Monthly
        // Has historical finalized PPO statement with outstanding balance
        $bizA = $this->createTestBusiness('Switched To Monthly');
        BusinessBillingContract::create([
            'business_id' => $bizA->id,
            'billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER,
            'effective_from' => $now->subMonths(3),
            'effective_until' => $now->subMonth(),
            'reason' => 'Historical PPO',
        ]);
        BusinessBillingContract::create([
            'business_id' => $bizA->id,
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'effective_from' => $now->subMonth(),
            'effective_until' => null,
            'reason' => 'Switched to Monthly',
        ]);

        $histPpoStmt = BusinessBillingStatement::create([
            'id' => 'aaaaaaaa-1111-1111-1111-111111111111',
            'business_id' => $bizA->id,
            'statement_number' => 'ST-HIST-001',
            'period_start' => $now->subMonths(2)->startOfMonth(),
            'period_end' => $now->subMonths(2)->endOfMonth(),
            'billable_orders' => 20,
            'included_order_count' => 20,
            'eligible_order_value_minor' => 2000000,
            'gross_fee_minor' => 100000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 100000,
            'settled_minor' => 0,
            'outstanding_minor' => 100000,
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'unpaid',
            'finalized_at' => $now->subMonths(2),
            'due_at' => $now->subMonths(2)->addDays(7),
            'currency' => 'PKR',
        ]);

        // Restaurant B: Switched from Monthly to PPO
        // Has historical finalized Monthly invoice with outstanding balance
        $bizB = $this->createTestBusiness('Switched To PPO');
        BusinessBillingContract::create([
            'business_id' => $bizB->id,
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'effective_from' => $now->subMonths(3),
            'effective_until' => $now->subMonth(),
            'reason' => 'Historical Monthly',
        ]);
        BusinessBillingContract::create([
            'business_id' => $bizB->id,
            'billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER,
            'effective_from' => $now->subMonth(),
            'effective_until' => null,
            'reason' => 'Switched to PPO',
        ]);

        $plan = Plan::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'Historical Plan',
            'slug' => 'hist-plan-'.uniqid(),
            'price_monthly' => 4000,
            'price_yearly' => 40000,
            'currency' => 'PKR',
            'max_staff_users' => 3,
            'features' => [],
            'is_active' => true,
        ]);
        $planVersion = SubscriptionPlanVersion::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'plan_id' => $plan->id,
            'version' => 1,
            'price_minor' => 400000,
            'currency' => 'PKR',
            'staff_limit' => 3,
            'features_snapshot' => [],
            'reason' => 'Historical plan version',
            'effective_from' => $now->subMonths(3),
        ]);
        $histSub = BusinessSubscription::create([
            'business_id' => $bizB->id,
            'plan_id' => $plan->id,
            'plan_version_id' => $planVersion->id,
            'status' => BusinessSubscription::STATUS_EXPIRED,
            'currency' => 'PKR',
            'current_guard' => null, // No longer current
            'current_period_start' => $now->subMonths(2)->startOfMonth(),
            'current_period_end' => $now->subMonths(2)->endOfMonth(),
        ]);

        $histSubInvoice = SubscriptionInvoice::create([
            'id' => 'bbbbbbbb-2222-2222-2222-222222222222',
            'business_id' => $bizB->id,
            'subscription_id' => $histSub->id,
            'plan_version_id' => $planVersion->id,
            'invoice_number' => 'INV-HIST-001',
            'period_start' => $now->subMonths(2)->startOfMonth(),
            'period_end' => $now->subMonths(2)->endOfMonth(),
            'amount_minor' => 400000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 400000,
            'settled_minor' => 0,
            'outstanding_minor' => 400000,
            'currency' => 'PKR',
            'invoice_status' => 'finalized',
            'collection_status' => 'unpaid',
            'issued_at' => $now->subMonths(2),
            'finalized_at' => $now->subMonths(2),
            'due_at' => $now->subMonths(2)->addDays(10),
            'plan_snapshot' => [],
            'receiving_accounts_snapshot' => [],
        ]);

        // 1. Verify Unified Finance Overview captures BOTH debts under Outstanding and Overdue
        $overview = $this->actingAs($this->superadmin)->getJson('/api/v1/superadmin/finance/overview?model=all')->json('data');
        // Outstanding includes 100,000 (PPO) + 400,000 (Monthly) = 500,000
        $this->assertSame(500000, $overview['outstanding']['minor']);
        $this->assertSame(100000, $overview['outstanding']['breakdown']['ppo_minor']);
        $this->assertSame(400000, $overview['outstanding']['breakdown']['monthly_minor']);

        // Overdue also captures both
        $this->assertSame(500000, $overview['overdue']['minor']);
        $this->assertSame(100000, $overview['overdue']['breakdown']['ppo_minor']);
        $this->assertSame(400000, $overview['overdue']['breakdown']['monthly_minor']);

        // 2. Verify historical PPO statement remains payable through commercial billing verification endpoint
        $ppoPay = CommercialPayment::create([
            'business_id' => $bizA->id,
            'amount_minor' => 100000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'status' => 'pending_verification',
            'submitted_at' => $now,
            'submitted_by_type' => 'business_user',
        ]);

        CommercialPaymentProof::create([
            'commercial_payment_id' => $ppoPay->id,
            'business_id' => $bizA->id,
            'storage_disk' => 'local',
            'file_path' => 'private/test/' . $ppoPay->id . '.pdf',
            'original_name' => 'receipt.pdf',
            'mime_type' => 'application/pdf',
            'file_size_bytes' => 1024,
            'sha256' => hash('sha256', $ppoPay->id),
            'uploaded_at' => $now,
            'uploaded_by_type' => 'business_user',
            'uploaded_by_id' => null,
        ]);

        $this->actingAs($this->superadmin)
            ->postJson("/api/v1/superadmin/commercial-billing/payments/{$ppoPay->id}/verify", [
                'allocations' => [
                    ['statement_id' => $histPpoStmt->id, 'amount_minor' => 100000],
                ],
            ])
            ->assertOk();

        $this->assertSame(0, $histPpoStmt->fresh()->outstanding_minor);
        $this->assertSame('paid', $histPpoStmt->fresh()->collection_status);

        // 3. Verify historical Monthly invoice remains payable through subscription billing verification endpoint
        $monthlyPay = SubscriptionPayment::create([
            'business_id' => $bizB->id,
            'amount_minor' => 400000,
            'currency' => 'PKR',
            'payment_method' => 'raast',
            'status' => 'pending_verification',
            'submitted_at' => $now,
            'submitted_by_type' => 'business_user',
        ]);

        SubscriptionPaymentProof::create([
            'subscription_payment_id' => $monthlyPay->id,
            'business_id' => $bizB->id,
            'storage_disk' => 'local',
            'file_path' => 'private/test/' . $monthlyPay->id . '.pdf',
            'original_name' => 'receipt.pdf',
            'mime_type' => 'application/pdf',
            'file_size_bytes' => 1024,
            'sha256' => hash('sha256', $monthlyPay->id),
            'uploaded_at' => $now,
            'uploaded_by_type' => 'business_user',
            'uploaded_by_id' => null,
        ]);

        $this->actingAs($this->superadmin)
            ->postJson("/api/v1/superadmin/subscription-billing/payments/{$monthlyPay->id}/verify", [
                'allocations' => [
                    ['invoice_id' => $histSubInvoice->id, 'amount_minor' => 400000],
                ],
            ])
            ->assertOk();

        $this->assertSame(0, $histSubInvoice->fresh()->outstanding_minor);
        $this->assertSame('paid', $histSubInvoice->fresh()->collection_status);

        CarbonImmutable::setTestNow(null);
    }

    public function test_superadmin_can_filter_overview_and_payments_by_currency_and_foreign_currencies_are_never_omitted(): void
    {
        $now = CarbonImmutable::parse('2026-10-18 10:00:00');
        CarbonImmutable::setTestNow($now);

        $bizUsd = $this->createTestBusiness('Global USD Diner');
        $plan = Plan::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'USD Plan',
            'slug' => 'usd-plan-'.uniqid(),
            'price_monthly' => 50,
            'price_yearly' => 500,
            'currency' => 'USD',
            'max_staff_users' => 5,
            'features' => [],
            'is_active' => true,
        ]);
        $planVersion = SubscriptionPlanVersion::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'plan_id' => $plan->id,
            'version' => 1,
            'price_minor' => 5000,
            'currency' => 'USD',
            'staff_limit' => 5,
            'features_snapshot' => [],
            'reason' => 'USD plan version',
            'effective_from' => $now->subMonths(2),
        ]);

        $sub = BusinessSubscription::create([
            'business_id' => $bizUsd->id,
            'plan_id' => $plan->id,
            'plan_version_id' => $planVersion->id,
            'status' => 'active',
            'currency' => 'USD',
            'current_guard' => 'current',
            'current_period_start' => $now->startOfMonth(),
            'current_period_end' => $now->endOfMonth(),
        ]);

        // 1. USD Billed invoice in period: $50.00 (5,000 minor)
        SubscriptionInvoice::create([
            'id' => 'cccccccc-1111-1111-1111-111111111111',
            'business_id' => $bizUsd->id,
            'subscription_id' => $sub->id,
            'plan_version_id' => $planVersion->id,
            'invoice_number' => 'INV-USD-BILLED',
            'period_start' => $now->startOfMonth(),
            'period_end' => $now->endOfMonth(),
            'amount_minor' => 5000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 5000,
            'settled_minor' => 2000,
            'outstanding_minor' => 3000,
            'currency' => 'USD',
            'invoice_status' => 'finalized',
            'collection_status' => 'partial',
            'issued_at' => $now->startOfMonth(),
            'finalized_at' => $now->startOfMonth(),
            'due_at' => $now->subDays(1), // Overdue!
            'plan_snapshot' => [],
            'receiving_accounts_snapshot' => [],
        ]);

        // 2. USD Collections: Verified $20.00 (2,000 minor) and Reversal of $5.00 (500 minor) in period -> Net $15.00 (1,500 minor)
        SubscriptionPayment::create([
            'id' => 'cccccccc-2222-2222-2222-222222222222',
            'business_id' => $bizUsd->id,
            'amount_minor' => 2000,
            'currency' => 'USD',
            'payment_method' => 'bank_transfer',
            'status' => 'verified',
            'submitted_at' => $now->subDays(2),
            'verified_at' => $now->subDays(2),
            'submitted_by_type' => 'business_user',
        ]);

        SubscriptionPayment::create([
            'id' => 'cccccccc-3333-3333-3333-333333333333',
            'business_id' => $bizUsd->id,
            'amount_minor' => 500,
            'currency' => 'USD',
            'payment_method' => 'bank_transfer',
            'status' => 'reversed',
            'submitted_at' => $now->subDays(2),
            'verified_at' => $now->subDays(2),
            'reversed_at' => $now->subDays(1),
            'submitted_by_type' => 'business_user',
        ]);

        // Query Overview default (PKR)
        $overviewDefault = $this->actingAs($this->superadmin)->getJson('/api/v1/superadmin/finance/overview?model=all')->json('data');

        // Top-level currency is PKR
        $this->assertSame('PKR', $overviewDefault['currency']);

        // Assert by_currency contains both PKR and USD with exact, uncombined numbers
        $this->assertArrayHasKey('PKR', $overviewDefault['by_currency']);
        $this->assertArrayHasKey('USD', $overviewDefault['by_currency']);

        $usdBundle = $overviewDefault['by_currency']['USD'];
        $this->assertSame(5000, $usdBundle['finalized_billed']['minor']);
        $this->assertSame('USD 50', $usdBundle['finalized_billed']['formatted']);
        $this->assertSame(1500, $usdBundle['verified_collected']['minor']);
        $this->assertSame('USD 15', $usdBundle['verified_collected']['formatted']);
        $this->assertSame(3000, $usdBundle['outstanding']['minor']);
        $this->assertSame('USD 30', $usdBundle['outstanding']['formatted']);
        $this->assertSame(3000, $usdBundle['overdue']['minor']);
        $this->assertSame('USD 30', $usdBundle['overdue']['formatted']);

        // Assert foreign currency non_pkr_receivables summary is complete: NEVER omits foreign collections or billed amounts
        $this->assertNotEmpty($overviewDefault['non_pkr_receivables']);
        $usdSummary = collect($overviewDefault['non_pkr_receivables'])->firstWhere('currency', 'USD');
        $this->assertNotNull($usdSummary);
        $this->assertSame(5000, $usdSummary['billed_minor']);
        $this->assertSame(1500, $usdSummary['collected_minor']);
        $this->assertSame(3000, $usdSummary['outstanding_minor']);
        $this->assertSame(3000, $usdSummary['overdue_minor']);

        // Query Overview with currency=USD
        $overviewUsd = $this->actingAs($this->superadmin)->getJson('/api/v1/superadmin/finance/overview?model=all&currency=USD')->json('data');
        $this->assertSame('USD', $overviewUsd['currency']);
        $this->assertSame(5000, $overviewUsd['finalized_billed']['minor']);
        $this->assertSame(1500, $overviewUsd['verified_collected']['minor']);
        $this->assertSame(3000, $overviewUsd['outstanding']['minor']);
        $this->assertSame(3000, $overviewUsd['overdue']['minor']);

        // Query Payments with currency=USD
        $paymentsUsd = $this->actingAs($this->superadmin)->getJson('/api/v1/superadmin/finance/payments?status=all&currency=USD')->json('data');
        $this->assertCount(2, $paymentsUsd);
        foreach ($paymentsUsd as $p) {
            $this->assertSame('USD', $p['currency']);
        }

        CarbonImmutable::setTestNow(null);
    }

    public function test_superadmin_finance_routes_enforce_authentication_and_superadmin_authorization(): void
    {
        // 1. Unauthenticated requests fail with 401
        $this->getJson('/api/v1/superadmin/finance/overview')->assertUnauthorized();
        $this->getJson('/api/v1/superadmin/finance/payments')->assertUnauthorized();

        // 2. Non-superadmin user fails with 403
        $regularUser = User::factory()->create([
            'is_superadmin' => false,
        ]);

        $this->actingAs($regularUser)->getJson('/api/v1/superadmin/finance/overview')->assertForbidden();
        $this->actingAs($regularUser)->getJson('/api/v1/superadmin/finance/payments')->assertForbidden();

        // 3. Superadmin succeeds with 200
        $this->actingAs($this->superadmin)->getJson('/api/v1/superadmin/finance/overview')->assertOk();
        $this->actingAs($this->superadmin)->getJson('/api/v1/superadmin/finance/payments')->assertOk();
    }

    public function test_unified_payments_pagination_is_strictly_deterministic_across_identical_timestamps(): void
    {
        $identicalTime = CarbonImmutable::parse('2026-10-20 14:00:00');
        $biz = $this->createTestBusiness('Pagination Test Cafe');

        // Create 4 payments with identical submitted_at
        $p1 = CommercialPayment::create([
            'business_id' => $biz->id,
            'amount_minor' => 1000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'status' => 'pending_verification',
            'submitted_at' => $identicalTime,
            'submitted_by_type' => 'business_user',
        ]);
        $p2 = SubscriptionPayment::create([
            'business_id' => $biz->id,
            'amount_minor' => 2000,
            'currency' => 'PKR',
            'payment_method' => 'raast',
            'status' => 'pending_verification',
            'submitted_at' => $identicalTime,
            'submitted_by_type' => 'business_user',
        ]);
        $p3 = CommercialPayment::create([
            'business_id' => $biz->id,
            'amount_minor' => 3000,
            'currency' => 'PKR',
            'payment_method' => 'easypaisa',
            'status' => 'pending_verification',
            'submitted_at' => $identicalTime,
            'submitted_by_type' => 'business_user',
        ]);
        $p4 = SubscriptionPayment::create([
            'business_id' => $biz->id,
            'amount_minor' => 4000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'status' => 'pending_verification',
            'submitted_at' => $identicalTime,
            'submitted_by_type' => 'business_user',
        ]);

        // Page 1 (per_page = 2)
        $resPage1 = $this->actingAs($this->superadmin)->getJson('/api/v1/superadmin/finance/payments?model=all&status=pending_verification&per_page=2&page=1');
        $resPage1->assertOk();
        $itemsPage1 = $resPage1->json('data');
        $this->assertCount(2, $itemsPage1);

        // Page 2 (per_page = 2)
        $resPage2 = $this->actingAs($this->superadmin)->getJson('/api/v1/superadmin/finance/payments?model=all&status=pending_verification&per_page=2&page=2');
        $resPage2->assertOk();
        $itemsPage2 = $resPage2->json('data');
        $this->assertCount(2, $itemsPage2);

        $idsPage1 = collect($itemsPage1)->pluck('id')->all();
        $idsPage2 = collect($itemsPage2)->pluck('id')->all();

        // Ensure zero overlap between page 1 and page 2 (strictly deterministic offset)
        $this->assertEmpty(array_intersect($idsPage1, $idsPage2));
        $allIds = array_merge($idsPage1, $idsPage2);
        $this->assertCount(4, array_unique($allIds));
    }

    public function test_unified_payments_queue_never_exposes_proof_storage_paths_or_tokens(): void
    {
        $biz = $this->createTestBusiness('Security Test Cafe');
        $payment = SubscriptionPayment::create([
            'business_id' => $biz->id,
            'amount_minor' => 50000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'status' => 'pending_verification',
            'submitted_at' => now(),
            'submitted_by_type' => 'business_user',
        ]);

        SubscriptionPaymentProof::create([
            'subscription_payment_id' => $payment->id,
            'business_id' => $biz->id,
            'storage_disk' => 'private_s3_bucket',
            'file_path' => 'super_secret_dir/receipt_123.jpg',
            'original_name' => 'receipt.jpg',
            'mime_type' => 'image/jpeg',
            'file_size_bytes' => 2048,
            'sha256' => 'secret_sha256_hash_value_here',
            'uploaded_at' => now(),
            'uploaded_by_type' => 'business_user',
            'uploaded_by_id' => null,
        ]);

        $res = $this->actingAs($this->superadmin)->getJson('/api/v1/superadmin/finance/payments?model=all&status=pending_verification');
        $res->assertOk();

        $item = collect($res->json('data'))->firstWhere('id', $payment->id);
        $this->assertNotNull($item);
        $this->assertTrue($item['has_proof']);

        // Assert sensitive storage keys are never exposed in queue projection
        $this->assertArrayNotHasKey('storage_disk', $item);
        $this->assertArrayNotHasKey('file_path', $item);
        $this->assertArrayNotHasKey('sha256', $item);
        $this->assertArrayNotHasKey('disk', $item);

        // Assert serialized response string contains no private internal path or token
        $jsonString = $res->getContent();
        $this->assertStringNotContainsString('super_secret_dir', $jsonString);
        $this->assertStringNotContainsString('private_s3_bucket', $jsonString);
    }

    public function test_unified_overview_supports_business_filtering(): void
    {
        $now = CarbonImmutable::parse('2026-10-15 12:00:00');
        CarbonImmutable::setTestNow($now);

        $biz1 = $this->createTestBusiness('Business One');
        $biz2 = $this->createTestBusiness('Business Two');

        BusinessBillingStatement::create([
            'id' => 'dddddddd-1111-1111-1111-111111111111',
            'business_id' => $biz1->id,
            'statement_number' => 'ST-BIZ1',
            'period_start' => $now->startOfMonth(),
            'period_end' => $now->endOfMonth(),
            'billable_orders' => 1,
            'included_order_count' => 1,
            'eligible_order_value_minor' => 100000,
            'gross_fee_minor' => 10000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 10000,
            'settled_minor' => 0,
            'outstanding_minor' => 10000,
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'unpaid',
            'finalized_at' => $now->subDays(1),
            'currency' => 'PKR',
        ]);

        BusinessBillingStatement::create([
            'id' => 'dddddddd-2222-2222-2222-222222222222',
            'business_id' => $biz2->id,
            'statement_number' => 'ST-BIZ2',
            'period_start' => $now->startOfMonth(),
            'period_end' => $now->endOfMonth(),
            'billable_orders' => 2,
            'included_order_count' => 2,
            'eligible_order_value_minor' => 200000,
            'gross_fee_minor' => 20000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 20000,
            'settled_minor' => 0,
            'outstanding_minor' => 20000,
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'unpaid',
            'finalized_at' => $now->subDays(1),
            'currency' => 'PKR',
        ]);

        // Filter overview specifically by Business 1
        $resBiz1 = $this->actingAs($this->superadmin)->getJson("/api/v1/superadmin/finance/overview?business_id={$biz1->id}");
        $resBiz1->assertOk();
        $this->assertSame(10000, $resBiz1->json('data.finalized_billed.minor'));

        // Filter overview specifically by Business 2
        $resBiz2 = $this->actingAs($this->superadmin)->getJson("/api/v1/superadmin/finance/overview?business_id={$biz2->id}");
        $resBiz2->assertOk();
        $this->assertSame(20000, $resBiz2->json('data.finalized_billed.minor'));

        CarbonImmutable::setTestNow(null);
    }

    public function test_unified_finance_api_validates_input_and_handles_invalid_filters_safely(): void
    {
        // 1. Invalid date ordering: period_end before period_start -> 422
        $this->actingAs($this->superadmin)
            ->getJson('/api/v1/superadmin/finance/overview?period_start=2026-10-20&period_end=2026-10-10')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        // 2. Invalid model -> 422
        $this->actingAs($this->superadmin)
            ->getJson('/api/v1/superadmin/finance/overview?model=crypto_token')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        // 3. Invalid business_id (non-UUID) -> 422
        $this->actingAs($this->superadmin)
            ->getJson('/api/v1/superadmin/finance/overview?business_id=invalid-not-uuid')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        // 4. Invalid payments status -> 422
        $this->actingAs($this->superadmin)
            ->getJson('/api/v1/superadmin/finance/payments?status=fabricated_status')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    }

    public function test_unified_payments_pagination_with_colliding_ids_and_timestamps_across_page_boundary(): void
    {
        $collisionTime = CarbonImmutable::parse('2026-10-22 15:30:00');
        $biz = $this->createTestBusiness('Collision Cafe');

        $sharedId = '11111111-2222-3333-4444-555555555555';

        // 1. PPO payment with shared ID and identical submitted_at
        $p1 = new CommercialPayment([
            'business_id' => $biz->id,
            'amount_minor' => 10000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'status' => 'pending_verification',
            'submitted_at' => $collisionTime,
            'submitted_by_type' => 'business_user',
        ]);
        $p1->id = $sharedId;
        $p1->save();

        // 2. Monthly payment with the EXACT SAME ID and EXACT SAME submitted_at
        $p2 = new SubscriptionPayment([
            'business_id' => $biz->id,
            'amount_minor' => 20000,
            'currency' => 'PKR',
            'payment_method' => 'raast',
            'status' => 'pending_verification',
            'submitted_at' => $collisionTime,
            'submitted_by_type' => 'business_user',
        ]);
        $p2->id = $sharedId;
        $p2->save();

        // Query with page boundary: per_page=1, page=1
        $resPage1 = $this->actingAs($this->superadmin)
            ->getJson('/api/v1/superadmin/finance/payments?model=all&status=pending_verification&per_page=1&page=1');
        $resPage1->assertOk();
        $this->assertSame(2, $resPage1->json('meta.total'));
        $dataPage1 = $resPage1->json('data');
        $this->assertCount(1, $dataPage1);

        // Query with page boundary: per_page=1, page=2
        $resPage2 = $this->actingAs($this->superadmin)
            ->getJson('/api/v1/superadmin/finance/payments?model=all&status=pending_verification&per_page=1&page=2');
        $resPage2->assertOk();
        $this->assertSame(2, $resPage2->json('meta.total'));
        $dataPage2 = $resPage2->json('data');
        $this->assertCount(1, $dataPage2);

        // Verify stable, deterministic order discriminated by billing_model:
        // 'pay_per_order' > 'monthly_subscription'
        $this->assertSame('pay_per_order', $dataPage1[0]['billing_model']);
        $this->assertSame($sharedId, $dataPage1[0]['id']);
        $this->assertSame(10000, $dataPage1[0]['amount_minor']);

        $this->assertSame('monthly_subscription', $dataPage2[0]['billing_model']);
        $this->assertSame($sharedId, $dataPage2[0]['id']);
        $this->assertSame(20000, $dataPage2[0]['amount_minor']);

        // Assert no records are duplicated or omitted across the boundary
        $this->assertNotSame($dataPage1[0]['billing_model'], $dataPage2[0]['billing_model']);
    }
}
