<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\User;
use App\Models\WalletTopUp;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Finance Overview `prepaid_wallet`: read-only, ledger-derived, separate from the weekly statement figures. */
class SuperAdminPrepaidWalletOverviewTest extends TestCase
{
    use RefreshDatabase;

    private const OCT = '?period_start=2026-10-01T00:00:00Z&period_end=2026-11-01T00:00:00Z';

    private const NOV = '?period_start=2026-11-01T00:00:00Z&period_end=2026-12-01T00:00:00Z';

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

    public function test_no_wallet_activity_returns_zeros(): void
    {
        $wallet = $this->prepaid(self::OCT);

        foreach (['net_topups_received', 'net_commissions_collected', 'current_balance', 'current_reserved', 'current_available'] as $key) {
            $this->assertSame(0, $wallet[$key]['minor'], $key);
            $this->assertSame('Rs. 0.00', $wallet[$key]['formatted'], $key);
        }
        $this->assertSame(0, $wallet['wallet_count']);
    }

    public function test_only_verified_ledger_credits_count_as_received_not_pending_or_rejected_claims(): void
    {
        $biz = $this->business('a');
        $this->at('2026-10-05 10:00:00', fn () => $this->wallet->creditVerifiedTopUp($biz->id, $this->topUp($biz, 100_000)));
        // Claims that never reached the ledger, even with proof uploaded.
        $this->topUp($biz, 70_000, ['status' => WalletTopUp::STATUS_PENDING, 'verified_at' => null, 'verified_by_type' => null, 'verified_by_id' => null]);
        $this->topUp($biz, 90_000, ['status' => WalletTopUp::STATUS_REJECTED]);

        $this->assertSame(100_000, $this->prepaid(self::OCT)['net_topups_received']['minor']);
        $this->assertSame(100_000, $this->prepaid(self::OCT)['current_balance']['minor']);
    }

    public function test_reversed_top_up_reduces_net_receipts_in_the_period_the_reversal_was_posted(): void
    {
        $biz = $this->business('a');
        $topUp = $this->topUp($biz, 100_000);
        $this->at('2026-10-20 09:00:00', fn () => $this->wallet->creditVerifiedTopUp($biz->id, $topUp));
        $this->at('2026-11-03 09:00:00', fn () => $this->wallet->reverseTopUpCredit($biz->id, $topUp, 'bank recall', (string) $this->admin->id));

        // October still shows the credit; the reversal belongs to November and is shown negative, never clamped to zero.
        $this->assertSame(100_000, $this->prepaid(self::OCT)['net_topups_received']['minor']);
        $nov = $this->prepaid(self::NOV);
        $this->assertSame(-100_000, $nov['net_topups_received']['minor']);
        $this->assertSame('-Rs. 1000.00', $nov['net_topups_received']['formatted']);
        // The wallet snapshot reflects both postings and ignores the selected period.
        $this->assertSame(0, $nov['current_balance']['minor']);
        $this->assertSame(0, $this->prepaid(self::OCT)['current_balance']['minor']);

        // A window containing both postings nets to zero.
        $both = $this->prepaid('?period_start=2026-10-01T00:00:00Z&period_end=2026-12-01T00:00:00Z');
        $this->assertSame(0, $both['net_topups_received']['minor']);
    }

    public function test_completed_order_wallet_debit_is_collected_commission_and_reservations_are_not_revenue(): void
    {
        $biz = $this->business('a');
        $this->at('2026-10-02 08:00:00', fn () => $this->wallet->creditVerifiedTopUp($biz->id, $this->topUp($biz, 100_000)));
        $this->at('2026-10-06 12:00:00', function () use ($biz) {
            $this->wallet->reserve($biz->id, 5_000, WalletService::SOURCE_ORDER, 'order-1', 'res-1');
            $this->wallet->settle($biz->id, WalletService::SOURCE_ORDER, 'order-1', 3_000, 'set-1');
            $this->wallet->reserve($biz->id, 4_000, WalletService::SOURCE_ORDER, 'order-2', 'res-2');   // still held
            $this->wallet->reserve($biz->id, 2_000, WalletService::SOURCE_ORDER, 'order-3', 'res-3');
            $this->wallet->resize($biz->id, WalletService::SOURCE_ORDER, 'order-3', 2_500, 'adj-3');   // adjustment
            $this->wallet->release($biz->id, WalletService::SOURCE_ORDER, 'order-3', 'rel-3');         // release
        });

        $wallet = $this->prepaid(self::OCT);
        $this->assertSame(3_000, $wallet['net_commissions_collected']['minor']);
        $this->assertSame(100_000, $wallet['net_topups_received']['minor']);
        $this->assertSame(97_000, $wallet['current_balance']['minor']);
        $this->assertSame(4_000, $wallet['current_reserved']['minor']);
        $this->assertSame(93_000, $wallet['current_available']['minor']);
    }

