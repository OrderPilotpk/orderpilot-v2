<?php

namespace Tests\Feature\MonthlyPhase3\Reversal;

use App\Domain\CommercialBilling\Subscriptions\Payments\CollectedPayments;
use App\Models\SubscriptionPayment;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/** The single definition of collected subscription money: verified AND not reversed; nothing else is ever revenue. */
class CollectedPaymentsTest extends TestCase
{
    use RefreshDatabase;
    use ReversalHarness;

    protected function tearDown(): void
    {
        $this->tearDownScenario();
        parent::tearDown();
    }

    public function test_only_verified_unreversed_payments_are_collected_through_every_state_of_the_matrix(): void
    {
        $this->bootScenario();
        $i1 = $this->issue();
        $p1 = $this->pay($i1);
        $this->assertSame(0, $this->collected(), 'pending is a claim, not revenue');

        $this->verifyPayment($p1);
        $this->assertSame(500000, $this->collected());
        $this->assertSame(500000, CollectedPayments::totalForInvoice((string) $i1->id));
        $this->assertSame([(string) $p1->id], SubscriptionPayment::query()->collected()->pluck('id')->map(fn ($i) => (string) $i)->all(), 'the model scope is the same definition');

        $i2 = $this->issue('2026-03-29 09:00:00');
        $p2 = $this->pay($i2, 'TRX-COLLECTED-2');
        $this->assertSame(500000, $this->collected());
        $this->verifyPayment($p2, '2026-03-30 09:00:00');
        $this->assertSame(1000000, $this->collected());

        $this->reversePayment($p1, '2026-03-31 09:00:00');
        $this->assertSame(500000, $this->collected(), 'a reversed payment is removed, never netted or double counted');
        $this->assertSame(0, CollectedPayments::totalForInvoice((string) $i1->id), 'the reopened invoice has no collected money behind it');
        $this->assertSame(500000, CollectedPayments::totalForInvoice((string) $i2->id));
        $this->assertTrue(CollectedPayments::isCollected($p2->refresh()));
        $this->assertFalse(CollectedPayments::isCollected($p1->refresh()));

        // Windows are half-open on the verification instant and a reversal removes the money from the window it was counted in.
        $business = (string) $this->business->id;
        $this->assertSame(0, CollectedPayments::totalMinor($business, CarbonImmutable::parse('2026-03-01 00:00:00', 'UTC'), CarbonImmutable::parse('2026-03-30 09:00:00', 'UTC')));
        $this->assertSame(500000, CollectedPayments::totalMinor($business, CarbonImmutable::parse('2026-03-30 09:00:00', 'UTC'), CarbonImmutable::parse('2026-03-30 09:00:01', 'UTC')));
        $this->assertSame(0, CollectedPayments::totalMinor((string) \Illuminate\Support\Str::uuid()), 'another restaurant: nothing');

        // A payment turned into an exception (rejected by the system) is not collected either.
        $this->reversePayment($p2, '2026-04-01 09:00:00');
        $this->assertSame(0, $this->collected());
        $this->assertLedger();
    }

    public function test_no_other_code_aggregates_subscription_payments(): void
    {
        // The check is per file, so a file that merely mentions subscription payments AND aggregates something else is listed here with the
        // reason. Each entry was reviewed: none of them sums, averages or groups subscription payment amounts.
        $reviewedNotRevenue = [
            'Domain/Business/TenantRetentionService.php' => 'counts retained rows per table; DB::raw is an anonymised phone expression',
            'CommercialBilling/Transitions/ModelTransitionReadinessService.php' => 'sums WALLET reserved funds; DB::raw(1) is an EXISTS constant; payments are only existence-checked',
        ];
        $offenders = [];
        foreach ((new Finder)->files()->in(base_path('app'))->name('*.php') as $file) {
            $path = str_replace('\\', '/', $file->getRealPath());
            if (str_ends_with($path, 'Subscriptions/Payments/CollectedPayments.php')) {
                continue;
            }
            foreach (array_keys($reviewedNotRevenue) as $reviewed) {
                if (str_ends_with($path, $reviewed)) {
                    continue 2;
                }
            }
            $code = $file->getContents();
            $touchesPayments = str_contains($code, 'SubscriptionPayment') || str_contains($code, 'subscription_payments');
            if ($touchesPayments && preg_match('/->(sum|avg|average)\(|selectRaw\(|DB::raw\(/i', $code)) {
                $offenders[] = $path;
            }
        }
        $this->assertSame([], $offenders, 'Revenue from subscription payments must come from CollectedPayments (verified and not reversed). Offenders: '.implode(', ', $offenders));
    }
}
