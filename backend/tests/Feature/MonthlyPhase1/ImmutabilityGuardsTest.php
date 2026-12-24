<?php

namespace Tests\Feature\MonthlyPhase1;

use App\Models\BusinessCommercialModel;
use App\Models\RestaurantOrder;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The model events are not enough: a query-builder update, a raw statement, an upsert or a bulk update bypasses them. The
 * database itself refuses to change a pin or to touch the model history, on every write path.
 */
class ImmutabilityGuardsTest extends TestCase
{
    use MonthlyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function refused(callable $write, string $why): void
    {
        try {
            $write();
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()), $why);

            return;
        }
        $this->fail("{$why}: the write was accepted");
    }

    public function test_a_pin_cannot_be_changed_by_any_write_path(): void
    {
        $b = $this->makeBusiness();
        $this->markPrepaid($b);
        $pinned = $this->makeOrder($b);
        $unpinned = $this->makeUnpinnedOrder($b);
        $this->assertSame('payg', $pinned->commercial_model);

        $this->refused(fn () => RestaurantOrder::query()->whereKey($pinned->id)->update(['commercial_model' => 'monthly_subscription']), 'bulk Eloquent update of a pin');
        $this->refused(fn () => DB::table('restaurant_orders')->where('id', $pinned->id)->update(['commercial_model' => 'legacy_weekly']), 'query-builder update of a pin');
        $this->refused(fn () => DB::table('restaurant_orders')->where('id', $pinned->id)->update(['commercial_model' => null]), 'clearing a pin');
        $this->refused(fn () => DB::update('update restaurant_orders set commercial_model = ? where id = ?', ['monthly_subscription', $pinned->id]), 'raw update of a pin');
        $this->refused(fn () => DB::table('restaurant_orders')->where('id', $unpinned->id)->update(['commercial_model' => 'payg']), 'back-filling a legacy order');
        $this->refused(fn () => RestaurantOrder::withoutEvents(fn () => RestaurantOrder::query()->whereKey($pinned->id)->update(['commercial_model' => 'monthly_subscription'])), 'update with model events switched off');
        $this->refused(fn () => DB::table('restaurant_orders')->upsert([[ 'id' => $pinned->id, 'business_id' => $b->id, 'order_number' => $pinned->order_number, 'customer_id' => $pinned->customer_id,
            'status' => 'new', 'fulfillment_type' => 'delivery', 'subtotal' => '1.00', 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => '1.00', 'payment_method' => 'cod',
            'payment_status' => 'pending', 'source' => 'whatsapp_ai', 'is_test' => false, 'placed_at' => now(), 'commercial_model' => 'monthly_subscription', 'created_at' => now(), 'updated_at' => now()]], ['id'], ['commercial_model']), 'upsert of a pin');

        $this->assertSame('payg', DB::table('restaurant_orders')->where('id', $pinned->id)->value('commercial_model'));
        $this->assertNull(DB::table('restaurant_orders')->where('id', $unpinned->id)->value('commercial_model'));
    }

    public function test_every_other_order_column_stays_writable_and_a_same_value_write_is_harmless(): void
    {
        $b = $this->makeBusiness();
        $this->markPrepaid($b);
        $order = $this->makeOrder($b);

        RestaurantOrder::query()->whereKey($order->id)->update(['status' => 'completed', 'completed_at' => now()]);
        DB::table('restaurant_orders')->where('id', $order->id)->update(['notes' => 'x', 'commercial_model' => 'payg']);
        $order->fresh()->update(['status' => 'cancelled']);

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('payg', $order->fresh()->commercial_model);
    }

    public function test_the_model_history_is_append_only_on_every_write_path(): void
    {
        $b = $this->makeBusiness();
        $row = $this->addHistory($b, 1, 'monthly_subscription', now()->subDay());

        $this->refused(fn () => BusinessCommercialModel::query()->whereKey($row->id)->update(['model' => 'payg']), 'bulk Eloquent update of history');
        $this->refused(fn () => DB::table('business_commercial_models')->where('id', $row->id)->update(['effective_from' => now()->subYear()]), 'query-builder update of history');
        $this->refused(fn () => DB::table('business_commercial_models')->where('id', $row->id)->delete(), 'query-builder delete of history');
        $this->refused(fn () => DB::delete('delete from business_commercial_models where business_id = ?', [$b->id]), 'raw delete of history');
        $this->refused(fn () => BusinessCommercialModel::query()->where('business_id', $b->id)->delete(), 'bulk Eloquent delete of history');

        // Appending is still allowed.
        $this->addHistory($b, 2, 'payg', now());
        $this->assertSame(2, DB::table('business_commercial_models')->where('business_id', $b->id)->count());
        $this->assertSame('monthly_subscription', DB::table('business_commercial_models')->where('id', $row->id)->value('model'));
    }
}
