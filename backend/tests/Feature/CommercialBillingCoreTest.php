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

    public function test_exact_value_and_round_half_up_fee_are_snapshot_based(): void
    {
        $business = $this->business('exact');
        $this->pricing($business, ['rate_basis_points' => 750, 'discount_treatment' => 'after_discount']);
        $order = $this->order($business, 'qr_menu', 'completed', false, [
            'subtotal' => '100.00', 'delivery_fee' => '20.00', 'discount' => '10.00', 'total' => '110.00',
        ]);

        $entry = app(CommercialOrderBillingService::class)->process($order->id);

        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, $entry->billing_status);
        $this->assertSame(11000, $entry->eligible_value_minor);
        $this->assertSame(825, $entry->fee_amount_minor);
        $this->assertSame('table_qr', $entry->source_snapshot);
        $this->assertSame(750, $entry->rate_snapshot_basis_points);
        $this->assertSame(1, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());
    }

    public function test_paused_business_still_accrues_the_same_commercial_order_fee_as_an_active_business(): void
    {
        $activeBusiness = $this->business('active-accrual');
        $pausedBusiness = $this->business('paused-accrual');
        $pausedBusiness->update(['commercial_billing_status' => 'paused']);
        $this->pricing($activeBusiness);
        $pausedPricing = $this->pricing($pausedBusiness);

        $activeEntry = app(CommercialOrderBillingService::class)->process($this->order($activeBusiness, 'web', 'completed', false)->id);
        $pausedOrder = $this->order($pausedBusiness, 'web', 'completed', false);
        $pausedEntry = app(CommercialOrderBillingService::class)->process($pausedOrder->id);

        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, $pausedEntry->billing_status);
        $this->assertSame($pausedPricing->id, $pausedEntry->pricing_version_id);
        $this->assertSame($pausedBusiness->id, $pausedEntry->business_id);
        $this->assertSame($pausedOrder->id, $pausedEntry->restaurant_order_id);
        $this->assertSame($activeEntry->eligible_value_minor, $pausedEntry->eligible_value_minor);
        $this->assertSame($activeEntry->fee_amount_minor, $pausedEntry->fee_amount_minor);
    }

    public function test_billable_sources_are_normalized_and_non_billable_sources_are_excluded(): void
    {
        $business = $this->business('sources');
        $this->pricing($business, ['billable_sources' => ['whatsapp_ai', 'web', 'table_qr']]);
        $billing = app(CommercialOrderBillingService::class);

        foreach (['whatsapp_ai', 'web', 'qr_menu'] as $source) {
            $entry = $billing->process($this->order($business, $source, 'completed', false)->id);
            $this->assertSame(OrderBillingEntry::STATUS_CHARGED, $entry->billing_status);
        }
        foreach (['dashboard', 'admin', 'whatsapp', 'whatsapp_human'] as $source) {
            $entry = $billing->process($this->order($business, $source, 'completed', false)->id);
            $this->assertSame(OrderBillingEntry::STATUS_EXCLUDED, $entry->billing_status);
            $this->assertNotNull($entry->exclusion_reason);
            $this->assertSame(0, $entry->fee_amount_minor);
        }

        $testEntry = $billing->process($this->order($business, 'web', 'completed', true)->id);
        $this->assertSame('test_order', $testEntry->exclusion_reason);
        $cancelledEntry = $billing->process($this->order($business, 'web', 'cancelled', false)->id);
        $this->assertSame('charge_trigger_not_reached', $cancelledEntry->exclusion_reason);
    }

    public function test_missing_pricing_is_pending_and_reconciliation_can_later_charge_once(): void
    {
        $business = $this->business('missing-pricing');
        $order = $this->order($business, 'web', 'completed', false);
        $billing = app(CommercialOrderBillingService::class);

        $pending = $billing->process($order->id);
        $this->assertSame(OrderBillingEntry::STATUS_PENDING, $pending->billing_status);
        $this->assertSame('missing_pricing', $pending->exclusion_reason);
        $this->assertSame(0, $pending->fee_amount_minor);

        $this->pricing($business);
        $charged = $billing->process($order->id);
        $again = $billing->process($order->id);
        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, $charged->billing_status);
        $this->assertSame($charged->id, $again->id);
        $this->assertSame(1, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());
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
        $business = Business::create([
            'name' => 'Commercial '.$suffix.' '.uniqid(),
            'slug' => 'commercial-'.$suffix.'-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        $this->provisionPayPerOrderContract($business);

        return $business;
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
