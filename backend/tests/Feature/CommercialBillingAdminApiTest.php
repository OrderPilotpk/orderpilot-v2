<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialOrderIntakeGuard;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Models\BillingAdjustment;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\CommercialAuditRecord;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommercialBillingAdminApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_reads_real_global_and_business_commercial_data(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('admin');
        $this->pricing($business);

        $this->actingAs($admin)->getJson('/api/v1/superadmin/commercial-billing/overview')->assertOk()->assertJsonStructure(['data' => ['active_billed_businesses', 'billable_orders', 'gross_revenue', 'outstanding']]);
        $this->actingAs($admin)->getJson('/api/v1/superadmin/commercial-billing/businesses')->assertOk()->assertJsonPath('data.0.id', $business->id);
        $pricingResponse = $this->actingAs($admin)->getJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/pricing-versions')->assertOk()->assertJsonPath('data.0.percent', '10.00%');
        $this->assertIsString($pricingResponse->json('data.0.created_at'));
    }

    public function test_superadmin_order_detail_returns_business_scoped_historical_snapshots(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('detail');
        $otherBusiness = $this->business('other');
        $this->pricing($business);
        $this->pricing($otherBusiness);

        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Snapshot Customer', 'phone' => '+923001234567', 'email' => 'snapshot@example.com']);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'DETAIL-'.uniqid(),
            'status' => 'completed', 'fulfillment_type' => 'delivery', 'delivery_address' => 'Unit 7', 'area' => 'Lahore',
            // The line snapshot includes variant/add-on/deal effects, so subtotal must reconcile to it.
            'subtotal' => '120.00', 'delivery_fee' => '20.00', 'discount' => '0.00', 'total' => '140.00',
            'payment_method' => 'cod', 'payment_status' => 'pending', 'table_number' => 'T-4', 'source' => 'web',
            'is_test' => false, 'placed_at' => now()->subHour(), 'completed_at' => now(),
        ]);
        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Pizza', 'unit_price' => '100.00', 'quantity' => 1,
            'variant_name_snapshot' => 'Large', 'variant_price_adjustment' => '20.00',
            'add_ons_snapshot' => [['name' => 'Extra cheese', 'price' => '10.00']],
            'deal_snapshot' => ['name' => 'Lunch deal'], 'line_total' => '120.00',
        ]);
        $entry = app(CommercialOrderBillingService::class)->process($order->id);

        $response = $this->actingAs($admin)->getJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/orders/'.$entry->id)->assertOk();
        $response->assertJsonPath('data.order.customer.name', 'Snapshot Customer')
            ->assertJsonPath('data.order.total.minor', 14000)
            ->assertJsonPath('data.order.items.0.name', 'Pizza')
            ->assertJsonPath('data.order.items.0.variant', 'Large')
            ->assertJsonPath('data.order.items.0.add_ons.0.name', 'Extra cheese')
            ->assertJsonPath('data.order.items.0.deal.name', 'Lunch deal')
            ->assertJsonPath('data.order.area', 'Lahore')
            ->assertJsonPath('data.commercial.pricing_version', 1)
            ->assertJsonPath('data.commercial.order_value.minor', 14000)
            ->assertJsonPath('data.commercial.eligible_value.minor', 14000)
            ->assertJsonPath('data.commercial.fee.minor', 1400);
        $this->assertStringNotContainsString('password', strtolower($response->getContent()));
        $this->actingAs($admin)->getJson('/api/v1/superadmin/commercial-billing/businesses/'.$otherBusiness->id.'/orders/'.$entry->id)->assertNotFound();
    }

    public function test_non_superadmin_is_denied_and_status_change_is_audited(): void
    {
        $user = User::factory()->create();
        $business = $this->business('status');
        $this->actingAs($user)->getJson('/api/v1/superadmin/commercial-billing/overview')->assertForbidden();

        $admin = User::factory()->create(['is_superadmin' => true]);
        $this->actingAs($admin)->patchJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/billing-status', ['status' => 'paused', 'reason' => 'Collections review'])->assertOk()->assertJsonPath('data.status', 'paused');
        $this->assertSame('paused', $business->fresh()->commercial_billing_status);
        $this->assertTrue($business->fresh()->is_active);
        $this->assertFalse(app(CommercialOrderIntakeGuard::class)->isRestricted($business->fresh()));
        $audit = CommercialAuditRecord::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('action', 'billing_status_changed')
            ->where('reason', 'Collections review')
            ->sole();
        $this->assertSame(['status' => 'active'], $audit->old_values);
        $this->assertSame(['status' => 'paused'], $audit->new_values);
    }

    public function test_pricing_creation_is_versioned_and_overlap_is_rejected(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('pricing');
        $payload = ['effective_from' => now()->addMonth()->toIso8601String(), 'rate_basis_points' => 750, 'billable_sources' => ['web', 'table_qr'], 'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount', 'currency' => 'PKR'];
        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/pricing-versions', $payload)->assertCreated()->assertJsonPath('data.percent', '7.50%');
        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/pricing-versions', $payload)->assertStatus(422)->assertJsonFragment(['message' => 'COMMERCIAL_PRICING_OVERLAP: Effective pricing periods cannot overlap for a business.']);
    }

    public function test_superadmin_can_change_open_ended_pricing_in_one_request(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('change-pricing');
        $old = $this->pricing($business);
        $effective = now()->addDay()->startOfHour();
        $payload = ['effective_from' => $effective->toIso8601String(), 'rate_basis_points' => 750, 'billable_sources' => ['web', 'table_qr'], 'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount', 'currency' => 'PKR', 'reason' => 'New commercial terms'];

        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/pricing-versions/supersede', $payload)
            ->assertCreated()->assertJsonPath('data.percent', '7.50%');
        $this->assertSame(1000, $old->fresh()->rate_basis_points);
        $this->assertTrue($old->fresh()->effective_until->equalTo($effective));
        $this->assertDatabaseHas('commercial_audit_records', ['business_id' => $business->id, 'action' => 'pricing_changed', 'reason' => 'New commercial terms']);
    }

    public function test_plan_mutation_remains_disabled(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('locked');
        $this->actingAs($admin)->patchJson('/api/v1/superadmin/plans/fake', ['name' => 'Changed'])->assertStatus(410);
    }

    public function test_statement_fallback_filters_and_adjustment_reversal_are_exposed_safely(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('statement');
        $this->pricing($business);
        $start = now()->subMonth()->startOfMonth();
        $end = $start->copy()->addMonth();
        $url = '/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/statements';

        $first = $this->actingAs($admin)->postJson($url, ['period_start' => $start->toIso8601String(), 'period_end' => $end->toIso8601String()])
            ->assertCreated()->assertJsonPath('data.statement_status', 'open');
        $statementId = $first->json('data.id');
        $this->actingAs($admin)->postJson($url, ['period_start' => $start->toIso8601String(), 'period_end' => $end->toIso8601String()])
            ->assertCreated()->assertJsonPath('data.id', $statementId);

        $adjustment = $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/adjustments', [
            'statement_id' => $statementId, 'amount_minor' => 100, 'adjustment_type' => 'correction', 'reason' => 'Rounding correction', 'currency' => 'PKR',
        ])->assertCreated();
        $adjustmentId = $adjustment->json('data.id');
        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/adjustments/'.$adjustmentId.'/reverse', ['reason' => 'Correction withdrawn'])
            ->assertCreated()->assertJsonPath('data.reversal_of_id', $adjustmentId);
        $this->assertSame(0, (int) BillingAdjustment::withoutGlobalScopes()->where('business_id', $business->id)->sum('amount_minor'));

        $number = $first->json('data.statement_number');
        $this->actingAs($admin)->getJson('/api/v1/superadmin/commercial-billing/statements?search='.urlencode($number).'&status=open')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.business.id', $business->id);
        $this->actingAs($admin)->getJson($url.'?status=finalized')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_commercial_overview_separates_order_accrual_and_statement_accounting(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('financial-semantics');
        $statementEnd = now()->startOfMonth();
        $statementStart = $statementEnd->copy()->subMonth();
        $completedAt = $statementEnd->copy()->subDays(3);
        $this->pricing($business, now()->subMonths(2)->toDateTimeString());

        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Financial Customer', 'phone' => '+923001234567']);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'FIN-'.uniqid(),
            'status' => 'completed', 'fulfillment_type' => 'delivery', 'subtotal' => '150.00', 'delivery_fee' => '15.00',
            'discount' => '0.00', 'total' => '165.00', 'payment_method' => 'cod', 'payment_status' => 'paid',
            'source' => 'web', 'is_test' => false, 'placed_at' => $completedAt->copy()->subHour(), 'completed_at' => $completedAt,
        ]);
        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Meal', 'unit_price' => '150.00', 'quantity' => 1,
            'line_total' => '150.00',
        ]);
        app(CommercialOrderBillingService::class)->process($order->id);

        $start = $statementStart->toIso8601String();
        $end = $statementEnd->toIso8601String();
        $qStart = urlencode($start);
        $qEnd = urlencode($end);

        // 1. Charged order exists, but NO statement has been generated yet
        $response = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/overview?period_start={$qStart}&period_end={$qEnd}")->assertOk();
        $response->assertJsonPath('data.billable_orders', 1)
            ->assertJsonPath('data.eligible_order_value.minor', 16500)
            ->assertJsonPath('data.accrued_gross_fee.minor', 1650)
            ->assertJsonPath('data.statemented_payable.minor', 0)
            ->assertJsonPath('data.gross_revenue.minor', 0)
            ->assertJsonPath('data.outstanding.minor', 0)
            ->assertJsonPath('data.collected.minor', 0);

        // 2. Now generate monthly statement
        $statementUrl = '/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/statements';
        $statement = $this->actingAs($admin)->postJson($statementUrl, ['period_start' => $start, 'period_end' => $end])->assertCreated();
        $statementId = $statement->json('data.id');

        // Overview now shows both accrual and statement amounts separately without double-counting
        $responseAfterStatement = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/overview?period_start={$qStart}&period_end={$qEnd}")->assertOk();
        $responseAfterStatement->assertJsonPath('data.billable_orders', 1)
            ->assertJsonPath('data.eligible_order_value.minor', 16500)
            ->assertJsonPath('data.accrued_gross_fee.minor', 1650)
            ->assertJsonPath('data.statemented_payable.minor', 1650)
            ->assertJsonPath('data.gross_revenue.minor', 1650)
            ->assertJsonPath('data.finalized_payable.minor', 0)
            ->assertJsonPath('data.outstanding.minor', 1650);

        // 3. Finalize statement and collect payment
        $finalized = $this->actingAs($admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/statements/{$statementId}/finalize", [
            'reason' => 'Monthly billing cycle finalized',
        ])->assertOk();
        $this->assertNotNull($finalized->json('data.due_at'));
        $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/statements/{$statementId}")
            ->assertOk()
            ->assertJsonPath('data.included_order_count', 1)
            ->assertJsonPath('data.due_at', $finalized->json('data.due_at'));

        $this->actingAs($admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/statements/{$statementId}/collections", [
            'amount_minor' => 1650, 'reference' => 'TXN-12345', 'currency' => 'PKR',
        ])->assertCreated();

        $responseAfterCollect = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/overview?period_start={$qStart}&period_end={$qEnd}")->assertOk();
        $responseAfterCollect->assertJsonPath('data.collected.minor', 1650)
            ->assertJsonPath('data.outstanding.minor', 0)
            ->assertJsonPath('data.finalized_payable.minor', 1650);

        // 4. Boundary check: query for another period [next month] shows 0
        $nextStart = now()->addMonths(2)->startOfMonth()->toIso8601String();
        $nextEnd = now()->addMonths(3)->startOfMonth()->toIso8601String();
        $qNextStart = urlencode($nextStart);
        $qNextEnd = urlencode($nextEnd);
        $responseNext = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/overview?period_start={$qNextStart}&period_end={$qNextEnd}")->assertOk();
        $responseNext->assertJsonPath('data.billable_orders', 0)
            ->assertJsonPath('data.eligible_order_value.minor', 0)
            ->assertJsonPath('data.accrued_gross_fee.minor', 0)
            ->assertJsonPath('data.statemented_payable.minor', 0);
    }

    public function test_postgres_safe_outstanding_only_filter(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $bizWithOutstanding = $this->business('has-outstanding');
        $bizClean = $this->business('no-outstanding');
        $this->pricing($bizWithOutstanding);
        $this->pricing($bizClean);

        $start = now()->startOfMonth()->toIso8601String();
        $end = now()->startOfMonth()->addMonth()->toIso8601String();
        $qStart = urlencode($start);
        $qEnd = urlencode($end);

        // Create statement with outstanding on bizWithOutstanding
        $stUrlA = "/api/v1/superadmin/commercial-billing/businesses/{$bizWithOutstanding->id}/statements";
        $stResA = $this->actingAs($admin)->postJson($stUrlA, ['period_start' => $start, 'period_end' => $end])->assertCreated();
        $stIdA = $stResA->json('data.id');
        // Add positive adjustment to create outstanding
        $this->actingAs($admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$bizWithOutstanding->id}/adjustments", [
            'statement_id' => $stIdA, 'amount_minor' => 500, 'adjustment_type' => 'correction', 'reason' => 'Service fee', 'currency' => 'PKR',
        ])->assertCreated();

        // Check businesses list with outstanding_only
        $response = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/businesses?outstanding_only=1&period_start={$qStart}&period_end={$qEnd}")->assertOk();
        $returnedIds = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($bizWithOutstanding->id, $returnedIds);
        $this->assertNotContains($bizClean->id, $returnedIds);
    }

    public function test_pricing_api_hardening_rejects_unsupported_configurations(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('pricing-hardening');

        $basePayload = [
            'effective_from' => now()->addMonth()->toIso8601String(),
            'rate_basis_points' => 750,
            'billable_sources' => ['web'],
            'eligible_value_components' => ['items', 'delivery'],
            'discount_treatment' => 'after_discount',
            'currency' => 'PKR',
        ];

        // 1. Invalid combination: total + delivery (causes double counting)
        $this->actingAs($admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/pricing-versions", array_merge($basePayload, [
            'eligible_value_components' => ['total', 'delivery'],
        ]))->assertStatus(422);

        // 2. Invalid combination: total + items
        $this->actingAs($admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/pricing-versions", array_merge($basePayload, [
            'eligible_value_components' => ['total', 'items'],
        ]))->assertStatus(422);

        // 3. Unsupported billing_model
        $this->actingAs($admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/pricing-versions", array_merge($basePayload, [
            'billing_model' => 'fixed_flat',
        ]))->assertStatus(422);

        // 4. Unsupported charge_trigger
        $this->actingAs($admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/pricing-versions", array_merge($basePayload, [
            'charge_trigger' => 'order_placed',
        ]))->assertStatus(422);

        // 5. Unsupported billing_cycle
        $this->actingAs($admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/pricing-versions", array_merge($basePayload, [
            'billing_cycle' => 'annual',
        ]))->assertStatus(422);

        // 6. Valid canonical combination: ['total'] only
        $this->actingAs($admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/pricing-versions", array_merge($basePayload, [
            'eligible_value_components' => ['total'],
            'billing_model' => 'percentage',
            'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order',
        ]))->assertCreated()->assertJsonPath('data.percent', '7.50%');
    }

    private function business(string $suffix): Business
    {
        $business = Business::create(['name' => 'Admin '.$suffix.' '.uniqid(), 'slug' => 'admin-'.$suffix.'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved']);
        $this->provisionPayPerOrderContract($business);

        return $business;
    }

    private function pricing(Business $business, ?string $effectiveFrom = null): BusinessBillingPricingVersion
    {
        return app(CommercialPricingVersionService::class)->create($business->id, ['rate_basis_points' => 1000, 'billable_sources' => ['web', 'table_qr'], 'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount', 'currency' => 'PKR', 'effective_from' => $effectiveFrom ?? now()->subDay()]);
    }
}
