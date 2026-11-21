<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\CommercialAuditRecord;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class CommercialBillingCoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_pricing_versions_are_effective_dated_non_overlapping_and_immutable_after_use(): void
    {
        $business = $this->business('pricing');
        $pricing = $this->pricing($business, [
            'effective_from' => Carbon::parse('2026-10-01'),
            'effective_until' => Carbon::parse('2026-12-01'),
            'rate_basis_points' => 1000,
        ]);
        $future = $this->pricing($business, [
            'effective_from' => Carbon::parse('2026-12-01'),
            'rate_basis_points' => 750,
        ]);

        $this->assertSame(1, $pricing->version);
        $this->assertSame(2, $future->version);
        $this->assertSame($pricing->id, app(CommercialPricingVersionService::class)->resolve($business->id, Carbon::parse('2026-11-01'))->id);
        $this->assertSame($future->id, app(CommercialPricingVersionService::class)->resolve($business->id, Carbon::parse('2026-12-01'))->id);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('COMMERCIAL_PRICING_OVERLAP');
        app(CommercialPricingVersionService::class)->create($business->id, $this->pricingAttributes([
            'effective_from' => Carbon::parse('2026-11-15'),
        ]));
    }

    public function test_used_pricing_snapshot_cannot_be_changed(): void
    {
        $business = $this->business('immutable');
        $pricing = $this->pricing($business);
        $order = $this->order($business, 'qr_menu', 'completed', false);
        app(CommercialOrderBillingService::class)->process($order->id);

        $this->expectException(LogicException::class);
        $pricing->update(['rate_basis_points' => 750]);
    }

    public function test_open_ended_pricing_can_be_atomically_superseded_without_changing_historical_rate(): void
    {
        $business = $this->business('supersede');
        $old = $this->pricing($business, ['effective_from' => Carbon::parse('2026-09-01 00:00:00')]);
        $effective = Carbon::parse('2026-10-05 00:00:00');
        $new = app(CommercialPricingVersionService::class)->supersede($business->id, $this->pricingAttributes([
            'effective_from' => $effective, 'rate_basis_points' => 800,
        ]), 'Contract renewal');

        $this->assertSame(1000, $old->fresh()->rate_basis_points);
        $this->assertTrue($old->fresh()->effective_until->equalTo($effective));
        $this->assertSame(800, $new->rate_basis_points);
        $this->assertNull($new->effective_until);
        $this->assertSame($old->id, app(CommercialPricingVersionService::class)->resolve($business->id, $effective->copy()->subSecond())->id);
        $this->assertSame($new->id, app(CommercialPricingVersionService::class)->resolve($business->id, $effective)->id);
        $audit = CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', 'pricing_changed')->firstOrFail();
        $this->assertSame($old->id, $audit->old_values['id']);
        $this->assertSame($new->id, $audit->new_values['id']);
        $this->assertSame('Contract renewal', $audit->reason);
    }

    public function test_inconsistent_order_financial_snapshots_require_review_instead_of_charging(): void
    {
        $business = $this->business('reconciliation');
        $this->pricing($business);
        $billing = app(CommercialOrderBillingService::class);

        $itemMismatch = $this->order($business, 'web', 'completed', false, ['subtotal' => '99.00']);
        $entry = $billing->process($itemMismatch->id);
        $this->assertSame(OrderBillingEntry::STATUS_PENDING, $entry->billing_status);
        $this->assertSame('data_inconsistent', $entry->exclusion_reason);
        $this->assertSame('order_total_mismatch', $entry->calculation_breakdown['review_reason']);
        $this->assertSame(0, $entry->fee_amount_minor);

        $badDiscount = $this->order($business, 'web', 'completed', false, ['discount' => '130.00', 'total' => '0.00']);
        $entry = $billing->process($badDiscount->id);
        $this->assertSame('discount_exceeds_base', $entry->calculation_breakdown['review_reason']);

        $pickupWithDelivery = $this->order($business, 'web', 'completed', false, ['fulfillment_type' => 'pickup']);
        $entry = $billing->process($pickupWithDelivery->id);
        $this->assertSame('non_delivery_order_has_delivery_fee', $entry->calculation_breakdown['review_reason']);
    }

    public function test_pricing_and_entries_are_business_scoped(): void
    {
        $businessA = $this->business('tenant-a');
        $businessB = $this->business('tenant-b');
        $pricingA = $this->pricing($businessA);
        $orderB = $this->order($businessB, 'web', 'completed', false);

        $entry = app(CommercialOrderBillingService::class)->process($orderB->id);

        $this->assertSame(OrderBillingEntry::STATUS_PENDING, $entry->billing_status);
        $this->assertNull($entry->pricing_version_id);
        $this->assertNull(app(CommercialPricingVersionService::class)->resolve($businessB->id, now()));
        $this->assertNotNull(BusinessBillingPricingVersion::withoutGlobalScopes()->find($pricingA->id));
    }

    private function pricing(Business $business, array $overrides = []): BusinessBillingPricingVersion
    {
        return app(CommercialPricingVersionService::class)->create($business->id, $this->pricingAttributes($overrides));
    }

    private function pricingAttributes(array $overrides = []): array
    {
        return array_merge([
            'billing_model' => 'percentage',
            'rate_basis_points' => 1000,
            'billable_sources' => ['whatsapp_ai', 'web', 'table_qr'],
            'eligible_value_components' => ['items', 'delivery'],
            'discount_treatment' => 'after_discount',
            'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order',
            'currency' => 'PKR',
            'effective_from' => now()->subDay(),
        ], $overrides);
    }

    private function business(string $suffix): Business
    {
        return Business::create([
            'name' => 'Commercial '.$suffix.' '.uniqid(),
            'slug' => 'commercial-'.$suffix.'-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
    }

    private function order(Business $business, string $source, string $status, bool $isTest, array $amounts = []): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Commercial Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create(array_merge([
            'business_id' => $business->id,
            'order_number' => strtoupper(substr($source, 0, 3)).'-'.uniqid(),
            'customer_id' => $customer->id,
            'status' => $status,
            'fulfillment_type' => 'delivery',
            'subtotal' => '100.00',
            'delivery_fee' => '20.00',
            'discount' => '10.00',
            'total' => '110.00',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'source' => $source,
            'is_test' => $isTest,
            'placed_at' => now()->subHour(),
            'completed_at' => $status === 'completed' ? now() : null,
        ], $amounts));
        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id,
            'item_name_snapshot' => 'Pizza',
            'unit_price' => '100.00',
            'quantity' => 1,
            'variant_price_adjustment' => '0.00',
            'line_total' => $amounts['subtotal'] ?? '100.00',
        ]);

        return $order->fresh('items');
    }
}
