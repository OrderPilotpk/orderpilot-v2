<?php

namespace Tests\Feature\MonthlyPhase1;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\OrderCommercialModelResolver;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessBillingStatementItem;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** An order belongs to the model it was created under, forever, and unsafe data is never charged. */
class OrderCommercialModelTest extends TestCase
{
    use MonthlyFixtures, RefreshDatabase;

    private OrderCommercialModelResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00'));
        $this->resolver = app(OrderCommercialModelResolver::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_every_new_order_is_pinned_to_the_model_in_force_at_creation(): void
    {
        $weekly = $this->makeBusiness();
        $payg = $this->makeBusiness();
        $this->markPrepaid($payg);
        $monthly = $this->makeBusiness();
        $this->addHistory($monthly, 1, 'monthly_subscription', now()->subDay());

        $this->assertSame('legacy_weekly', $this->makeOrder($weekly)->commercial_model);
        $this->assertSame('payg', $this->makeOrder($payg)->commercial_model);
        $this->assertSame('monthly_subscription', $this->makeOrder($monthly)->commercial_model);
        $this->assertDatabaseHas('restaurant_orders', ['business_id' => $monthly->id, 'commercial_model' => 'monthly_subscription']);
    }

    public function test_a_later_switch_never_changes_an_existing_order(): void
    {
        $b = $this->makeBusiness();
        $this->markPrepaid($b);
        $before = $this->makeOrder($b);
        Carbon::setTestNow(now()->addDay());
        $this->addHistory($b, 1, 'monthly_subscription', now());
        $after = $this->makeOrder($b);

        $this->assertSame('payg', $before->fresh()->commercial_model);
        $this->assertSame('monthly_subscription', $after->commercial_model);
        $this->assertSame('payg', $this->resolver->modelFor($before->fresh()));
        $this->assertSame('monthly_subscription', $this->resolver->modelFor($after->fresh()));
    }

    public function test_the_pin_cannot_be_rewritten(): void
    {
        $b = $this->makeBusiness();
        $order = $this->makeOrder($b);

        $this->expectException(CommercialAccountingException::class);
        $this->expectExceptionMessage('ORDER_COMMERCIAL_MODEL_IMMUTABLE');
        $order->update(['commercial_model' => 'monthly_subscription']);
    }

    public function test_an_unresolvable_restaurant_leaves_the_pin_empty_and_the_order_is_never_treated(): void
    {
        $b = $this->makeBusiness();
        $this->markPrepaid($b);
        $this->addCorruptHistory($b, 1, 'bogus', now()->subDay());
        $order = $this->makeOrder($b);

        $this->assertNull($order->fresh()->commercial_model);
        $this->assertNull($this->resolver->modelFor($order->fresh()));
        $this->assertSame(OrderCommercialModelResolver::BASIS_UNRESOLVABLE, $this->resolver->resolve($order->fresh())['basis']);
    }

    public function test_an_old_unpinned_order_is_decided_by_the_model_in_force_when_it_was_created(): void
    {
        $b = $this->makeBusiness();
        $this->markPrepaid($b, now()->subDays(10));
        $old = $this->makeUnpinnedOrder($b, [], now()->subDays(20));
        $newer = $this->makeUnpinnedOrder($b, [], now()->subDays(2));

        $this->assertSame(['legacy_weekly', 'history'], $this->pair($old->fresh()));
        $this->assertSame(['payg', 'history'], $this->pair($newer->fresh()));
    }

    public function test_an_old_unpinned_order_with_wallet_records_is_payg_whatever_the_history_says(): void
    {
        $b = $this->makeBusiness();
        $order = $this->unpinned($b);
        $this->addHistory($b, 1, 'monthly_subscription', now()->subDays(30));
        $this->reservation($b, $order);

        // The history says monthly, but the order's own money records say wallet: records win and nothing contradicts here.
        $this->assertSame(['payg', 'evidence'], $this->pair($order->fresh()));
    }

    public function test_an_old_unpinned_order_on_a_weekly_statement_is_weekly(): void
    {
        $b = $this->makeBusiness();
        $this->markPrepaid($b, now()->subDays(1));
        $order = $this->unpinned($b);
        $entry = $this->entry($b, $order, 'charged', null);
        $this->statementItem($b, $order, $entry);

        $this->assertSame(['legacy_weekly', 'evidence'], $this->pair($order->fresh()));
    }

    public function test_every_kind_of_contradiction_makes_the_order_ambiguous_and_untreated(): void
    {
        $b = $this->makeBusiness();

        // 1. a wallet reservation AND a statement item
        $o1 = $this->unpinned($b);
        $this->reservation($b, $o1);
        $this->statementItem($b, $o1, $this->entry($b, $o1, 'charged', null));
        // 2. a wallet-collection exclusion AND a statement item cannot share one entry, so use a reservation with a monthly exclusion
        $o2 = $this->unpinned($b);
        $this->reservation($b, $o2);
        $this->entry($b, $o2, 'excluded', 'subscription_billing');
        // 3. a pin that disagrees with the order's own wallet records
        $o3 = $this->makeOrder($b, ['commercial_model' => 'monthly_subscription']);
        $this->reservation($b, $o3);
        // 4. a pin that disagrees with a statement item
        $o4 = $this->makeOrder($b, ['commercial_model' => 'payg']);
        $this->statementItem($b, $o4, $this->entry($b, $o4, 'charged', null));
        // 5. a wallet transaction AND a statement item
        $o5 = $this->unpinned($b);
        $this->walletTransaction($b, $o5);
        $this->statementItem($b, $o5, $this->entry($b, $o5, 'charged', null));
        // 6. an exclusion that proves wallet collection on a monthly-pinned order
        $o6 = $this->makeOrder($b, ['commercial_model' => 'monthly_subscription']);
        $this->entry($b, $o6, 'excluded', 'prepaid_source_free');

        foreach ([$o1, $o2, $o3, $o4, $o5, $o6] as $i => $order) {
            $result = $this->resolver->resolve($order->fresh());
            $this->assertNull($result['model'], 'case '.($i + 1).' must have no model');
            $this->assertSame(OrderCommercialModelResolver::BASIS_AMBIGUOUS, $result['basis'], 'case '.($i + 1));
        }
    }

    public function test_an_unknown_pin_is_unresolvable(): void
    {
        $b = $this->makeBusiness();
        $order = $this->makeUnpinnedOrder($b, ['commercial_model' => 'bogus']);

        $this->assertSame(OrderCommercialModelResolver::BASIS_UNRESOLVABLE, $this->resolver->resolve($order->fresh())['basis']);
        $this->assertNull($this->resolver->modelFor($order->fresh()));
    }

    public function test_a_monthly_order_is_recorded_excluded_and_never_held_charged_or_put_on_a_statement(): void
    {
        $b = $this->makeBusiness();
        $this->addHistory($b, 1, 'monthly_subscription', now()->subDay());
        $order = $this->makeOrder($b, ['status' => 'completed', 'completed_at' => now()]);

        $entry = app(CommercialOrderBillingService::class)->process((string) $order->id);

        $this->assertSame(OrderBillingEntry::STATUS_EXCLUDED, $entry->billing_status);
        $this->assertSame('subscription_billing', $entry->exclusion_reason);
        $this->assertSame(0, (int) $entry->fee_amount_minor);
        $this->assertSame(0, DB::table('wallet_reservations')->count());
        $this->assertSame(0, DB::table('wallet_transactions')->count());
        $this->assertSame(0, DB::table('business_billing_statement_items')->count());
        // Running it again changes nothing.
        $this->assertSame($entry->id, app(CommercialOrderBillingService::class)->process((string) $order->id)->id);
        $this->assertSame(1, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());
    }

    public function test_an_ambiguous_order_is_never_billed(): void
    {
        $b = $this->makeBusiness();
        $this->markPrepaid($b);
        $order = $this->makeOrder($b, ['status' => 'completed', 'completed_at' => now(), 'commercial_model' => 'monthly_subscription']);
        $this->reservation($b, $order);

        $this->assertNull(app(CommercialOrderBillingService::class)->process((string) $order->id));
        $this->assertSame(0, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());
    }

    public function test_the_pin_column_exists_and_the_four_creation_paths_write_it(): void
    {
        $this->assertTrue(Schema::hasColumn('restaurant_orders', 'commercial_model'));
        $root = dirname(__DIR__, 3).'/app';
        foreach (['Domain/Restaurant/Services/RestaurantOrderService.php' => 2, 'Http/Controllers/Api/V1/StorefrontController.php' => 2] as $file => $expected) {
            $source = file_get_contents($root.'/'.$file);
            $this->assertSame($expected, substr_count($source, "'commercial_model'"), "{$file} must pin every order it creates");
            $this->assertSame($expected, substr_count($source, 'RestaurantOrder::create('), "{$file} creates {$expected} orders");
        }
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    /** @return array{0: ?string, 1: string} */
    private function pair(RestaurantOrder $order): array
    {
        $r = $this->resolver->resolve($order);

        return [$r['model'], $r['basis']];
    }

    private function unpinned(Business $b): RestaurantOrder
    {
        return $this->makeUnpinnedOrder($b);
    }
}
