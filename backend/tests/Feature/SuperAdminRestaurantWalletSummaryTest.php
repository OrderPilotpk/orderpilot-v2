<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessBillingMode;
use App\Models\BusinessBillingStatement;
use App\Models\User;
use App\Models\WalletTopUp;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GET superadmin/commercial-billing/businesses/{business}/wallet/summary: one restaurant's net verified top-ups and net
 * PAYG commissions for a UTC [start,end) period, with the same ledger rules as the platform Finance Overview.
 */
class SuperAdminRestaurantWalletSummaryTest extends TestCase
{
    use RefreshDatabase;

    private const OCT = ['period_start' => '2026-10-01T00:00:00Z', 'period_end' => '2026-11-01T00:00:00Z'];

    private const NOV = ['period_start' => '2026-11-01T00:00:00Z', 'period_end' => '2026-12-01T00:00:00Z'];

    private WalletService $wallet;

    private User $admin;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->wallet = app(WalletService::class);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
        $this->owner = User::factory()->create(['is_superadmin' => false]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_exact_totals_are_per_restaurant_and_add_up_to_the_platform_summary(): void
    {
        $a = $this->business('a');
        $b = $this->business('b');
        $this->at('2026-10-02 08:00:00', function () use ($a, $b) {
            $this->wallet->creditVerifiedTopUp($a->id, $this->topUp($a, 100_000));
            $this->wallet->creditVerifiedTopUp($b->id, $this->topUp($b, 500_000));
        });
        // Claims that never reached the ledger are never funds received.
        $this->topUp($a, 70_000, ['status' => WalletTopUp::STATUS_PENDING, 'verified_at' => null, 'verified_by_type' => null, 'verified_by_id' => null]);
        $this->topUp($a, 90_000, ['status' => WalletTopUp::STATUS_REJECTED]);
        $this->at('2026-10-06 12:00:00', function () use ($a, $b) {
            $this->wallet->reserve($a->id, 5_000, WalletService::SOURCE_ORDER, 'a-order-1', 'a-res-1');
            $this->wallet->settle($a->id, WalletService::SOURCE_ORDER, 'a-order-1', 3_000, 'a-set-1');
            $this->wallet->reserve($a->id, 4_000, WalletService::SOURCE_ORDER, 'a-order-2', 'a-res-2');   // still held
            $this->wallet->reserve($a->id, 2_000, WalletService::SOURCE_ORDER, 'a-order-3', 'a-res-3');
            $this->wallet->release($a->id, WalletService::SOURCE_ORDER, 'a-order-3', 'a-rel-3');         // released
            $this->wallet->reserve($b->id, 9_000, WalletService::SOURCE_ORDER, 'b-order-1', 'b-res-1');
            $debit = $this->wallet->settle($b->id, WalletService::SOURCE_ORDER, 'b-order-1', 9_000, 'b-set-1')['transaction'];
            $this->wallet->reverse($b->id, (string) $debit->id, 'refunded', 'b-rev-1', 'user', (string) $this->admin->id);
        });

        $summaryA = $this->summary($a, self::OCT);
        $this->assertSame(100_000, $summaryA['net_topups_received']['minor']);
        $this->assertSame('Rs. 1000.00', $summaryA['net_topups_received']['formatted']);
        $this->assertSame(3_000, $summaryA['net_commissions_collected']['minor']);
        $this->assertSame('PKR', $summaryA['currency']);
        $this->assertSame((string) $a->id, $summaryA['business_id']);
        $this->assertSame(['start' => '2026-10-01T00:00:00+00:00', 'end' => '2026-11-01T00:00:00+00:00', 'semantics' => '[start,end)'], $summaryA['period']);

        // B's reversal belongs to B only; A is never affected by another restaurant's ledger.
        $summaryB = $this->summary($b, self::OCT);
        $this->assertSame([500_000, 0], [$summaryB['net_topups_received']['minor'], $summaryB['net_commissions_collected']['minor']]);

        $platform = $this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/overview?'.http_build_query(self::OCT))->assertOk()->json('data.prepaid_wallet');
        $this->assertSame(600_000, $platform['net_topups_received']['minor']);
        $this->assertSame(3_000, $platform['net_commissions_collected']['minor']);

        // Only the two summary figures are returned: no live balance or weekly figures to be mixed in.
        $this->assertSame(['business_id', 'period', 'currency', 'net_topups_received', 'net_commissions_collected'], array_keys($summaryA));
    }

    public function test_reversals_count_in_the_period_they_were_posted_and_can_make_a_period_negative(): void
    {
        $biz = $this->business('a');
        $topUp = $this->topUp($biz, 100_000);
        $debit = null;
        $this->at('2026-10-20 09:00:00', function () use ($biz, $topUp, &$debit) {
            $this->wallet->creditVerifiedTopUp($biz->id, $topUp);
            $this->wallet->reserve($biz->id, 3_000, WalletService::SOURCE_ORDER, 'order-1', 'res-1');
            $debit = $this->wallet->settle($biz->id, WalletService::SOURCE_ORDER, 'order-1', 3_000, 'set-1')['transaction'];
        });
        $this->at('2026-11-03 09:00:00', function () use ($biz, $topUp, $debit) {
            $this->wallet->reverse($biz->id, (string) $debit->id, 'refunded order', 'rev-1', 'user', (string) $this->admin->id);
            $this->wallet->reverseTopUpCredit($biz->id, $topUp->fresh(), 'bank recall', (string) $this->admin->id);
        });

        $oct = $this->summary($biz, self::OCT);
        $this->assertSame([100_000, 3_000], [$oct['net_topups_received']['minor'], $oct['net_commissions_collected']['minor']]);
        $nov = $this->summary($biz, self::NOV);
        $this->assertSame([-100_000, -3_000], [$nov['net_topups_received']['minor'], $nov['net_commissions_collected']['minor']]);
        $this->assertSame('-Rs. 1000.00', $nov['net_topups_received']['formatted']);
    }

    public function test_period_boundaries_are_start_inclusive_end_exclusive_in_utc(): void
    {
        $biz = $this->business('a');
        $this->at('2026-09-30 23:59:59', fn () => $this->wallet->creditVerifiedTopUp($biz->id, $this->topUp($biz, 20_000)));   // before Oct
        $this->at('2026-10-01 00:00:00', fn () => $this->wallet->creditVerifiedTopUp($biz->id, $this->topUp($biz, 10_000)));   // first instant of Oct
        $this->at('2026-10-31 23:59:59', fn () => $this->wallet->creditVerifiedTopUp($biz->id, $this->topUp($biz, 5_000)));    // last second of Oct
        $this->at('2026-11-01 00:00:00', fn () => $this->wallet->creditVerifiedTopUp($biz->id, $this->topUp($biz, 40_000)));   // Nov, not Oct

        $this->assertSame(15_000, $this->summary($biz, self::OCT)['net_topups_received']['minor']);
        $this->assertSame(40_000, $this->summary($biz, self::NOV)['net_topups_received']['minor']);
        // An explicit offset is converted to UTC: 2026-10-01T05:00+05:00 is 00:00Z.
        $this->assertSame(15_000, $this->summary($biz, ['period_start' => '2026-10-01T05:00:00+05:00', 'period_end' => '2026-11-01T05:00:00+05:00'])['net_topups_received']['minor']);
    }

    public function test_without_a_period_it_reports_the_current_utc_month(): void
    {
        $biz = $this->business('a');
        $this->at('2026-10-30 10:00:00', fn () => $this->wallet->creditVerifiedTopUp($biz->id, $this->topUp($biz, 11_000)));
        $this->at('2026-11-02 10:00:00', fn () => $this->wallet->creditVerifiedTopUp($biz->id, $this->topUp($biz, 22_000)));

        Carbon::setTestNow(Carbon::parse('2026-11-15 12:00:00', 'UTC'));
        $summary = $this->summary($biz);
        $this->assertSame(['start' => '2026-11-01T00:00:00+00:00', 'end' => '2026-12-01T00:00:00+00:00', 'semantics' => '[start,end)'], $summary['period']);
        $this->assertSame(22_000, $summary['net_topups_received']['minor']);
    }

    public function test_a_switched_restaurant_keeps_weekly_history_out_of_wallet_figures(): void
    {
        $biz = $this->business('a');
        // Weekly history from before the switch: a bill with a collection. It is never wallet money.
        BusinessBillingStatement::create([
            'business_id' => $biz->id, 'statement_number' => 'ST-OCT-1', 'period_start' => Carbon::parse('2026-10-01', 'UTC'),
            'period_end' => Carbon::parse('2026-10-08', 'UTC'), 'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'paid', 'billable_orders' => 4, 'gross_fee_minor' => 5_000, 'adjustments_minor' => 0,
            'final_payable_minor' => 5_000, 'settled_minor' => 5_000, 'outstanding_minor' => 0, 'currency' => 'PKR',
            'finalized_at' => Carbon::parse('2026-10-08', 'UTC'), 'due_at' => Carbon::parse('2026-10-15', 'UTC'),
        ]);
        $this->at('2026-11-01 00:00:00', fn () => BusinessBillingMode::query()->create([
            'business_id' => $biz->id, 'mode' => BusinessBillingMode::MODE_PREPAID, 'source' => BusinessBillingMode::SOURCE_SWITCHED,
            'effective_from' => now(), 'set_by_id' => (string) $this->admin->id, 'reason' => 'Weekly bills settled',
        ]));
        $this->at('2026-11-04 10:00:00', function () use ($biz) {
            $this->wallet->creditVerifiedTopUp($biz->id, $this->topUp($biz, 60_000));
            $this->wallet->reserve($biz->id, 2_000, WalletService::SOURCE_ORDER, 'order-1', 'res-1');
            $this->wallet->settle($biz->id, WalletService::SOURCE_ORDER, 'order-1', 2_000, 'set-1');
        });

        $oct = $this->summary($biz, self::OCT);
        $this->assertSame([0, 0], [$oct['net_topups_received']['minor'], $oct['net_commissions_collected']['minor']]);
        $nov = $this->summary($biz, self::NOV);
        $this->assertSame([60_000, 2_000], [$nov['net_topups_received']['minor'], $nov['net_commissions_collected']['minor']]);
        // The weekly history itself is untouched and still readable.
        $this->assertSame(5_000, (int) BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $biz->id)->value('settled_minor'));
    }