    public function test_reversed_commission_debit_reduces_net_collected_and_can_be_negative_in_a_later_period(): void
    {
        $biz = $this->business('a');
        $this->at('2026-10-02 08:00:00', fn () => $this->wallet->creditVerifiedTopUp($biz->id, $this->topUp($biz, 100_000)));
        $debit = null;
        $this->at('2026-10-10 12:00:00', function () use ($biz, &$debit) {
            $this->wallet->reserve($biz->id, 3_000, WalletService::SOURCE_ORDER, 'order-1', 'res-1');
            $debit = $this->wallet->settle($biz->id, WalletService::SOURCE_ORDER, 'order-1', 3_000, 'set-1')['transaction'];
        });
        $this->at('2026-11-02 12:00:00', fn () => $this->wallet->reverse($biz->id, (string) $debit->id, 'refunded order', 'rev-1', 'user', (string) $this->admin->id));

        $this->assertSame(3_000, $this->prepaid(self::OCT)['net_commissions_collected']['minor']);
        $this->assertSame(-3_000, $this->prepaid(self::NOV)['net_commissions_collected']['minor']);
        // A commission reversal must not leak into top-up receipts.
        $this->assertSame(0, $this->prepaid(self::NOV)['net_topups_received']['minor']);
        $this->assertSame(100_000, $this->prepaid(self::NOV)['current_balance']['minor']);
    }

    public function test_period_boundaries_are_start_inclusive_end_exclusive_in_utc(): void
    {
        $biz = $this->business('a');
        $this->at('2026-10-01 00:00:00', fn () => $this->wallet->creditVerifiedTopUp($biz->id, $this->topUp($biz, 10_000)));       // in Oct
        $this->at('2026-09-30 23:59:59', fn () => $this->wallet->creditVerifiedTopUp($biz->id, $this->topUp($biz, 20_000)));       // before Oct
        $this->at('2026-11-01 00:00:00', fn () => $this->wallet->creditVerifiedTopUp($biz->id, $this->topUp($biz, 40_000)));       // in Nov, not Oct

        $this->assertSame(10_000, $this->prepaid(self::OCT)['net_topups_received']['minor']);
        $this->assertSame(40_000, $this->prepaid(self::NOV)['net_topups_received']['minor']);
        // Balance is a current snapshot: identical for any selected period.
        $this->assertSame(70_000, $this->prepaid(self::OCT)['current_balance']['minor']);
        $this->assertSame(70_000, $this->prepaid(self::NOV)['current_balance']['minor']);
    }

