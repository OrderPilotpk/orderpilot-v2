<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class CommercialOrderBillingReconcileRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_recent_completed_order_without_entry_is_recovered_by_default_invocation(): void
    {
        $business = $this->business('recent');
        $this->pricing($business);

        $order = $this->completedOrder($business, now()->subHours(2));
        $this->assertSame(0, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());

        Artisan::call('commercial:reconcile-order-billing');

        $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->first();
        $this->assertNotNull($entry);
        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, $entry->billing_status);
        $this->assertSame(10000, $entry->eligible_value_minor);
        $this->assertSame(1000, $entry->fee_amount_minor);
    }

    public function test_paused_business_completed_order_is_recovered_by_reconciliation(): void
    {
        $business = $this->business('paused-recovery');
        $business->update(['commercial_billing_status' => 'paused']);
        $pricing = $this->pricing($business);
        $order = $this->completedOrder($business, now()->subHours(2));

        Artisan::call('commercial:reconcile-order-billing', ['--business' => $business->id]);

        $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->sole();
        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, $entry->billing_status);
        $this->assertSame($pricing->id, $entry->pricing_version_id);
        $this->assertSame($business->id, $entry->business_id);
        $this->assertSame($order->id, $entry->restaurant_order_id);
        $this->assertSame(1000, $entry->fee_amount_minor);
    }

    public function test_historical_order_outside_lookback_is_not_automatically_recovered(): void
    {
        $business = $this->business('historical');
        $this->pricing($business);

        // Completed 100 hours ago (> default 72h lookback)
        $order = $this->completedOrder($business, now()->subHours(100));

        Artisan::call('commercial:reconcile-order-billing');

        $this->assertNull(OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->first());
    }

    public function test_since_option_can_recover_older_order(): void
    {
        $business = $this->business('since');
        $this->pricing($business);

        $order = $this->completedOrder($business, now()->subDays(10));
        $this->assertNull(OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->first());

        Artisan::call('commercial:reconcile-order-billing', [
            '--since' => now()->subDays(15)->toIso8601String(),
        ]);

        $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->first();
        $this->assertNotNull($entry);
        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, $entry->billing_status);
    }

    public function test_existing_billing_entry_is_not_duplicated(): void
    {
        $business = $this->business('idempotent');
        $this->pricing($business);

        $order = $this->completedOrder($business, now()->subHours(5));

        Artisan::call('commercial:reconcile-order-billing');
        $this->assertSame(1, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());

        Artisan::call('commercial:reconcile-order-billing');
        $this->assertSame(1, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());
    }

    public function test_business_filter_remains_tenant_safe(): void
    {
        $businessA = $this->business('tenant-a');
        $businessB = $this->business('tenant-b');
        $this->pricing($businessA);
        $this->pricing($businessB);

        $orderA = $this->completedOrder($businessA, now()->subHours(3));
        $orderB = $this->completedOrder($businessB, now()->subHours(3));

        Artisan::call('commercial:reconcile-order-billing', [
            '--business' => $businessA->id,
        ]);

        $this->assertNotNull(OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $orderA->id)->first());
        $this->assertNull(OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $orderB->id)->first());
    }

    public function test_pending_missing_pricing_entry_is_retried_when_pricing_added(): void
    {
        $business = $this->business('pending-retry');
        // Completed order without pricing first -> gets created as pending missing_pricing
        $order = $this->completedOrder($business, now()->subHours(4));

        Artisan::call('commercial:reconcile-order-billing');
        $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->first();
        $this->assertNotNull($entry);
        $this->assertSame(OrderBillingEntry::STATUS_PENDING, $entry->billing_status);
        $this->assertSame('missing_pricing', $entry->exclusion_reason);

        // Now add pricing
        $this->pricing($business);

        Artisan::call('commercial:reconcile-order-billing');
        $entry->refresh();
        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, $entry->billing_status);
        $this->assertSame(1000, $entry->fee_amount_minor);
    }

    public function test_ineligible_candidates_before_limit_do_not_starve_eligible_ppo_recovery(): void
    {
        $monthly = $this->business('starved-monthly');
        \App\Models\BusinessBillingContract::withoutGlobalScopes()->where('business_id', $monthly->id)->delete();
        app(\App\Domain\Billing\BillingContractService::class)->create($monthly->id, \App\Models\BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, now()->subDay(), 'Monthly fixture');
        for ($i = 0; $i < 3; $i++) {
            $order = $this->completedOrder($monthly, now()->subHours(2)->subMinutes($i));
            OrderBillingEntry::create(['business_id' => $monthly->id, 'restaurant_order_id' => $order->id, 'order_number_snapshot' => $order->order_number, 'source_snapshot' => 'web', 'order_value_minor' => 10000, 'eligible_value_minor' => 0, 'fee_amount_minor' => 0, 'currency' => 'PKR', 'billing_status' => OrderBillingEntry::STATUS_PENDING, 'exclusion_reason' => 'missing_pricing']);
        }
        $ppo = $this->business('starved-ppo');
        $this->pricing($ppo);
        $eligible = $this->completedOrder($ppo, now()->subHour());

        Artisan::call('commercial:reconcile-order-billing', ['--limit' => 1]);

        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $eligible->id)->sole()->billing_status);
    }

    private function business(string $suffix): Business
    {
        $business = Business::create([
            'name' => 'Reconcile '.$suffix.' '.uniqid(),
            'slug' => 'reconcile-'.$suffix.'-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+92300'.random_int(1000000, 9999999),
            'currency' => 'PKR',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        $this->provisionPayPerOrderContract($business);

        return $business;
    }

    private function pricing(Business $business): BusinessBillingPricingVersion
    {
        return app(CommercialPricingVersionService::class)->create($business->id, [
            'rate_basis_points' => 1000,
            'billable_sources' => ['web', 'table_qr', 'whatsapp'],
            'eligible_value_components' => ['items', 'delivery'],
            'discount_treatment' => 'after_discount',
            'currency' => 'PKR',
            'effective_from' => now()->subDays(30),
        ]);
    }

    private function completedOrder(Business $business, $completedAt): RestaurantOrder
    {
        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Customer '.uniqid(),
            'phone' => '+92300'.random_int(1000000, 9999999),
        ]);

        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'REC-'.uniqid(),
            'status' => 'completed',
            'fulfillment_type' => 'delivery',
            'subtotal' => '80.00',
            'delivery_fee' => '20.00',
            'discount' => '0.00',
            'total' => '100.00',
            'payment_method' => 'cod',
            'payment_status' => 'paid',
            'source' => 'web',
            'is_test' => false,
            'placed_at' => $completedAt->copy()->subMinutes(30),
            'completed_at' => $completedAt,
        ]);

        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id,
            'item_name_snapshot' => 'Food item',
            'unit_price' => '80.00',
            'quantity' => 1,
            'line_total' => '80.00',
        ]);

        return $order;
    }
}
