<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use LogicException;
use Tests\TestCase;

/**
 * Changing the commission ("supersede") must work for a restaurant whose orders are already billed: the old version
 * only gets an end date, after the last order billed with it, and what was charged never changes.
 */
class PricingSupersedeAfterBillingTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Business::create([
            'name' => 'Supersede '.uniqid(), 'slug' => 'supersede-'.uniqid(), 'type' => 'restaurant',
            'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved',
        ]);
    }

    private function attributes(int $basisPoints, string $from): array
    {
        return [
            'rate_basis_points' => $basisPoints, 'billable_sources' => ['web', 'table_qr', 'whatsapp_ai'],
            'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount',
            'currency' => 'PKR', 'effective_from' => Carbon::parse($from),
        ];
    }

    private function completedOrder(string $completedAt): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $this->business->id, 'name' => 'Customer '.uniqid(), 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create([
            'business_id' => $this->business->id, 'customer_id' => $customer->id, 'order_number' => 'SS-'.uniqid(), 'status' => 'completed',
            'fulfillment_type' => 'delivery', 'subtotal' => '80.00', 'delivery_fee' => '20.00', 'discount' => '0.00', 'total' => '100.00',
            'payment_method' => 'cod', 'payment_status' => 'paid', 'source' => 'web', 'is_test' => false,
            'placed_at' => Carbon::parse($completedAt)->subMinutes(30), 'completed_at' => Carbon::parse($completedAt),
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Food item', 'unit_price' => '80.00', 'quantity' => 1, 'line_total' => '80.00']);

        return $order;
    }

    private function bill(RestaurantOrder $order): OrderBillingEntry
    {
        return app(CommercialOrderBillingService::class)->process($order->id);
    }

    public function test_the_rate_can_be_changed_after_orders_were_billed_and_each_order_keeps_its_own_rate(): void
    {
        $service = app(CommercialPricingVersionService::class);
        $old = $service->create($this->business->id, $this->attributes(500, '2026-09-01 00:00:00'));
        $before = $this->bill($this->completedOrder('2026-10-01 12:00:00'));
        $this->assertSame($old->id, $before->pricing_version_id);
        $this->assertSame(500, $before->fee_amount_minor, '5 percent of 100.00 is 5.00, which is 500 minor units');

        $new = $service->supersede($this->business->id, $this->attributes(1000, '2026-10-15 00:00:00'), 'Test: commission 10 percent');

        $this->assertSame(500, $old->fresh()->rate_basis_points, 'the old rate is untouched');
        $this->assertTrue($old->fresh()->effective_until->equalTo(Carbon::parse('2026-10-15 00:00:00')));
        $this->assertSame(1000, $new->rate_basis_points);

        $after = $this->bill($this->completedOrder('2026-10-20 12:00:00'));
        $this->assertSame($new->id, $after->pricing_version_id);
        $this->assertSame(1000, $after->fee_amount_minor, '10 percent of 100.00');
        $this->assertSame(500, $before->fresh()->fee_amount_minor, 'the earlier charge is not recalculated');
        $this->assertSame($old->id, $before->fresh()->pricing_version_id);
    }

    public function test_a_change_cannot_start_before_an_order_that_was_already_billed(): void
    {
        $service = app(CommercialPricingVersionService::class);
        $old = $service->create($this->business->id, $this->attributes(500, '2026-09-01 00:00:00'));
        $this->bill($this->completedOrder('2026-10-01 12:00:00'));

        try {
            $service->supersede($this->business->id, $this->attributes(1000, '2026-09-20 00:00:00'), 'Backdated');
            $this->fail('A change that starts before a billed order must be refused.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('COMMERCIAL_PRICING_VERSION_IMMUTABLE', $exception->getMessage());
            $this->assertStringContainsString('last order billed', $exception->getMessage());
        }

        $this->assertNull($old->fresh()->effective_until, 'nothing was half changed');
        $this->assertCount(1, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $this->business->id)->get());
    }

    public function test_what_a_billed_version_was_calculated_with_still_cannot_be_edited(): void
    {
        $version = app(CommercialPricingVersionService::class)->create($this->business->id, $this->attributes(500, '2026-09-01 00:00:00'));
        $this->bill($this->completedOrder('2026-10-01 12:00:00'));

        foreach ([['rate_basis_points' => 900], ['effective_from' => Carbon::parse('2026-09-05 00:00:00')], ['currency' => 'USD'], ['discount_treatment' => 'before_discount']] as $change) {
            try {
                $version->fresh()->update($change);
                $this->fail('Editing '.array_key_first($change).' of a billed version must be refused.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('COMMERCIAL_PRICING_VERSION_IMMUTABLE', $exception->getMessage());
            }
        }
    }

    public function test_a_billed_version_cannot_be_reopened_or_deleted(): void
    {
        $service = app(CommercialPricingVersionService::class);
        $old = $service->create($this->business->id, $this->attributes(500, '2026-09-01 00:00:00'));
        $this->bill($this->completedOrder('2026-10-01 12:00:00'));
        $service->supersede($this->business->id, $this->attributes(1000, '2026-10-15 00:00:00'), 'Raise');

        $this->expectException(LogicException::class);
        try {
            $old->fresh()->update(['effective_until' => null]);
        } finally {
            $this->assertNotNull($old->fresh()->effective_until);
        }
    }

    public function test_a_billed_version_cannot_be_deleted(): void
    {
        $old = app(CommercialPricingVersionService::class)->create($this->business->id, $this->attributes(500, '2026-09-01 00:00:00'));
        $this->bill($this->completedOrder('2026-10-01 12:00:00'));

        $this->expectException(LogicException::class);
        $old->fresh()->delete();
    }

    public function test_changing_the_rate_a_second_time_works_too(): void
    {
        $service = app(CommercialPricingVersionService::class);
        $service->create($this->business->id, $this->attributes(500, '2026-09-01 00:00:00'));
        $this->bill($this->completedOrder('2026-10-01 12:00:00'));
        $second = $service->supersede($this->business->id, $this->attributes(1000, '2026-10-15 00:00:00'), 'Raise');
        $this->bill($this->completedOrder('2026-10-20 12:00:00'));

        $third = $service->supersede($this->business->id, $this->attributes(200, '2026-11-01 00:00:00'), 'Set the real rate');

        $this->assertSame(200, $third->rate_basis_points);
        $this->assertTrue($second->fresh()->effective_until->equalTo(Carbon::parse('2026-11-01 00:00:00')));
        $this->assertSame($third->id, $service->resolve($this->business->id, Carbon::parse('2026-11-05 00:00:00'))->id);
    }
}
