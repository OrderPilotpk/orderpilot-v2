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
use Illuminate\Support\Facades\Log;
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

    public function test_an_order_missed_for_days_is_still_recovered_by_default(): void
    {
        $business = $this->business('missed-days');
        $this->pricing($business);

        // A billing job missed for 4 days (100 hours): the old 72 hour window lost this fee for good.
        $order = $this->completedOrder($business, now()->subHours(100));

        $this->assertSame(0, Artisan::call('commercial:reconcile-order-billing'));

        $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->first();
        $this->assertNotNull($entry);
        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, $entry->billing_status);
    }

    public function test_an_order_older_than_the_90_day_window_needs_an_explicit_since(): void
    {
        $business = $this->business('very-old');
        $this->pricing($business);
        $order = $this->completedOrder($business, now()->subDays(120));

        Artisan::call('commercial:reconcile-order-billing');
        $this->assertNull(OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->first());

        Artisan::call('commercial:reconcile-order-billing', ['--since' => now()->subDays(200)->toIso8601String()]);
        $this->assertNotNull(OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->first());
    }

    public function test_an_order_completed_a_moment_ago_is_left_to_the_normal_billing_job(): void
    {
        $business = $this->business('grace');
        $this->pricing($business);
        $fresh = $this->completedOrder($business, now()->subMinutes(2));
        $older = $this->completedOrder($business, now()->subMinutes(30));

        Artisan::call('commercial:reconcile-order-billing');

        $this->assertNull(OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $fresh->id)->first());
        $this->assertNotNull(OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $older->id)->first());
    }

    public function test_a_backlog_larger_than_the_limit_is_drained_oldest_first_over_the_following_runs(): void
    {
        $business = $this->business('backlog');
        $this->pricing($business);
        $oldest = $this->completedOrder($business, now()->subHours(9));
        $middle = $this->completedOrder($business, now()->subHours(8));
        $newest = $this->completedOrder($business, now()->subHours(7));

        Artisan::call('commercial:reconcile-order-billing', ['--limit' => 2, '--stale' => 100000]);
        $billed = fn ($order) => OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->exists();
        $this->assertTrue($billed($oldest));
        $this->assertTrue($billed($middle));
        $this->assertFalse($billed($newest));

        Artisan::call('commercial:reconcile-order-billing', ['--limit' => 2]);
        $this->assertTrue($billed($newest));
    }

    public function test_an_order_that_stays_unbilled_is_reported_as_an_error_and_the_run_fails(): void
    {
        $business = $this->business('stuck');
        $this->pricing($business);
        $order = $this->completedOrder($business, now()->subHours(3));

        // Billing cannot create this order's entry (any failure inside process() behaves the same way).
        OrderBillingEntry::creating(function () {
            throw new \RuntimeException('cannot bill');
        });
        Log::spy();

        $this->assertSame(1, Artisan::call('commercial:reconcile-order-billing'));

        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context = []) => $message === 'Commercial billing: completed orders still have no billing entry.'
            && ($context['count'] ?? null) === 1
            && in_array($order->id, $context['sample_order_ids'] ?? [], true))->once();
    }

    public function test_a_clean_run_succeeds_and_reports_nothing(): void
    {
        $business = $this->business('clean');
        $this->pricing($business);
        $this->completedOrder($business, now()->subHours(3));
        Log::spy();

        $this->assertSame(0, Artisan::call('commercial:reconcile-order-billing'));

        Log::shouldNotHaveReceived('error');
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

    private function business(string $suffix): Business
    {
        return Business::create([
            'name' => 'Reconcile '.$suffix.' '.uniqid(),
            'slug' => 'reconcile-'.$suffix.'-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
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
