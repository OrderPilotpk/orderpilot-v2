<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessBillingStatement;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommercialAdminReceivablesAndOverviewTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_overview_receivables_and_accrued_fee_semantics(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC'));

        // 1. Business A: Has charged entry in October, and finalized overdue statement from August
        $bizA = $this->createBusiness('alpha');
        $this->createPricing($bizA);

        // August statement: finalized, outstanding 5000, due in August (overdue)
        $augustStart = Carbon::parse('2026-08-01 00:00:00', 'UTC');
        $augustEnd = Carbon::parse('2026-08-08 00:00:00', 'UTC');
        $augustDue = Carbon::parse('2026-08-15 00:00:00', 'UTC');

        BusinessBillingStatement::create([
            'business_id' => $bizA->id,
            'statement_number' => 'ST-AUG-001',
            'period_start' => $augustStart,
            'period_end' => $augustEnd,
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'unpaid',
            'billable_orders' => 5,
            'gross_fee_minor' => 5000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 5000,
            'settled_minor' => 0,
            'outstanding_minor' => 5000,
            'currency' => 'PKR',
            'finalized_at' => $augustEnd,
            'due_at' => $augustDue, // in the past -> overdue!
        ]);

        // September statement: open statement, outstanding 3000 (MUST NOT contribute to receivables)
        BusinessBillingStatement::create([
            'business_id' => $bizA->id,
            'statement_number' => 'ST-SEP-OPEN',
            'period_start' => Carbon::parse('2026-09-01 00:00:00', 'UTC'),
            'period_end' => Carbon::parse('2026-09-08 00:00:00', 'UTC'),
            'statement_status' => BusinessBillingStatement::STATUS_OPEN,
            'collection_status' => 'unpaid',
            'billable_orders' => 3,
            'gross_fee_minor' => 3000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 3000,
            'settled_minor' => 0,
            'outstanding_minor' => 3000,
            'currency' => 'PKR',
            'due_at' => null,
        ]);

        // September statement: finalized, but FULLY PAID (outstanding 0) -> MUST NOT contribute
        BusinessBillingStatement::create([
            'business_id' => $bizA->id,
            'statement_number' => 'ST-SEP-PAID',
            'period_start' => Carbon::parse('2026-09-08 00:00:00', 'UTC'),
            'period_end' => Carbon::parse('2026-09-15 00:00:00', 'UTC'),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'paid',
            'billable_orders' => 2,
            'gross_fee_minor' => 2000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 2000,
            'settled_minor' => 2000,
            'outstanding_minor' => 0,
            'currency' => 'PKR',
            'finalized_at' => Carbon::parse('2026-09-15 00:00:00', 'UTC'),
            'due_at' => Carbon::parse('2026-09-22 00:00:00', 'UTC'),
        ]);

        // Business B: Finalized statement with future due date (due in November 2026) -> contributes to amount_due, but NOT overdue
        $bizB = $this->createBusiness('beta');
        $this->createPricing($bizB);

        BusinessBillingStatement::create([
            'business_id' => $bizB->id,
            'statement_number' => 'ST-OCT-FUTURE',
            'period_start' => Carbon::parse('2026-10-01 00:00:00', 'UTC'),
            'period_end' => Carbon::parse('2026-10-08 00:00:00', 'UTC'),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'unpaid',
            'billable_orders' => 4,
            'gross_fee_minor' => 4000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 4000,
            'settled_minor' => 0,
            'outstanding_minor' => 4000,
            'currency' => 'PKR',
            'finalized_at' => Carbon::parse('2026-10-08 00:00:00', 'UTC'),
            'due_at' => now()->addYear(), // future due date, always ahead of today
        ]);

        // Create October entries for Business A:
        // One charged entry (fee 1500), one excluded entry (fee 800)
        $octCustomer = Customer::create(['business_id' => $bizA->id, 'name' => 'Oct Customer', 'phone' => '+923001111111']);
        $octOrder1 = RestaurantOrder::create([
            'business_id' => $bizA->id,
            'customer_id' => $octCustomer->id,
            'order_number' => 'ORD-OCT-1',
            'status' => 'completed',
            'subtotal' => '150.00',
            'delivery_fee' => '0.00',
            'discount' => '0.00',
            'total' => '150.00',
            'source' => 'web',
            'payment_method' => 'cash',
            'payment_status' => 'completed',
            'placed_at' => Carbon::parse('2026-10-05 11:30:00', 'UTC'),
            'completed_at' => Carbon::parse('2026-10-05 12:00:00', 'UTC'),
        ]);

        OrderBillingEntry::create([
            'business_id' => $bizA->id,
            'restaurant_order_id' => $octOrder1->id,
            'order_number_snapshot' => $octOrder1->order_number,
            'source_snapshot' => 'web',
            'pricing_version_id' => $bizA->commercialPricingVersions()->first()->id,
            'billing_status' => OrderBillingEntry::STATUS_CHARGED,
            'order_value_minor' => 15000,
            'eligible_value_minor' => 15000,
            'fee_amount_minor' => 1500,
            'currency' => 'PKR',
        ]);

        $octOrder2 = RestaurantOrder::create([
            'business_id' => $bizA->id,
            'customer_id' => $octCustomer->id,
            'order_number' => 'ORD-OCT-2',
            'status' => 'completed',
            'subtotal' => '80.00',
            'delivery_fee' => '0.00',
            'discount' => '0.00',
            'total' => '80.00',
            'source' => 'web',
            'payment_method' => 'cash',
            'payment_status' => 'completed',
            'placed_at' => Carbon::parse('2026-10-06 11:30:00', 'UTC'),
            'completed_at' => Carbon::parse('2026-10-06 12:00:00', 'UTC'),
        ]);

        OrderBillingEntry::create([
            'business_id' => $bizA->id,
            'restaurant_order_id' => $octOrder2->id,
            'order_number_snapshot' => $octOrder2->order_number,
            'source_snapshot' => 'web',
            'pricing_version_id' => $bizA->commercialPricingVersions()->first()->id,
            'billing_status' => OrderBillingEntry::STATUS_EXCLUDED,
            'order_value_minor' => 8000,
            'eligible_value_minor' => 0,
            'fee_amount_minor' => 0,
            'currency' => 'PKR',
            'exclusion_reason' => 'test_order',
        ]);

        // Filter overview by October 2026 activity period
        $octStart = urlencode('2026-10-01T00:00:00Z');
        $octEnd = urlencode('2026-11-01T00:00:00Z');

        $response = $this->actingAs($this->admin)
            ->getJson("/api/v1/superadmin/commercial-billing/overview?period_start={$octStart}&period_end={$octEnd}")
            ->assertOk();

        // 1. Selected-period accrued fee includes charged entries only (1500 minor, not 1500 + excluded)
        $response->assertJsonPath('data.accrued_gross_fee.minor', 1500);
        $response->assertJsonPath('data.billable_orders', 1);
        $response->assertJsonPath('data.eligible_order_value.minor', 15000);

        // 2. Receivables amount_due includes finalized statements across ALL periods:
        // August BizA (5000) + October BizB (4000) = 9000 minor
        // Open statement (3000) and Paid statement (0) MUST NOT contribute
        $response->assertJsonPath('data.receivables.amount_due.minor', 9000);
        $response->assertJsonPath('data.receivables.outstanding_statement_count', 2);

        // 3. Overdue requires finalized, outstanding > 0, due_at < now:
        // Only August BizA (due 2026-08-15) is overdue (5000 minor). BizB (due a year from now) is future due.
        $response->assertJsonPath('data.receivables.overdue.minor', 5000);
        $response->assertJsonPath('data.receivables.overdue_statement_count', 1);

        // 4. Backward compatibility: existing fields exist
        $response->assertJsonStructure([
            'data' => [
                'period',
                'active_billed_businesses',
                'billable_orders',
                'eligible_order_value',
                'accrued_gross_fee',
                'statemented_payable',
                'finalized_payable',
                'adjustments',
                'gross_revenue',
                'net_revenue',
                'collected',
                'outstanding',
                'receivables' => [
                    'amount_due',
                    'overdue',
                    'outstanding_statement_count',
                    'overdue_statement_count',
                ],
                'currency',
            ],
        ]);
    }

    public function test_businesses_receivables_and_filtering_and_sorting(): void
    {
        $bizA = $this->createBusiness('alpha');
        $this->createPricing($bizA);

        $bizB = $this->createBusiness('beta');
        $this->createPricing($bizB);

        // BizA: Overdue statement (5000 minor)
        BusinessBillingStatement::create([
            'business_id' => $bizA->id,
            'statement_number' => 'ST-A-OVERDUE',
            'period_start' => Carbon::parse('2026-08-01 00:00:00', 'UTC'),
            'period_end' => Carbon::parse('2026-08-08 00:00:00', 'UTC'),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'unpaid',
            'billable_orders' => 1,
            'gross_fee_minor' => 5000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 5000,
            'settled_minor' => 0,
            'outstanding_minor' => 5000,
            'currency' => 'PKR',
            'finalized_at' => Carbon::parse('2026-08-08 00:00:00', 'UTC'),
            'due_at' => Carbon::parse('2026-08-15 00:00:00', 'UTC'), // overdue
        ]);

        // BizB: Future due statement (2000 minor)
        BusinessBillingStatement::create([
            'business_id' => $bizB->id,
            'statement_number' => 'ST-B-FUTURE',
            'period_start' => Carbon::parse('2026-10-01 00:00:00', 'UTC'),
            'period_end' => Carbon::parse('2026-10-08 00:00:00', 'UTC'),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'unpaid',
            'billable_orders' => 1,
            'gross_fee_minor' => 2000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 2000,
            'settled_minor' => 0,
            'outstanding_minor' => 2000,
            'currency' => 'PKR',
            'finalized_at' => Carbon::parse('2026-10-08 00:00:00', 'UTC'),
            'due_at' => Carbon::parse('2026-11-15 00:00:00', 'UTC'), // NOT overdue
        ]);

        // Test overdue_only filter: should only return BizA
        $resOverdue = $this->actingAs($this->admin)
            ->getJson('/api/v1/superadmin/commercial-billing/businesses?overdue_only=1')
            ->assertOk();

        $ids = collect($resOverdue->json('data'))->pluck('id')->all();
        $this->assertContains($bizA->id, $ids);
        $this->assertNotContains($bizB->id, $ids);

        // Check BizA summary receivables fields
        $bizARecord = collect($resOverdue->json('data'))->firstWhere('id', $bizA->id);
        $this->assertEquals(5000, $bizARecord['receivables']['amount_due']['minor']);
        $this->assertEquals(5000, $bizARecord['receivables']['overdue']['minor']);
        $this->assertEquals(1, $bizARecord['receivables']['outstanding_statement_count']);
        $this->assertEquals(1, $bizARecord['receivables']['overdue_statement_count']);

        // Check BizB without overdue_only filter
        $resAll = $this->actingAs($this->admin)
            ->getJson('/api/v1/superadmin/commercial-billing/businesses')
            ->assertOk();

        $bizBRecord = collect($resAll->json('data'))->firstWhere('id', $bizB->id);
        $this->assertEquals(2000, $bizBRecord['receivables']['amount_due']['minor']);
        $this->assertEquals(0, $bizBRecord['receivables']['overdue']['minor']); // 0 overdue because due in future
        $this->assertEquals(1, $bizBRecord['receivables']['outstanding_statement_count']);
        $this->assertEquals(0, $bizBRecord['receivables']['overdue_statement_count']);

        // Test sorting by overdue desc: BizA (5000) should appear before BizB (0)
        $resSortOverdue = $this->actingAs($this->admin)
            ->getJson('/api/v1/superadmin/commercial-billing/businesses?sort=overdue&direction=desc')
            ->assertOk();

        $sortedIds = collect($resSortOverdue->json('data'))->pluck('id')->all();
        $posA = array_search($bizA->id, $sortedIds);
        $posB = array_search($bizB->id, $sortedIds);
        $this->assertTrue($posA !== false && $posB !== false && $posA < $posB);

        // Test per-business accrued_gross_fee respects selected period
        $octCustomer = Customer::create(['business_id' => $bizA->id, 'name' => 'Sort Customer', 'phone' => '+923002222222']);
        $octOrder = RestaurantOrder::create([
            'business_id' => $bizA->id,
            'customer_id' => $octCustomer->id,
            'order_number' => 'ORD-SORT-OCT',
            'status' => 'completed',
            'subtotal' => '200.00',
            'delivery_fee' => '0.00',
            'discount' => '0.00',
            'total' => '200.00',
            'source' => 'web',
            'payment_method' => 'cash',
            'payment_status' => 'completed',
            'placed_at' => Carbon::parse('2026-10-10 11:30:00', 'UTC'),
            'completed_at' => Carbon::parse('2026-10-10 12:00:00', 'UTC'),
        ]);
        OrderBillingEntry::create([
            'business_id' => $bizA->id,
            'restaurant_order_id' => $octOrder->id,
            'order_number_snapshot' => $octOrder->order_number,
            'source_snapshot' => 'web',
            'pricing_version_id' => $bizA->commercialPricingVersions()->first()->id,
            'billing_status' => OrderBillingEntry::STATUS_CHARGED,
            'order_value_minor' => 20000,
            'eligible_value_minor' => 20000,
            'fee_amount_minor' => 2000,
            'currency' => 'PKR',
        ]);

        $octStart = urlencode('2026-10-01T00:00:00Z');
        $octEnd = urlencode('2026-11-01T00:00:00Z');

        $resPeriod = $this->actingAs($this->admin)
            ->getJson("/api/v1/superadmin/commercial-billing/businesses?period_start={$octStart}&period_end={$octEnd}&sort=accrued_fee&direction=desc")
            ->assertOk();

        $bizAPeriod = collect($resPeriod->json('data'))->firstWhere('id', $bizA->id);
        $this->assertEquals(2000, $bizAPeriod['accrued_gross_fee']['minor']);
        $this->assertEquals(1, $bizAPeriod['billable_orders']);
        // Receivables remain all-time (5000) despite October filter
        $this->assertEquals(5000, $bizAPeriod['receivables']['amount_due']['minor']);
        $this->assertEquals(5000, $bizAPeriod['receivables']['overdue']['minor']);

        // Check November period has 0 accrued fee for BizA
        $novStart = urlencode('2026-11-01T00:00:00Z');
        $novEnd = urlencode('2026-12-01T00:00:00Z');
        $resNov = $this->actingAs($this->admin)
            ->getJson("/api/v1/superadmin/commercial-billing/businesses?period_start={$novStart}&period_end={$novEnd}")
            ->assertOk();
        $bizANov = collect($resNov->json('data'))->firstWhere('id', $bizA->id);
        $this->assertEquals(0, $bizANov['accrued_gross_fee']['minor']);
        // All-time receivables still present (5000)!
        $this->assertEquals(5000, $bizANov['receivables']['amount_due']['minor']);
        $this->assertEquals(5000, $bizANov['receivables']['overdue']['minor']);
    }

    public function test_period_receivable_decoupling_and_amount_due_filter_and_sort(): void
    {
        $bizA = $this->createBusiness('alpha');
        $this->createPricing($bizA);

        $bizB = $this->createBusiness('beta');
        $this->createPricing($bizB);

        // BizA: Unpaid finalized August bill (5000 minor, overdue)
        BusinessBillingStatement::create([
            'business_id' => $bizA->id,
            'statement_number' => 'ST-A-AUG',
            'period_start' => Carbon::parse('2026-08-01 00:00:00', 'UTC'),
            'period_end' => Carbon::parse('2026-08-08 00:00:00', 'UTC'),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'unpaid',
            'billable_orders' => 2,
            'gross_fee_minor' => 5000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 5000,
            'settled_minor' => 0,
            'outstanding_minor' => 5000,
            'currency' => 'PKR',
            'finalized_at' => Carbon::parse('2026-08-08 00:00:00', 'UTC'),
            'due_at' => Carbon::parse('2026-08-15 00:00:00', 'UTC'),
        ]);

        // BizB: Unpaid finalized October bill (10000 minor, future due date)
        BusinessBillingStatement::create([
            'business_id' => $bizB->id,
            'statement_number' => 'ST-B-OCT',
            'period_start' => Carbon::parse('2026-10-01 00:00:00', 'UTC'),
            'period_end' => Carbon::parse('2026-10-08 00:00:00', 'UTC'),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'unpaid',
            'billable_orders' => 4,
            'gross_fee_minor' => 10000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 10000,
            'settled_minor' => 0,
            'outstanding_minor' => 10000,
            'currency' => 'PKR',
            'finalized_at' => Carbon::parse('2026-10-08 00:00:00', 'UTC'),
            'due_at' => Carbon::parse('2026-11-20 00:00:00', 'UTC'),
        ]);

        $octStart = urlencode('2026-10-01T00:00:00Z');
        $octEnd = urlencode('2026-11-01T00:00:00Z');

        // A. ?period_start=October&period_end=November&amount_due_only=1 still returns Business A
        $resAmountDue = $this->actingAs($this->admin)
            ->getJson("/api/v1/superadmin/commercial-billing/businesses?period_start={$octStart}&period_end={$octEnd}&amount_due_only=1")
            ->assertOk();

        $returnedIds = collect($resAmountDue->json('data'))->pluck('id')->all();
        $this->assertContains($bizA->id, $returnedIds, 'amount_due_only must return BizA even with October activity period filter');
        $this->assertContains($bizB->id, $returnedIds);

        // B. Period activity fields for BizA are zero while receivables.amount_due remains positive
        $bizARecord = collect($resAmountDue->json('data'))->firstWhere('id', $bizA->id);
        $this->assertEquals(0, $bizARecord['accrued_gross_fee']['minor']);
        $this->assertEquals(0, $bizARecord['outstanding']['minor']);
        $this->assertEquals(5000, $bizARecord['receivables']['amount_due']['minor']);
        $this->assertEquals(5000, $bizARecord['receivables']['overdue']['minor']);

        // C. sort=amount_due orders by the ALL-TIME amount_due field (BizB: 10000 > BizA: 5000)
        $resSortAmountDue = $this->actingAs($this->admin)
            ->getJson("/api/v1/superadmin/commercial-billing/businesses?period_start={$octStart}&period_end={$octEnd}&sort=amount_due&direction=desc")
            ->assertOk();

        $sortAmountDueIds = collect($resSortAmountDue->json('data'))->pluck('id')->all();
        $posA = array_search($bizA->id, $sortAmountDueIds);
        $posB = array_search($bizB->id, $sortAmountDueIds);
        $this->assertTrue($posB < $posA, 'sort=amount_due must order BizB (10000) before BizA (5000)');

        // D. Legacy sort=outstanding remains available and orders by period-scoped outstanding
        $resSortLegacy = $this->actingAs($this->admin)
            ->getJson("/api/v1/superadmin/commercial-billing/businesses?period_start={$octStart}&period_end={$octEnd}&sort=outstanding&direction=desc")
            ->assertOk();

        $sortLegacyIds = collect($resSortLegacy->json('data'))->pluck('id')->all();
        $this->assertTrue(array_search($bizB->id, $sortLegacyIds) < array_search($bizA->id, $sortLegacyIds));

        // E. Legacy outstanding_only remains backward compatible (filters by period-scoped statements)
        $resLegacyFilter = $this->actingAs($this->admin)
            ->getJson("/api/v1/superadmin/commercial-billing/businesses?period_start={$octStart}&period_end={$octEnd}&outstanding_only=1")
            ->assertOk();

        $legacyFilteredIds = collect($resLegacyFilter->json('data'))->pluck('id')->all();
        $this->assertContains($bizB->id, $legacyFilteredIds);
        $this->assertNotContains($bizA->id, $legacyFilteredIds, 'Legacy outstanding_only scoped to October must exclude BizA with August statement');

        // F. overdue_only remains all-time and correct
        $resOverdue = $this->actingAs($this->admin)
            ->getJson("/api/v1/superadmin/commercial-billing/businesses?period_start={$octStart}&period_end={$octEnd}&overdue_only=1")
            ->assertOk();

        $overdueIds = collect($resOverdue->json('data'))->pluck('id')->all();
        $this->assertContains($bizA->id, $overdueIds);
        $this->assertNotContains($bizB->id, $overdueIds);
    }

    public function test_current_pricing_version_resolution_authoritative_server_side(): void
    {
        $biz = $this->createBusiness('pricing-test');
        // v1 active (from 2 months ago until next month)
        $v1 = app(CommercialPricingVersionService::class)->create($biz->id, [
            'rate_basis_points' => 800,
            'billable_sources' => ['web'],
            'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount',
            'currency' => 'PKR',
            'effective_from' => now()->subMonths(2),
            'effective_until' => now()->addMonth(),
        ]);

        // v2 future scheduled (from next month onwards)
        $v2 = app(CommercialPricingVersionService::class)->create($biz->id, [
            'rate_basis_points' => 1200,
            'billable_sources' => ['web', 'table_qr'],
            'eligible_value_components' => ['items', 'delivery'],
            'discount_treatment' => 'after_discount',
            'currency' => 'PKR',
            'effective_from' => now()->addMonth(),
        ]);

        $res = $this->actingAs($this->admin)
            ->getJson("/api/v1/superadmin/commercial-billing/businesses/{$biz->id}")
            ->assertOk();

        // Must resolve current_pricing_version to v1, NOT v2
        $res->assertJsonPath('data.current_pricing_version.id', $v1->id);
        $res->assertJsonPath('data.current_pricing_version.version', 1);
        $res->assertJsonPath('data.current_pricing_version.rate_basis_points', 800);
        $res->assertJsonPath('data.current_pricing_version.percent', '8.00%');

        // Complete history still contains both versions
        $versions = $res->json('data.pricing_versions');
        $this->assertCount(2, $versions);
        $this->assertEquals(2, $versions[0]['version']);
        $this->assertEquals(1, $versions[1]['version']);
    }

    private function createBusiness(string $slug): Business
    {
        $business = Business::create([
            'name' => 'Business '.ucfirst($slug).' '.uniqid(),
            'slug' => $slug.'-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+92300'.rand(1000000, 9999999),
            'currency' => 'PKR',
            'is_active' => true,
            'approval_status' => 'approved',
            'commercial_billing_status' => 'active',
        ]);
        $this->provisionPayPerOrderContract($business, now()->subYears(2));

        return $business;
    }

    private function createPricing(Business $business): BusinessBillingPricingVersion
    {
        return app(CommercialPricingVersionService::class)->create($business->id, [
            'rate_basis_points' => 1000,
            'billable_sources' => ['web'],
            'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount',
            'currency' => 'PKR',
            'effective_from' => now()->subMonths(3),
        ]);
    }
}