    public function test_multiple_restaurants_are_aggregated_including_a_negative_wallet(): void
    {
        $a = $this->business('a');
        $b = $this->business('b');
        $c = $this->business('c');
        $this->at('2026-10-04 10:00:00', function () use ($a, $b, $c) {
            $this->wallet->creditVerifiedTopUp($a->id, $this->topUp($a, 100_000));
            $this->wallet->creditVerifiedTopUp($b->id, $this->topUp($b, 60_000));
            $this->wallet->reserve($a->id, 5_000, WalletService::SOURCE_ORDER, 'a-1', 'a-res-1');
            $this->wallet->settle($a->id, WalletService::SOURCE_ORDER, 'a-1', 2_000, 'a-set-1');
            $this->wallet->reserve($b->id, 8_000, WalletService::SOURCE_ORDER, 'b-1', 'b-res-1');
            $this->wallet->settle($b->id, WalletService::SOURCE_ORDER, 'b-1', 8_000, 'b-set-1');
        });
        // Restaurant c: topped up, then the credit was reversed after funds were spent elsewhere -> negative wallet.
        $cTopUp = $this->topUp($c, 10_000);
        $this->at('2026-10-05 10:00:00', function () use ($c, $cTopUp) {
            $this->wallet->creditVerifiedTopUp($c->id, $cTopUp);
            $this->wallet->reserve($c->id, 4_000, WalletService::SOURCE_ORDER, 'c-1', 'c-res-1');
        });
        $this->at('2026-10-06 10:00:00', fn () => $this->wallet->reverseTopUpCredit($c->id, $cTopUp, 'bank recall'));

        $wallet = $this->prepaid(self::OCT);
        $this->assertSame(100_000 + 60_000 + 10_000 - 10_000, $wallet['net_topups_received']['minor']);
        $this->assertSame(2_000 + 8_000, $wallet['net_commissions_collected']['minor']);
        // balances: a 98_000, b 52_000, c 0 ; reserved: a 0, b 0, c 4_000
        $this->assertSame(150_000, $wallet['current_balance']['minor']);
        $this->assertSame(4_000, $wallet['current_reserved']['minor']);
        $this->assertSame(146_000, $wallet['current_available']['minor']);
        $this->assertSame(3, $wallet['wallet_count']);
    }

    public function test_legacy_weekly_metrics_are_unchanged_by_wallet_activity(): void
    {
        $biz = $this->business('a');
        BusinessBillingStatement::create([
            'business_id' => $biz->id, 'statement_number' => 'ST-OCT-1', 'period_start' => Carbon::parse('2026-10-01', 'UTC'),
            'period_end' => Carbon::parse('2026-10-08', 'UTC'), 'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'partially_paid', 'billable_orders' => 4, 'gross_fee_minor' => 5_000, 'adjustments_minor' => 0,
            'final_payable_minor' => 5_000, 'settled_minor' => 2_000, 'outstanding_minor' => 3_000, 'currency' => 'PKR',
            'finalized_at' => Carbon::parse('2026-10-08', 'UTC'), 'due_at' => Carbon::parse('2026-12-01', 'UTC'),
        ]);

        $before = $this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/overview'.self::OCT)->assertOk()->json('data');

        $this->at('2026-10-09 10:00:00', function () use ($biz) {
            $this->wallet->creditVerifiedTopUp($biz->id, $this->topUp($biz, 99_000));
            $this->wallet->reserve($biz->id, 1_000, WalletService::SOURCE_ORDER, 'o-1', 'res-1');
            $this->wallet->settle($biz->id, WalletService::SOURCE_ORDER, 'o-1', 1_000, 'set-1');
        });

        $after = $this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/overview'.self::OCT)->assertOk()->json('data');

        $this->assertSame(2_000, $after['collected']['minor']);
        $this->assertSame(5_000, $after['net_revenue']['minor']);
        $this->assertSame(5_000, $after['gross_revenue']['minor']);
        $this->assertSame(3_000, $after['receivables']['amount_due']['minor']);
        $legacy = fn (array $d) => array_diff_key($d, ['prepaid_wallet' => true]);
        $this->assertSame($legacy($before), $legacy($after));
        $this->assertArrayHasKey('prepaid_wallet', $after);
    }

    public function test_financial_summary_is_superadmin_only(): void
    {
        $this->business('a');

        $this->getJson('/api/v1/superadmin/commercial-billing/overview')->assertUnauthorized();
        $this->actingAs($this->owner)->getJson('/api/v1/superadmin/commercial-billing/overview')->assertForbidden();
        $this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/overview')->assertOk()->assertJsonStructure([
            'data' => ['prepaid_wallet' => ['net_topups_received', 'net_commissions_collected', 'current_balance', 'current_reserved', 'current_available', 'wallet_count']],
        ]);
    }

    // ----------------------------------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function prepaid(string $query): array
    {
        return $this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/overview'.$query)->assertOk()->json('data.prepaid_wallet');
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