    public function test_a_restaurant_with_no_wallet_activity_gets_zeros(): void
    {
        $summary = $this->summary($this->business('a'), self::OCT);
        $this->assertSame([0, 0], [$summary['net_topups_received']['minor'], $summary['net_commissions_collected']['minor']]);
        $this->assertSame('Rs. 0.00', $summary['net_commissions_collected']['formatted']);
    }

    public function test_it_is_superadmin_only_and_validates_the_period(): void
    {
        $biz = $this->business('a');
        $url = '/api/v1/superadmin/commercial-billing/businesses/'.$biz->id.'/wallet/summary';

        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($this->owner)->getJson($url)->assertForbidden();
        $this->actingAs($this->admin)->getJson($url.'?period_start=2026-11-01T00:00:00Z&period_end=2026-10-01T00:00:00Z')->assertUnprocessable();
        $this->actingAs($this->admin)->getJson($url.'?period_start=not-a-date')->assertUnprocessable();
        $this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/businesses/00000000-0000-0000-0000-000000000000/wallet/summary')->assertNotFound();
    }

    // ----------------------------------------------------------------------------------------------------------------

    /** @param array<string, string> $period @return array<string, mixed> */
    private function summary(Business $business, array $period = []): array
    {
        $query = $period ? '?'.http_build_query($period) : '';

        return $this->actingAs($this->admin)
            ->getJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/wallet/summary'.$query)
            ->assertOk()->json('data');
    }

    private function at(string $utc, callable $callback): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
        try {
            $callback();
        } finally {
            Carbon::setTestNow();
        }
    }

    private function business(string $suffix): Business
    {
        return Business::create([
            'name' => 'Wallet '.$suffix.' '.uniqid(), 'slug' => 'wallet-'.$suffix.'-'.uniqid(), 'type' => 'restaurant',
            'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved',
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function topUp(Business $business, int $amountMinor, array $overrides = []): WalletTopUp
    {
        $unique = uniqid('', true);

        return WalletTopUp::withoutGlobalScopes()->create(array_merge([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer',
            'reference' => 'ref-'.$unique, 'reference_key' => 'bank_transfer:REF'.strtoupper($unique), 'status' => WalletTopUp::STATUS_VERIFIED,
            'idempotency_key' => 'topup-'.$unique, 'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'proofs/'.$unique.'.png',
            'proof_mime_type' => 'image/png', 'proof_size_bytes' => 10, 'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique),
            'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $this->owner->id,
            'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $this->admin->id,
        ], $overrides));
    }
}
