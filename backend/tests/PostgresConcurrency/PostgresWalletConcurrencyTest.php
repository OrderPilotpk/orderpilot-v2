<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Models\WalletReservation;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The prepaid wallet under real parallel load: separate PHP processes, one PostgreSQL database, row locks and unique
 * constraints. Run with: php vendor/bin/phpunit -c phpunit.pgsql.xml --filter PostgresWalletConcurrencyTest
 */
class PostgresWalletConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.prepaid_enabled' => true]);
        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');
        $this->assertTrue(Schema::hasTable('wallet_transactions') && Schema::hasTable('wallet_topups') && Schema::hasTable('business_billing_modes') && Schema::hasTable('payg_pricing_settings') && Schema::hasColumns('business_billing_pricing_versions', ['pricing_source', 'payg_settings_version_id']), 'Run the migrations on the disposable database first.');

        if (! Schema::hasTable('wallet_worker_barriers')) {
            Schema::create('wallet_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
    }

    public function test_the_wallet_schema_has_the_unique_constraints_the_accounting_relies_on(): void
    {
        $definitions = collect(DB::select("SELECT conrelid::regclass::text AS tbl, pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE contype = 'u' AND conrelid::regclass::text IN ('wallet_transactions','wallet_reservations','wallet_topups','business_wallets','business_billing_modes','payg_pricing_settings')"))
            ->map(fn ($row) => $row->tbl.': '.$row->def)->all();

        foreach ([
            'wallet_transactions: UNIQUE (business_id, idempotency_key)',
            'wallet_transactions: UNIQUE (business_id, type, source_type, source_id, revision)',
            'wallet_transactions: UNIQUE (reverses_transaction_id)',
            'wallet_reservations: UNIQUE (business_id, source_type, source_id)',
            'wallet_topups: UNIQUE (reference_key)',
            'wallet_topups: UNIQUE (proof_key)',
            'wallet_topups: UNIQUE (business_id, idempotency_key)',
            'business_wallets: UNIQUE (business_id)',
            'business_billing_modes: UNIQUE (business_id)',
            'payg_pricing_settings: UNIQUE (version)',
        ] as $expected) {
            $this->assertContains($expected, $definitions, "Missing PostgreSQL constraint: {$expected}");
        }
    }

    public function test_parallel_reservations_never_promise_more_than_the_wallet_holds(): void
    {
        [$business] = $this->fundedBusiness(100_000);

        // Twelve orders each ask for 30,000 at the same moment: exactly three can be promised.
        $results = $this->workers(array_map(fn (int $n) => [
            'action' => 'reserve', 'business_id' => $business->id, 'amount_minor' => 30_000, 'source_id' => "race-order-{$n}", 'key' => "race-key-{$n}",
        ], range(1, 12)));

        $granted = collect($results)->where('ok', true);
        $refused = collect($results)->where('ok', false);
        $this->assertCount(3, $granted, json_encode($results));
        $this->assertCount(9, $refused);
        $this->assertTrue($refused->every(fn (array $r) => str_contains((string) $r['error'], 'WALLET_INSUFFICIENT_FUNDS')), json_encode($refused->values()));

        $summary = app(WalletService::class)->summary($business->id);
        $this->assertSame(100_000, $summary['balance_minor']);
        $this->assertSame(90_000, $summary['reserved_minor']);
        $this->assertSame(10_000, $summary['available_minor']);
        $this->assertSame(3, WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertTrue(app(WalletService::class)->verifyIntegrity($business->id)['ok']);
    }

    public function test_parallel_identical_requests_record_one_hold(): void
    {
        [$business] = $this->fundedBusiness(100_000);

        $results = $this->workers(array_fill(0, 8, ['action' => 'reserve', 'business_id' => $business->id, 'amount_minor' => 10_000, 'source_id' => 'same-order', 'key' => 'same-key']));

        $this->assertTrue(collect($results)->every(fn (array $r) => $r['ok'] === true), json_encode($results));
        $this->assertCount(1, collect($results)->pluck('result.transaction_id')->unique());
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'reservation')->count());
        $this->assertSame(10_000, app(WalletService::class)->summary($business->id)['reserved_minor']);
    }

    public function test_the_same_order_cannot_be_both_settled_and_released(): void
    {
        [$business] = $this->fundedBusiness(100_000);
        app(WalletService::class)->reserve($business->id, 20_000, 'restaurant_order', 'contested-order', 'hold');

        $jobs = [];
        foreach (range(1, 4) as $n) {
            $jobs[] = ['action' => 'settle', 'business_id' => $business->id, 'source_id' => 'contested-order', 'amount_minor' => 15_000, 'key' => "settle-{$n}"];
            $jobs[] = ['action' => 'release', 'business_id' => $business->id, 'source_id' => 'contested-order', 'key' => "release-{$n}"];
        }
        $results = $this->workers($jobs);

        $this->assertCount(1, collect($results)->where('ok', true), json_encode($results));
        $this->assertTrue(collect($results)->where('ok', false)->every(fn (array $r) => str_contains((string) $r['error'], 'WALLET_RESERVATION_CLOSED') || str_contains((string) $r['error'], 'WALLET_DUPLICATE_OPERATION')), json_encode($results));
        $closing = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->whereIn('type', ['debit', 'release'])->count();
        $this->assertSame(1, $closing);
        $this->assertSame(0, app(WalletService::class)->summary($business->id)['reserved_minor']);
        $this->assertTrue(app(WalletService::class)->verifyIntegrity($business->id)['ok']);
    }

    public function test_parallel_resizes_cannot_push_the_holds_past_the_available_funds(): void
    {
        [$business] = $this->fundedBusiness(100_000);
        $wallet = app(WalletService::class);
        foreach (range(1, 4) as $n) {
            $wallet->reserve($business->id, 10_000, 'restaurant_order', "grow-{$n}", "hold-{$n}");
        }

        // 60,000 is free. Four holds each try to grow by 30,000 at once: only two can.
        $results = $this->workers(array_map(fn (int $n) => [
            'action' => 'resize', 'business_id' => $business->id, 'source_id' => "grow-{$n}", 'amount_minor' => 40_000, 'key' => "resize-{$n}",
        ], range(1, 4)));

        $this->assertCount(2, collect($results)->where('ok', true), json_encode($results));
        $summary = $wallet->summary($business->id);
        $this->assertSame(100_000, $summary['reserved_minor']);
        $this->assertGreaterThanOrEqual(0, $summary['available_minor']);
        $this->assertTrue($wallet->verifyIntegrity($business->id)['ok']);
    }

    public function test_parallel_verification_of_one_top_up_credits_once(): void
    {
        [$business, $owner, $admin] = $this->business();
        $topUp = $this->pendingTopUp($business, $owner, 75_000);

        $results = $this->workers(array_fill(0, 8, ['action' => 'verify_topup', 'topup_id' => $topUp->id, 'admin_id' => (string) $admin->id]));

        $this->assertTrue(collect($results)->every(fn (array $r) => $r['ok'] === true && $r['result']['status'] === 'verified'), json_encode($results));
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'credit')->count());
        $this->assertSame(75_000, app(WalletService::class)->summary($business->id)['balance_minor']);
        $this->assertTrue(app(WalletService::class)->verifyIntegrity($business->id)['ok']);
    }

    public function test_the_first_credits_of_a_brand_new_wallet_can_race_without_losing_money(): void
    {
        [$business, $owner, $admin] = $this->business();
        $topUps = array_map(fn (int $n) => $this->pendingTopUp($business, $owner, 50_000 + $n * 1_000), range(1, 6));
        $this->assertSame(0, BusinessWallet::withoutGlobalScopes()->where('business_id', $business->id)->count());

        $results = $this->workers(array_map(fn (WalletTopUp $t) => ['action' => 'verify_topup', 'topup_id' => $t->id, 'admin_id' => (string) $admin->id], $topUps));

        $this->assertTrue(collect($results)->every(fn (array $r) => $r['ok'] === true), json_encode($results));
        $this->assertSame(1, BusinessWallet::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(collect($topUps)->sum('amount_minor'), app(WalletService::class)->summary($business->id)['balance_minor']);
        $this->assertSame(6, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'credit')->count());
        $this->assertTrue(app(WalletService::class)->verifyIntegrity($business->id)['ok']);
    }

    public function test_parallel_claims_of_one_payment_reference_by_different_restaurants_create_one_claim(): void
    {
        // A new claim needs a method SuperAdmin has set up: committed here so the worker processes see it.
        \App\Models\CommercialReceivingAccount::query()->firstOrCreate(
            ['method' => 'jazzcash', 'label' => 'PG concurrency JazzCash'],
            ['account_title' => 'OrderPilot Pvt Ltd', 'account_number' => '03001234567', 'is_active' => true, 'display_order' => 0],
        );
        $jobs = [];
        foreach (range(1, 6) as $n) {
            [$business, $owner] = $this->business();
            $jobs[] = ['action' => 'submit_topup', 'business_id' => $business->id, 'actor_id' => (string) $owner->id, 'reference' => 'RACE REF 998877', 'key' => "claim-{$n}", 'salt' => "file-{$n}"];
        }
        $reference = 'JAZZCASH:RACEREF998877';
        $before = WalletTopUp::withoutGlobalScopes()->where('reference_key', strtolower('jazzcash').':RACEREF998877')->count();

        $results = $this->workers($jobs);

        $this->assertCount(1, collect($results)->where('ok', true), json_encode($results));
        $this->assertTrue(collect($results)->where('ok', false)->every(fn (array $r) => str_contains((string) $r['error'], 'WALLET_TOPUP_DUPLICATE')), json_encode($results));
        $this->assertSame($before + 1, WalletTopUp::withoutGlobalScopes()->where('reference_key', 'jazzcash:RACEREF998877')->count(), $reference);
    }

    public function test_verifying_and_reversing_the_same_top_up_at_once_ends_in_one_consistent_state(): void
    {
        [$business, $owner, $admin] = $this->business();
        $topUp = $this->pendingTopUp($business, $owner, 60_000);
        app(WalletTopUpService::class)->verify($topUp->id, (string) $admin->id);

        $results = $this->workers([
            ['action' => 'reverse_topup', 'topup_id' => $topUp->id, 'admin_id' => (string) $admin->id],
            ['action' => 'reverse_topup', 'topup_id' => $topUp->id, 'admin_id' => (string) $admin->id],
            ['action' => 'reverse_topup', 'topup_id' => $topUp->id, 'admin_id' => (string) $admin->id],
        ]);

        $this->assertTrue(collect($results)->every(fn (array $r) => $r['ok'] === true), json_encode($results));
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'reversal')->count());
        $this->assertSame(0, app(WalletService::class)->summary($business->id)['balance_minor']);
        $this->assertSame('reversed', WalletTopUp::withoutGlobalScopes()->find($topUp->id)->status);
    }

    public function test_a_wallet_top_up_and_a_weekly_payment_cannot_both_claim_one_bank_transaction(): void
    {
        // A new claim needs a method SuperAdmin has set up: committed here so the worker processes see it.
        \App\Models\CommercialReceivingAccount::query()->firstOrCreate(
            ['method' => 'jazzcash', 'label' => 'PG concurrency JazzCash'],
            ['account_title' => 'OrderPilot Pvt Ltd', 'account_number' => '03001234567', 'is_active' => true, 'display_order' => 0],
        );
        $jobs = [];
        foreach (range(1, 3) as $n) {
            [$business, $owner] = $this->business();
            $jobs[] = ['action' => 'submit_topup', 'business_id' => $business->id, 'actor_id' => (string) $owner->id, 'reference' => 'CROSS PATH 424242', 'key' => "cross-topup-{$n}", 'salt' => "cross-file-{$n}"];
        }
        $weekly = Business::create(['name' => 'PG Weekly '.uniqid(), 'slug' => 'pg-weekly-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved']);
        $jobs[] = ['action' => 'legacy_submit', 'business_id' => $weekly->id, 'reference' => 'cross path 424242', 'key' => 'cross-weekly', 'method' => 'jazzcash'];

        $results = $this->workers($jobs);

        $this->assertCount(1, collect($results)->where('ok', true), json_encode($results));
        $this->assertTrue(collect($results)->where('ok', false)->every(fn (array $r) => str_contains((string) $r['error'], 'WALLET_TOPUP_DUPLICATE') || str_contains((string) $r['error'], 'COMMERCIAL_PAYMENT_REFERENCE_ALREADY_CLAIMED')), json_encode($results));
        $claims = WalletTopUp::withoutGlobalScopes()->where('reference_key', 'jazzcash:CROSSPATH424242')->count()
            + DB::table('commercial_payments')->where('payment_method', 'jazzcash')->whereRaw("upper(regexp_replace(external_reference, '[^A-Za-z0-9]', '', 'g')) = 'CROSSPATH424242'")->count();
        $this->assertSame(1, $claims);
    }

    public function test_a_weekly_payment_and_a_switch_to_prepaid_never_both_succeed(): void
    {
        foreach (range(1, 5) as $round) {
            $business = Business::create(['name' => 'PG Switch '.uniqid(), 'slug' => 'pg-switch-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved']);
            $admin = User::factory()->create(['is_superadmin' => true]);

            $results = $this->workers([
                ['action' => 'legacy_submit', 'business_id' => $business->id, 'reference' => "SWITCH RACE {$round}0001", 'key' => "switch-race-{$round}", 'method' => 'cash'],
                ['action' => 'switch_mode', 'business_id' => $business->id, 'admin_id' => (string) $admin->id],
            ]);

            $this->assertCount(1, collect($results)->where('ok', true), json_encode($results));
            $isPrepaid = DB::table('business_billing_modes')->where('business_id', $business->id)->exists();
            $hasClaim = DB::table('commercial_payments')->where('business_id', $business->id)->exists();
            $this->assertNotSame($isPrepaid, $hasClaim, 'A restaurant must never be prepaid and also hold a weekly payment claim.');
        }
    }

    public function test_parallel_changes_to_the_payg_terms_never_share_a_version_number(): void
    {
        DB::table('payg_pricing_settings')->delete();
        $admin = User::factory()->create(['is_superadmin' => true]);
        $values = collect(range(1, 5))->map(fn () => random_int(1000, 9000))->unique()->values();
        while ($values->count() < 5) {
            $values->push(random_int(1000, 9000))->unique();
        }

        $results = $this->workers($values->take(5)->map(fn (int $bp) => ['action' => 'payg_update', 'admin_id' => (string) $admin->id, 'commission' => $bp])->all());

        $this->assertGreaterThanOrEqual(1, collect($results)->where('ok', true)->count(), json_encode($results));
        $this->assertTrue(collect($results)->where('ok', false)->every(fn (array $r) => str_contains((string) $r['error'], 'PAYG_PRICING_CONFLICT')), json_encode($results));
        $versions = DB::table('payg_pricing_settings')->orderBy('version')->pluck('version')->map(fn ($v) => (int) $v)->all();
        $this->assertSame(array_values(array_unique($versions)), $versions);
        $this->assertSame(range(1, count($versions)), $versions);
        DB::table('payg_pricing_settings')->delete();
    }

    public function test_parallel_orders_refresh_a_stale_restaurant_to_one_new_pricing_version(): void
    {
        DB::table('payg_pricing_settings')->delete();
        $admin = User::factory()->create(['is_superadmin' => true]);
        $settings = app(PaygPricingSettingsService::class);

        // A genuinely NEW restaurant (no prepaid mode and no billing history yet), so the normal approval provisioner makes it
        // prepaid and gives it its first PAYG price. (The shared business() helper already assigns prepaid mode, which would stop
        // the provisioner from treating the restaurant as new.)
        $business = Business::create(['name' => 'PG Stale '.uniqid(), 'slug' => 'pg-stale-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved']);
        $approved = now()->subDays(40);
        $outcome = app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $approved, $approved->copy()->addDays(14));

        $this->assertSame(CommercialPricingProvisioner::APPLIED, $outcome, 'The approval provisioner must price the new restaurant.');
        $this->assertTrue(DB::table('business_billing_modes')->where('business_id', $business->id)->where('mode', 'prepaid_payg')->exists(), 'The new restaurant must be prepaid.');
        $initial = DB::table('business_billing_pricing_versions')->where('business_id', $business->id)->where('pricing_source', 'payg_global')->get();
        $this->assertCount(1, $initial, 'Exactly one initial global PAYG version must exist before the race.');
        $this->assertNull($initial[0]->payg_settings_version_id, 'The initial version must come from the launch-default terms.');
        $this->assertSame([500, 10000], [(int) $initial[0]->rate_basis_points, (int) $initial[0]->maximum_fee_minor]);

        // Change the global terms so the restaurant's version is out of date, and check the new terms are in force before the workers start.
        $settings->update(['commission_basis_points' => 640, 'max_fee_minor' => 7500, 'minimum_topup_minor' => 50000], 'Make it stale', (string) $admin->id);
        $this->assertSame(640, $settings->effectiveAt(now())->commissionBasisPoints, 'The new terms must be effective before the workers start.');

        $results = $this->workers(array_fill(0, 6, ['action' => 'payg_refresh', 'business_id' => $business->id]));

        $this->assertTrue(collect($results)->every(fn (array $r) => $r['ok'] === true), json_encode($results));
        $this->assertCount(1, collect($results)->pluck('result.version_id')->unique());
        $this->assertSame(2, DB::table('business_billing_pricing_versions')->where('business_id', $business->id)->where('pricing_source', 'payg_global')->count());
        $this->assertSame(1, DB::table('business_billing_pricing_versions')->where('business_id', $business->id)->whereNull('effective_until')->count());
        DB::table('payg_pricing_settings')->delete();
    }

    public function test_parallel_orders_never_hold_more_commission_than_the_wallet_has(): void
    {
        [$business] = $this->fundedBusiness(30_000); // three holds of 10,000 fit
        $orders = collect(range(1, 8))->map(fn () => $this->walletOrder($business, 'confirmed'));

        $results = $this->workers($orders->map(fn ($order) => ['action' => 'reserve_order', 'order_id' => (string) $order->id])->all());

        $this->assertCount(3, collect($results)->where('ok', true), json_encode($results));
        $this->assertTrue(collect($results)->where('ok', false)->every(fn (array $r) => str_contains((string) $r['error'], 'WALLET_INSUFFICIENT_FUNDS')), json_encode($results));
        $summary = app(WalletService::class)->summary($business->id);
        $this->assertSame([30_000, 30_000], [$summary['balance_minor'], $summary['reserved_minor']]);
        $this->assertTrue(app(WalletService::class)->verifyIntegrity($business->id)['ok']);
    }

    public function test_parallel_duplicate_completions_take_the_commission_once(): void
    {
        [$business] = $this->fundedBusiness(50_000);
        $order = $this->walletOrder($business, 'new');
        app(WalletOrderLifecycle::class)->reserveForOrder($order);
        $order->update(['status' => 'ready']);

        $results = $this->workers(array_fill(0, 6, ['action' => 'complete_order', 'order_id' => (string) $order->id]));

        $this->assertTrue(collect($results)->every(fn (array $r) => $r['ok'] === true && $r['result']['status'] === 'completed'), json_encode($results));
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'debit')->count());
        $this->assertSame(1, DB::table('order_billing_entries')->where('restaurant_order_id', $order->id)->where('billing_status', 'charged')->count());
        $summary = app(WalletService::class)->summary($business->id);
        $this->assertSame([40_000, 0], [$summary['balance_minor'], $summary['reserved_minor']]);
        $this->assertTrue(app(WalletService::class)->verifyIntegrity($business->id)['ok']);
    }

    public function test_parallel_duplicate_cancellations_release_once_and_completion_races_cancellation_cleanly(): void
    {
        [$business] = $this->fundedBusiness(50_000);
        $lifecycle = app(WalletOrderLifecycle::class);

        $cancelled = $this->walletOrder($business, 'new');
        $lifecycle->reserveForOrder($cancelled);
        $results = $this->workers(array_fill(0, 6, ['action' => 'cancel_order', 'order_id' => (string) $cancelled->id]));
        $this->assertTrue(collect($results)->every(fn (array $r) => $r['ok'] === true), json_encode($results));
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'release')->count());

        $contested = $this->walletOrder($business, 'new');
        $lifecycle->reserveForOrder($contested);
        $contested->update(['status' => 'ready']);
        $race = $this->workers([
            ['action' => 'complete_order', 'order_id' => (string) $contested->id],
            ['action' => 'cancel_order', 'order_id' => (string) $contested->id],
        ]);

        $this->assertCount(1, collect($race)->where('ok', true), json_encode($race));
        // The first order's release is one release; the contested order adds exactly one more release OR exactly one debit.
        $debits = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'debit')->count();
        $releases = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'release')->count();
        $this->assertSame(2, $debits + $releases, 'The contested order must end either charged or released, never both and never neither.');
        $this->assertSame(0, app(WalletService::class)->summary($business->id)['reserved_minor']);
        $this->assertTrue(app(WalletService::class)->verifyIntegrity($business->id)['ok']);
    }

    // --------------------------------------------------------------------------------------------------------------

    private function walletOrder(Business $business, string $status): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'PG Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'PGO-'.uniqid(), 'customer_id' => $customer->id, 'status' => $status,
            'fulfillment_type' => 'pickup', 'subtotal' => '5000.00', 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => '5000.00',
            'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => 'whatsapp_ai', 'is_test' => false, 'placed_at' => now()->subMinutes(5),
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Feast', 'unit_price' => '5000.00', 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => '5000.00']);

        return $order->fresh('items');
    }

    /** @param array<int, array<string, mixed>> $jobs @return array<int, array<string, mixed>> */
    private function workers(array $jobs): array
    {
        $barrier = 'wallet-'.str_replace('-', '', (string) Str::uuid());
        $count = count($jobs);
        $processes = [];
        $pipesByProcess = [];
        foreach ($jobs as $job) {
            $command = [PHP_BINARY, __DIR__.'/wallet_worker.php', base64_encode(json_encode($job, JSON_THROW_ON_ERROR)), $barrier, (string) $count];
            $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = $process;
            $pipesByProcess[] = $pipes;
        }
        $results = [];
        foreach ($processes as $index => $process) {
            $stdout = stream_get_contents($pipesByProcess[$index][1]);
            $stderr = stream_get_contents($pipesByProcess[$index][2]);
            fclose($pipesByProcess[$index][1]);
            fclose($pipesByProcess[$index][2]);
            $exit = proc_close($process);
            $results[] = json_decode($stdout ?: json_encode(['ok' => false, 'error' => $stderr ?: "worker exit {$exit}"]), true);
        }
        DB::table('wallet_worker_barriers')->where('barrier', $barrier)->delete();

        return $results;
    }

    /** @return array{0: Business, 1: User, 2: User} */
    private function business(): array
    {
        $business = Business::create([
            'name' => 'PG Wallet '.uniqid(), 'slug' => 'pg-wallet-'.uniqid(), 'type' => 'restaurant',
            'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved',
        ]);

        app(BillingModeService::class)->assignToNewBusiness($business);

        return [$business, User::factory()->create(['is_superadmin' => false]), User::factory()->create(['is_superadmin' => true])];
    }

    /** @return array{0: Business, 1: User, 2: User} */
    private function fundedBusiness(int $amountMinor): array
    {
        [$business, $owner, $admin] = $this->business();
        $topUp = $this->pendingTopUp($business, $owner, $amountMinor);
        app(WalletTopUpService::class)->verify($topUp->id, (string) $admin->id);

        return [$business, $owner, $admin];
    }

    private function pendingTopUp(Business $business, User $owner, int $amountMinor): WalletTopUp
    {
        $unique = Str::lower(Str::random(12));

        return WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer',
            'reference' => 'ref-'.$unique, 'reference_key' => 'bank_transfer:REF'.strtoupper($unique), 'status' => WalletTopUp::STATUS_PENDING,
            'idempotency_key' => 'pg-'.$unique, 'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'proofs/'.$unique.'.png',
            'proof_mime_type' => 'image/png', 'proof_size_bytes' => 10, 'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique),
            'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $owner->id,
        ]);
    }
}
