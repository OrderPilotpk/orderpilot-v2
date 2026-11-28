<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** SuperAdmin restaurant detail: billing mode, wallet position and ledger. Read-only. */
class SuperAdminRestaurantWalletTest extends TestCase
{
    use RefreshDatabase;

    private WalletService $wallet;

    private User $admin;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.prepaid_enabled' => true]);
        $this->wallet = app(WalletService::class);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
        $this->owner = User::factory()->create(['is_superadmin' => false]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_only_a_superadmin_can_read_wallet_endpoints(): void
    {
        $biz = $this->business('a');
        $urls = array_map(fn ($suffix) => "/api/v1/superadmin/commercial-billing/businesses/{$biz->id}{$suffix}", ['/wallet', '/wallet/transactions']);
        foreach ($urls as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
        foreach ($urls as $url) {
            $this->actingAs($this->owner)->getJson($url)->assertForbidden();
        }
        foreach ($urls as $url) {
            $this->actingAs($this->admin)->getJson($url)->assertOk();
        }
    }

    public function test_prepaid_restaurant_reports_mode_and_zero_wallet(): void
    {
        $biz = $this->business('a', prepaid: true);

        $data = $this->walletGet($biz, '/wallet')->json('data');
        $this->assertSame('prepaid_payg', $data['billing_mode']);
        $this->assertTrue($data['is_prepaid']);
        $this->assertSame(['currency' => 'PKR', 'balance_minor' => 0, 'reserved_minor' => 0, 'available_minor' => 0], $data['wallet']);

        $tx = $this->walletGet($biz, '/wallet/transactions');
        $this->assertSame([], $tx->json('data'));
        $this->assertSame(0, $tx->json('meta.total'));
    }

    public function test_legacy_restaurant_reports_legacy_mode(): void
    {
        $biz = $this->business('legacy', prepaid: false);

        $data = $this->walletGet($biz, '/wallet')->json('data');
        $this->assertSame('legacy_weekly', $data['billing_mode']);
        $this->assertFalse($data['is_prepaid']);
        $this->assertSame(0, $data['wallet']['balance_minor']);
    }

    public function test_converted_restaurant_keeps_wallet_history_visible_with_correct_balances(): void
    {
        $biz = $this->business('a');
        $order = $this->order($biz, 'ORD-1001');
        $topUp = $this->topUp($biz, 100_000, ['reference' => 'JAZZ-777']);
        $this->at('2026-09-01 09:00:00', fn () => $this->wallet->creditVerifiedTopUp($biz->id, $topUp));
        $this->at('2026-09-02 09:00:00', fn () => $this->wallet->reserve($biz->id, 5_000, WalletService::SOURCE_ORDER, (string) $order->id, 'res-1'));
        $this->at('2026-09-02 09:05:00', fn () => $this->wallet->settle($biz->id, WalletService::SOURCE_ORDER, (string) $order->id, 3_000, 'set-1'));
        $this->at('2026-09-02 09:10:00', fn () => $this->wallet->reserve($biz->id, 4_000, WalletService::SOURCE_ORDER, 'open-order', 'res-2'));

        $data = $this->walletGet($biz, '/wallet')->json('data');
        $this->assertSame(97_000, $data['wallet']['balance_minor']);
        $this->assertSame(4_000, $data['wallet']['reserved_minor']);
        $this->assertSame(93_000, $data['wallet']['available_minor']);

        $rows = $this->walletGet($biz, '/wallet/transactions')->json('data');
        $this->assertSame(['reservation', 'debit', 'reservation', 'credit'], array_column($rows, 'type'));

        $byType = collect($rows)->keyBy(fn ($r) => $r['type'].':'.$r['source_id']);
        $credit = $rows[3];
        $this->assertSame('JAZZ-777', $credit['reference']);
        $this->assertSame(100_000, $credit['amount_minor']);
        $this->assertSame('2026-09-01T09:00:00+00:00', $credit['created_at']);
        $debit = $byType['debit:'.$order->id];
        $this->assertSame('ORD-1001', $debit['order_number']);
        $this->assertSame(3_000, $debit['amount_minor']);
        $this->assertSame(-3_000, $debit['balance_delta_minor']);
        $this->assertSame(97_000, $debit['balance_after_minor']);
    }

    public function test_reversals_and_releases_appear_and_link_to_the_original(): void
    {
        $biz = $this->business('a');
        $topUp = $this->topUp($biz, 50_000);
        $credit = null;
        $this->at('2026-10-01 10:00:00', function () use ($biz, $topUp, &$credit) {
            $credit = $this->wallet->creditVerifiedTopUp($biz->id, $topUp)['transaction'];
        });
        $this->at('2026-10-01 10:05:00', fn () => $this->wallet->reserve($biz->id, 1_000, WalletService::SOURCE_ORDER, 'o-1', 'res-1'));
        $this->at('2026-10-01 10:10:00', fn () => $this->wallet->release($biz->id, WalletService::SOURCE_ORDER, 'o-1', 'rel-1'));
        $this->at('2026-10-02 10:00:00', fn () => $this->wallet->reverseTopUpCredit($biz->id, $topUp, 'bank recall'));

        $rows = $this->walletGet($biz, '/wallet/transactions')->json('data');
        $this->assertSame(['reversal', 'release', 'reservation', 'credit'], array_column($rows, 'type'));
        $this->assertSame((string) $credit->id, $rows[0]['reverses_transaction_id']);
        $this->assertSame('bank recall', $rows[0]['reason']);
        $this->assertSame(0, $this->walletGet($biz, '/wallet')->json('data.wallet.balance_minor'));
    }

    public function test_ledger_is_paginated_newest_first(): void
    {
        $biz = $this->business('a');
        foreach (range(1, 5) as $i) {
            $this->at("2026-09-0{$i} 09:00:00", fn () => $this->wallet->creditVerifiedTopUp($biz->id, $this->topUp($biz, $i * 1_000)));
        }

        $first = $this->walletGet($biz, '/wallet/transactions?per_page=2');
        $this->assertSame([5_000, 4_000], array_column($first->json('data'), 'amount_minor'));
        $this->assertSame(5, $first->json('meta.total'));
        $this->assertSame(3, $first->json('meta.last_page'));

        $third = $this->walletGet($biz, '/wallet/transactions?per_page=2&page=3');
        $this->assertSame([1_000], array_column($third->json('data'), 'amount_minor'));

        $this->actingAs($this->admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$biz->id}/wallet/transactions?per_page=500")->assertStatus(422);
    }

    public function test_one_restaurants_ledger_and_references_never_leak_into_another(): void
    {
        $a = $this->business('a');
        $b = $this->business('b');
        $orderB = $this->order($b, 'SECRET-B-ORDER');
        $this->at('2026-10-01 10:00:00', function () use ($a, $b, $orderB) {
            $this->wallet->creditVerifiedTopUp($a->id, $this->topUp($a, 10_000, ['reference' => 'A-REF']));
            $this->wallet->creditVerifiedTopUp($b->id, $this->topUp($b, 99_000, ['reference' => 'B-REF']));
            $this->wallet->reserve($b->id, 1_000, WalletService::SOURCE_ORDER, (string) $orderB->id, 'b-res');
            $this->wallet->settle($b->id, WalletService::SOURCE_ORDER, (string) $orderB->id, 500, 'b-set');
        });

        $aRows = $this->walletGet($a, '/wallet/transactions')->json('data');
        $this->assertCount(1, $aRows);
        $this->assertSame('A-REF', $aRows[0]['reference']);
        $this->assertSame(10_000, $this->walletGet($a, '/wallet')->json('data.wallet.balance_minor'));
        $this->assertStringNotContainsString('B-REF', json_encode($aRows));
        $this->assertStringNotContainsString('SECRET-B-ORDER', json_encode($aRows));

        // Another restaurant's order id placed in A's ledger source must not resolve to B's order number.
        WalletTransaction::withoutGlobalScopes()->where('business_id', $a->id)->update(['source_type' => WalletService::SOURCE_ORDER, 'source_id' => (string) $orderB->id]);
        $this->assertNull($this->walletGet($a, '/wallet/transactions')->json('data.0.order_number'));
    }

    public function test_transactions_expose_no_customer_proof_or_actor_details(): void
    {
        $biz = $this->business('a');
        $order = $this->order($biz, 'ORD-9');
        $this->at('2026-10-01 10:00:00', function () use ($biz, $order) {
            $this->wallet->creditVerifiedTopUp($biz->id, $this->topUp($biz, 80_000));
            $this->wallet->reserve($biz->id, 1_000, WalletService::SOURCE_ORDER, (string) $order->id, 'res');
        });

        $json = json_encode($this->walletGet($biz, '/wallet/transactions')->json('data'));
        foreach (['phone', 'customer', 'proof', 'sha256', 'actor_id', 'actor_type', 'idempotency_key', 'metadata', '+92300'] as $needle) {
            $this->assertStringNotContainsString($needle, $json, $needle);
        }
    }

    public function test_top_up_history_is_filtered_by_business_and_includes_every_status(): void
    {
        $a = $this->business('a');
        $b = $this->business('b');
        $this->topUp($a, 50_000, ['status' => WalletTopUp::STATUS_PENDING, 'verified_at' => null, 'verified_by_type' => null, 'verified_by_id' => null]);
        $this->topUp($a, 60_000);
        $this->topUp($a, 70_000, ['status' => WalletTopUp::STATUS_REJECTED]);
        $this->topUp($a, 80_000, ['status' => WalletTopUp::STATUS_REVERSED]);
        $this->topUp($b, 90_000);

        $res = $this->actingAs($this->admin)->getJson("/api/v1/superadmin/commercial-billing/wallet-topups?business_id={$a->id}")->assertOk();
        $this->assertSame(4, $res->json('meta.total'));
        $this->assertEqualsCanonicalizing(['pending_verification', 'verified', 'rejected', 'reversed'], array_column($res->json('data'), 'status'));
        $this->assertSame([$a->id], array_values(array_unique(array_column($res->json('data'), 'business_id'))));
    }

    public function test_reporting_endpoints_are_read_only_and_change_nothing(): void
    {
        $biz = $this->business('a');
        $this->at('2026-10-01 10:00:00', fn () => $this->wallet->creditVerifiedTopUp($biz->id, $this->topUp($biz, 10_000)));
        $before = [WalletTransaction::withoutGlobalScopes()->count(), $this->wallet->summary($biz->id)];

        $this->walletGet($biz, '/wallet');
        $this->walletGet($biz, '/wallet/transactions');
        $base = "/api/v1/superadmin/commercial-billing/businesses/{$biz->id}";
        $this->actingAs($this->admin)->postJson("{$base}/wallet", [])->assertStatus(405);
        $this->actingAs($this->admin)->deleteJson("{$base}/wallet/transactions")->assertStatus(405);

        $this->assertSame($before, [WalletTransaction::withoutGlobalScopes()->count(), $this->wallet->summary($biz->id)]);
    }

    // ----------------------------------------------------------------------------------------------------------------

    private function walletGet(Business $business, string $suffix): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}{$suffix}")->assertOk();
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

    private function business(string $suffix, bool $prepaid = true): Business
    {
        $business = Business::create([
            'name' => 'Wallet '.$suffix.' '.uniqid(), 'slug' => 'wallet-'.$suffix.'-'.uniqid(), 'type' => 'restaurant',
            'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        if ($prepaid) {
            app(BillingModeService::class)->assignToNewBusiness($business);
        }

        return $business;
    }

    private function order(Business $business, string $number): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Private Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);

        return RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => $number, 'customer_id' => $customer->id,
            'status' => 'completed', 'fulfillment_type' => 'delivery', 'subtotal' => '100.00', 'delivery_fee' => '0.00',
            'discount' => '0.00', 'total' => '100.00', 'payment_method' => 'cod', 'payment_status' => 'pending',
            'source' => 'whatsapp_ai', 'is_test' => false, 'placed_at' => now()->subHour(), 'completed_at' => now(),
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
