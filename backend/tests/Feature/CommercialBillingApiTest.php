<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommercialBillingApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_and_manager_can_read_overview_but_operator_is_denied(): void
    {
        [$owner, $business] = $this->businessWithMember('owner');
        $manager = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $manager->id, 'role' => 'manager', 'is_active' => true]);
        $operator = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $operator->id, 'role' => 'operator', 'is_active' => true]);

        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/overview')->assertOk();
        $this->actingAs($manager)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/overview')->assertOk();
        $this->actingAs($operator)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/overview')->assertForbidden();
    }

    public function test_overview_uses_real_entries_rate_and_exact_estimate_without_internal_ai_fields(): void
    {
        \Carbon\Carbon::setTestNow('2026-10-15 12:00:00');
        [$owner, $business] = $this->businessWithMember('overview');
        $this->pricing($business);
        $this->chargedOrder($business);
        $this->excludedOrder($business);

        $response = $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/overview')->assertOk();
        $response->assertJsonPath('data.orders_handled', 2)
            ->assertJsonPath('data.eligible_order_value.minor', 12000)
            ->assertJsonPath('data.current_fee_rate.percent', '10.00%')
            ->assertJsonPath('data.estimated_charges.minor', 1200);
        $payload = json_encode($response->json(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('provider_cost', $payload);
        $this->assertStringNotContainsString('input_tokens', $payload);
        $this->assertStringNotContainsString('gemini', strtolower($payload));
        \Carbon\Carbon::setTestNow(null);
    }

    public function test_missing_pricing_is_truthful_and_does_not_fabricate_rate_or_charge(): void
    {
        [$owner, $business] = $this->businessWithMember('no-pricing');
        $this->chargedOrder($business, false, false);

        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/overview')
            ->assertOk()->assertJsonPath('data.current_fee_rate.configured', false)->assertJsonPath('data.estimated_charges.minor', 0);
    }

    public function test_orders_are_paginated_and_excluded_entry_detail_is_visible(): void
    {
        [$owner, $business] = $this->businessWithMember('orders');
        $this->pricing($business);
        $this->chargedOrder($business);
        $excluded = $this->excludedOrder($business);

        $list = $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/orders?per_page=1')->assertOk();
        $list->assertJsonStructure(['data', 'meta' => ['current_page', 'last_page', 'total']]);
        $detail = $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/orders/'.$excluded->billingEntry->id)->assertOk();
        $detail->assertJsonPath('data.billing_status', 'excluded')->assertJsonPath('data.fee.minor', 0)->assertJsonPath('data.exclusion_reason', 'manual_source');
    }

    public function test_statement_list_and_detail_are_read_only_commercial_data(): void
    {
        [$owner, $business] = $this->businessWithMember('statement');
        $this->pricing($business);
        $this->chargedOrder($business);
        $start = now()->startOfDay();
        $statement = app(CommercialStatementService::class)->finalize(app(CommercialStatementService::class)->generateDraft($business->id, $start, now()->subMinute()), $owner->id);

        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/statements')->assertOk()
            ->assertJsonPath('data.0.final_payable.minor', $statement->final_payable_minor)
            ->assertJsonPath('data.0.included_order_count', 1)
            ->assertJsonPath('data.0.due_at', $statement->due_at->toIso8601String());
        $detail = $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/statements/'.$statement->id)->assertOk();
        $detail->assertJsonPath('data.statement_status', 'finalized')
            ->assertJsonPath('data.outstanding.minor', $statement->outstanding_minor)
            ->assertJsonPath('data.included_order_count', 1)
            ->assertJsonPath('data.due_at', $statement->due_at->toIso8601String());
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->postJson('/api/v1/billing/overview')->assertStatus(405);
    }

    public function test_cross_business_resources_are_not_retrievable(): void
    {
        [$ownerA, $businessA] = $this->businessWithMember('tenant-a');
        [, $businessB] = $this->businessWithMember('tenant-b');
        $this->pricing($businessB);
        $orderB = $this->chargedOrder($businessB);

        $this->actingAs($ownerA)->withHeader('X-Business-Id', $businessB->id)->getJson('/api/v1/billing/overview')->assertForbidden();
        $this->actingAs($ownerA)->withHeader('X-Business-Id', $businessA->id)->getJson('/api/v1/billing/orders/'.$orderB->billingEntry->id)->assertNotFound();
    }

    private function businessWithMember(string $suffix): array
    {
        $business = Business::create(['name' => 'Billing API '.$suffix.' '.uniqid(), 'slug' => 'billing-api-'.$suffix.'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved']);
        $this->provisionPayPerOrderContract($business, now()->subYears(2));
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        return [$owner, $business];
    }

    private function pricing(Business $business): void
    {
        app(CommercialPricingVersionService::class)->create($business->id, ['billing_model' => 'percentage', 'rate_basis_points' => 1000, 'billable_sources' => ['web'], 'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed', 'billing_cycle' => 'per_order', 'currency' => 'PKR', 'effective_from' => now()->subDay()]);
    }

    private function chargedOrder(Business $business, bool $billable = true, bool $withPricing = true): RestaurantOrder
    {
        if ($withPricing && ! BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->exists()) {
            $this->pricing($business);
        }
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Billing Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'BILL-'.uniqid(), 'status' => 'completed', 'fulfillment_type' => 'delivery', 'subtotal' => '100.00', 'delivery_fee' => '20.00', 'discount' => '0.00', 'total' => '120.00', 'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => $billable ? 'web' : 'manual', 'is_test' => false, 'placed_at' => now()->subHours(2), 'completed_at' => now()->subHour()]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Pizza', 'unit_price' => '100.00', 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => '100.00']);
        app(CommercialOrderBillingService::class)->process($order->id);

        return $order->fresh('billingEntry');
    }

    private function excludedOrder(Business $business): RestaurantOrder
    {
        return $this->chargedOrder($business, false);
    }
}
