<?php

namespace Tests\Feature\MonthlyPhase1;

use App\Domain\CommercialBilling\OrderCommercialModelResolver;
use App\Models\RestaurantOrder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Historical-order resolution against a POPULATED restaurant: a weekly era, a PAYG activation, a monthly era, orders that pre-date the
 * PAYG row, orders whose own records say otherwise, and every kind of conflicting financial evidence, all in one tenant.
 */
class PopulatedHistoryResolutionTest extends TestCase
{
    use MonthlyFixtures, RefreshDatabase;

    /** @var array<string, RestaurantOrder> */
    private array $orders = [];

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

    private function populate(): void
    {
        $b = $this->makeBusiness();
        $this->markPrepaid($b, now()->subDays(30));                                       // PAYG from day -30
        $this->addHistory($b, 1, 'monthly_subscription', now()->subDays(5));             // monthly from day -5

        // ---- weekly era (created before the PAYG row)
        $this->orders['W1_on_statement'] = $w1 = $this->makeUnpinnedOrder($b, [], now()->subDays(60));
        $this->statementItem($b, $w1, $this->entry($b, $w1, 'charged', null));
        $this->orders['W2_no_records'] = $this->makeUnpinnedOrder($b, [], now()->subDays(45));

        // ---- an order created BEFORE the PAYG row but whose own records are wallet records (e.g. a backdated prepaid row)
        $this->orders['P0_pre_activation_with_hold'] = $p0 = $this->makeUnpinnedOrder($b, [], now()->subDays(31));
        $this->reservation($b, $p0);

        // ---- PAYG era
        $this->orders['P1_hold_released'] = $p1 = $this->makeUnpinnedOrder($b, [], now()->subDays(20));
        $this->reservation($b, $p1);
        $this->orders['P2_free_channel'] = $p2 = $this->makeUnpinnedOrder($b, [], now()->subDays(15));
        $this->entry($b, $p2, 'excluded', 'prepaid_source_free');
        $this->orders['P3_no_records'] = $this->makeUnpinnedOrder($b, [], now()->subDays(10));

        // ---- monthly era
        $this->orders['M1_pinned'] = $this->makeOrder($b);                                // pinned monthly by the model
        $this->orders['M2_unpinned'] = $this->makeUnpinnedOrder($b, [], now()->subDays(2));

        // ---- conflicting evidence
        $this->orders['C1_hold_and_statement'] = $c1 = $this->makeUnpinnedOrder($b, [], now()->subDays(25));
        $this->reservation($b, $c1);
        $this->statementItem($b, $c1, $this->entry($b, $c1, 'charged', null));
        $this->orders['C2_wallet_tx_and_subscription'] = $c2 = $this->makeUnpinnedOrder($b, [], now()->subDays(24));
        $this->walletTransaction($b, $c2);
        $this->entry($b, $c2, 'excluded', 'subscription_billing');
        $this->orders['C3_free_channel_and_statement'] = $c3 = $this->makeUnpinnedOrder($b, [], now()->subDays(23));
        $this->statementItem($b, $c3, $this->entry($b, $c3, 'excluded', 'prepaid_source_free'));
        $this->orders['C4_pin_disagrees_with_hold'] = $c4 = $this->makeOrder($b, ['commercial_model' => 'monthly_subscription']);
        $this->reservation($b, $c4);
        $this->orders['C5_hold_closed_and_subscription'] = $c5 = $this->makeUnpinnedOrder($b, [], now()->subDays(22));
        $this->reservation($b, $c5);
        $this->entry($b, $c5, 'excluded', 'subscription_billing');
    }

    public function test_every_order_of_a_populated_tenant_resolves_as_the_records_say(): void
    {
        $this->populate();
        $resolver = app(OrderCommercialModelResolver::class);

        $expected = [
            'W1_on_statement' => ['legacy_weekly', 'evidence'],
            'W2_no_records' => ['legacy_weekly', 'history'],
            'P0_pre_activation_with_hold' => ['payg', 'evidence'],
            'P1_hold_released' => ['payg', 'evidence'],
            'P2_free_channel' => ['payg', 'evidence'],
            'P3_no_records' => ['payg', 'history'],
            'M1_pinned' => ['monthly_subscription', 'pin'],
            'M2_unpinned' => ['monthly_subscription', 'history'],
            'C1_hold_and_statement' => [null, 'ambiguous'],
            'C2_wallet_tx_and_subscription' => [null, 'ambiguous'],
            'C3_free_channel_and_statement' => [null, 'ambiguous'],
            'C4_pin_disagrees_with_hold' => [null, 'ambiguous'],
            'C5_hold_closed_and_subscription' => [null, 'ambiguous'],
        ];
        foreach ($expected as $name => $want) {
            $r = $resolver->resolve($this->orders[$name]->fresh());
            $this->assertSame($want, [$r['model'], $r['basis']], $name);
        }
    }

    public function test_resolution_does_not_depend_on_the_order_the_evidence_was_written_or_read(): void
    {
        $this->populate();
        $resolver = app(OrderCommercialModelResolver::class);
        $first = [];
        foreach ($this->orders as $name => $o) {
            $first[$name] = $resolver->resolve($o->fresh());
        }
        foreach (array_reverse(array_keys($this->orders)) as $name) {
            $this->assertEquals($first[$name], $resolver->resolve($this->orders[$name]->fresh()), "{$name} must resolve identically on every read");
        }
    }

    public function test_the_audit_names_exactly_the_conflicting_orders_and_changes_nothing(): void
    {
        $this->populate();

        $this->assertSame(1, Artisan::call('orders:audit-commercial-model', ['--show' => 50]));
        $out = Artisan::output();
        foreach (['C1_hold_and_statement', 'C2_wallet_tx_and_subscription', 'C3_free_channel_and_statement', 'C4_pin_disagrees_with_hold', 'C5_hold_closed_and_subscription'] as $name) {
            $this->assertStringContainsString((string) $this->orders[$name]->id, $out, "{$name} must be listed");
        }
        foreach (['W1_on_statement', 'P0_pre_activation_with_hold', 'P3_no_records', 'M2_unpinned'] as $name) {
            $this->assertStringNotContainsString((string) $this->orders[$name]->id, $out, "{$name} is fine and must not be listed");
        }
        $this->assertNull($this->orders['W2_no_records']->fresh()->commercial_model, 'the audit never writes a pin');
    }
}
