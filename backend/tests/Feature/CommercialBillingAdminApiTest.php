<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Models\BillingAdjustment;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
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
        $this->assertDatabaseHas('commercial_audit_records', ['business_id' => $business->id, 'action' => 'billing_status_changed', 'reason' => 'Collections review']);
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

    private function business(string $suffix): Business
    {
        return Business::create(['name' => 'Admin '.$suffix.' '.uniqid(), 'slug' => 'admin-'.$suffix.'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved']);
    }

    private function pricing(Business $business): BusinessBillingPricingVersion
    {
        return app(CommercialPricingVersionService::class)->create($business->id, ['rate_basis_points' => 1000, 'billable_sources' => ['web', 'table_qr'], 'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount', 'currency' => 'PKR', 'effective_from' => now()->subDay()]);
    }
}
