<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Wallet\CommissionRefundService;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use App\Models\Business;
use App\Models\CommercialAuditRecord;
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
 * Phase 3 under real parallel load (separate PHP processes, one PostgreSQL database): uncapped commissions are held at their
 * exact amount and never beyond the wallet (§5.3), a commission is refunded exactly once (D6), and a refund racing new
 * orders keeps the wallet consistent.
 * Run with: php vendor/bin/phpunit -c phpunit.pgsql.xml --filter PostgresCommissionConcurrencyTest
 */
class PostgresCommissionConcurrencyTest extends TestCase
{
    private const V2 = ['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payg_commission_v2' => true];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(self::V2);
        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');
        $this->assertTrue(Schema::hasColumn('payg_pricing_settings', 'eligible_value_components'), 'Run the migrations on the disposable database first.');
        if (! Schema::hasTable('wallet_worker_barriers')) {
            Schema::create('wallet_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    public function test_parallel_uncapped_orders_hold_their_exact_fee_and_never_more_than_the_wallet(): void
    {
        $business = $this->fundedPaidRestaurant(25_000);
        // Expected fee recorded when each order is made (5%: PKR 2,000 → 10,000 paisa, PKR 600 → 3,000).
        $fees = collect();
        $orders = collect(range(1, 8))->map(function (int $n) use ($business, $fees) {
            [$items, $fee] = $n % 2 === 0 ? ['2000.00', 10_000] : ['600.00', 3_000];
            $order = $this->order($business, $items, 'confirmed');
            $fees->put((string) $order->id, $fee);

            return $order;
        });

        $results = $this->workers($orders->map(fn ($o) => ['action' => 'reserve_order', 'order_id' => (string) $o->id, 'config' => self::V2])->all());

        $this->assertTrue(collect($results)->where('ok', false)->every(fn (array $r) => str_contains((string) $r['error'], 'WALLET_INSUFFICIENT_FUNDS')), json_encode($results));
        $holds = WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->pluck('amount_minor', 'source_id')->map(fn ($v) => (int) $v);
        $this->assertNotEmpty($holds);
        foreach ($holds as $orderId => $amount) {
            $this->assertSame($fees[$orderId], $amount, 'every hold is the exact uncapped fee of its order');
        }
        $summary = app(WalletService::class)->summary($business->id);
        $this->assertSame(25_000, $summary['balance_minor']);
        $this->assertSame($holds->sum(), $summary['reserved_minor']);
        $this->assertGreaterThanOrEqual(0, $summary['available_minor'], 'never more held than the wallet has');
        // No order was refused that would have fitted: each refused order's exact fee exceeds what is still available.
        // (Not "available < smallest fee": when every small order was granted, the remainder can legitimately be left over.)
        $refused = $fees->except($holds->keys()->all());
        $this->assertTrue($refused->every(fn (int $fee) => $fee > $summary['available_minor']), json_encode(['available' => $summary['available_minor'], 'refused' => $refused]));
        $this->assertSame(['ok' => true, 'issues' => []], app(WalletService::class)->verifyIntegrity($business->id));
    }

    public function test_parallel_refunds_of_one_commission_reverse_it_exactly_once(): void
    {
        $business = $this->fundedPaidRestaurant(50_000);
        $order = $this->chargedOrder($business); // PKR 100 commission

        $jobs = [];
        foreach (range(1, 4) as $n) {
            $jobs[] = ['action' => 'refund_commission', 'business_id' => $business->id, 'order_id' => (string) $order->id, 'key' => 'same-refund-key', 'admin_id' => (string) $this->admin->id];
            $jobs[] = ['action' => 'refund_commission', 'business_id' => $business->id, 'order_id' => (string) $order->id, 'key' => "other-refund-key-{$n}", 'admin_id' => (string) $this->admin->id];
        }
        $results = collect($this->workers($jobs));

        $firstHand = $results->filter(fn ($r) => $r['ok'] && $r['result']['replayed'] === false);
        $this->assertCount(1, $firstHand, json_encode($results->values()));
        $this->assertTrue($results->where('ok', false)->every(fn (array $r) => str_contains((string) $r['error'], 'already refunded')), json_encode($results->values()));
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'reversal')->count());
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', CommissionRefundService::AUDIT_ACTION)->count());
        $this->assertSame(50_000, app(WalletService::class)->summary($business->id)['balance_minor']);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame(['ok' => true, 'issues' => []], app(WalletService::class)->verifyIntegrity($business->id));
    }

    /** Review P0: two DIFFERENT orders of one restaurant, refunded at the same moment with the SAME key: exactly one succeeds. */
    public function test_one_refund_key_racing_on_two_orders_refunds_exactly_one(): void
    {
        foreach (range(1, 3) as $round) {
            $business = $this->fundedPaidRestaurant(50_000);
            $a = $this->chargedOrder($business);
            $b = $this->chargedOrder($business);
            $key = "contested-key-{$round}";

            $jobs = [];
            foreach (range(1, 3) as $n) {
                foreach ([$a, $b] as $order) {
                    $jobs[] = ['action' => 'refund_commission', 'business_id' => $business->id, 'order_id' => (string) $order->id, 'key' => $key, 'admin_id' => (string) $this->admin->id];
                }
            }
            $results = collect($this->workers($jobs));

            $firstHand = $results->filter(fn ($r) => $r['ok'] && $r['result']['replayed'] === false);
            $this->assertCount(1, $firstHand, "round {$round}: ".json_encode($results->values()));
            $this->assertTrue($results->where('ok', false)->every(fn (array $r) => str_contains((string) $r['error'], 'already used for another')), json_encode($results->values()));
            $reversals = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'reversal')->get();
            $this->assertCount(1, $reversals, 'one order refunded, the other untouched');
            $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', CommissionRefundService::AUDIT_ACTION)->count());
            $this->assertSame(40_000, app(WalletService::class)->summary($business->id)['balance_minor'], '50,000 − 2 × 10,000 + one 10,000 refund');

            // The winner's own retry still replays; the loser can still be refunded with a new key.
            $winner = (string) $reversals->first()->source_id === (string) $a->id ? $a : $b;
            $loser = $winner->is($a) ? $b : $a;
            $retry = app(CommissionRefundService::class)->refund($business->id, (string) $winner->id, 'incorrect_charge', 'Parallel refund', $key, (string) $this->admin->id);
            $this->assertTrue($retry->replayed);
            app(CommissionRefundService::class)->refund($business->id, (string) $loser->id, 'incorrect_charge', 'Separate refund', "{$key}-b", (string) $this->admin->id);
            $this->assertSame(50_000, app(WalletService::class)->summary($business->id)['balance_minor']);
            $this->assertSame(['ok' => true, 'issues' => []], app(WalletService::class)->verifyIntegrity($business->id));
        }
    }

    public function test_a_refund_racing_new_orders_keeps_the_wallet_consistent(): void
    {
        $business = $this->fundedPaidRestaurant(20_000);
        $charged = $this->chargedOrder($business); // balance 10,000 after the PKR 100 commission
        $orders = collect(range(1, 3))->map(fn () => $this->order($business, '2000.00', 'confirmed')); // each needs 10,000

        $jobs = [['action' => 'refund_commission', 'business_id' => $business->id, 'order_id' => (string) $charged->id, 'key' => 'race-refund-key', 'admin_id' => (string) $this->admin->id]];
        foreach ($orders as $o) {
            $jobs[] = ['action' => 'reserve_order', 'order_id' => (string) $o->id, 'config' => self::V2];
        }
        $results = collect($this->workers($jobs));

        $this->assertTrue($results->first()['ok'], json_encode($results->first()));
        $granted = $results->slice(1)->where('ok', true)->count();
        $this->assertContains($granted, [1, 2], 'one hold fits before the refund, two after it: never three');
        $summary = app(WalletService::class)->summary($business->id);
        $this->assertSame([20_000, 10_000 * $granted], [$summary['balance_minor'], $summary['reserved_minor']]);
        $this->assertSame(['ok' => true, 'issues' => []], app(WalletService::class)->verifyIntegrity($business->id));
    }

    // --------------------------------------------------------------------------------------------------------------

    /**
     * Prepaid, trial long over, priced at exactly the Phase 3 terms (5%, no cap, items only), funded through a verified top-up.
     *
     * The price is a restaurant OVERRIDE at those terms, not a global price. This suite shares one database with the other
     * PostgreSQL suites (no refresh), and a restaurant left on the global terms would be counted by the activation safeguard
     * (PaygPricingSettingsService::impactOf) when a later suite saves global terms. The fee engine is the same either way.
     */
    private function fundedPaidRestaurant(int $amountMinor): Business
    {
        $business = Business::create([
            'name' => 'PG Commission '.uniqid(), 'slug' => 'pg-commission-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        app(BillingModeService::class)->assignToNewBusiness($business);
        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));
        app(CommercialPricingVersionService::class)->create($business->id, [
            'rate_basis_points' => 500, 'minimum_fee_minor' => null, 'maximum_fee_minor' => null, 'billable_sources' => ['whatsapp_ai'],
            'eligible_value_components' => ['items'], 'discount_treatment' => 'after_discount', 'currency' => 'PKR',
            'effective_from' => now()->subDays(26), 'pricing_source' => PaygPricingResolver::SOURCE_OVERRIDE,
        ]);

        $owner = User::factory()->create();
        $unique = Str::lower(Str::random(12));
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer',
            'reference' => 'ref-'.$unique, 'reference_key' => 'bank_transfer:REF'.strtoupper($unique), 'status' => WalletTopUp::STATUS_PENDING,
            'idempotency_key' => 'pg-'.$unique, 'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'proofs/'.$unique.'.png',
            'proof_mime_type' => 'image/png', 'proof_size_bytes' => 10, 'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique),
            'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $owner->id,
        ]);
        app(WalletTopUpService::class)->verify($topUp->id, (string) $this->admin->id);

        return $business->fresh();
    }

    private function order(Business $business, string $items, string $status): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'PG Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'PGC-'.uniqid(), 'customer_id' => $customer->id, 'status' => $status,
            'fulfillment_type' => 'pickup', 'subtotal' => $items, 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => $items,
            'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => 'whatsapp_ai', 'is_test' => false, 'placed_at' => now()->subMinutes(5),
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Feast', 'unit_price' => $items, 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => $items]);

        return $order->fresh('items');
    }

    /** A PKR 2,000 WhatsApp order, held and completed in this process: PKR 100 commission debited. */
    private function chargedOrder(Business $business): RestaurantOrder
    {
        $order = $this->order($business, '2000.00', 'confirmed');
        app(WalletOrderLifecycle::class)->reserveForOrder($order);
        $actions = app(RestaurantOrderActionService::class);
        $actions->startPreparing($order->fresh());
        $actions->markReady($order->fresh());
        $actions->complete($order->fresh());
        $this->assertSame(10_000, (int) WalletTransaction::withoutGlobalScopes()->where('source_id', (string) $order->id)->where('type', 'debit')->value('amount_minor'));

        return $order->fresh();
    }

    /** @param  list<array<string, mixed>>  $jobs  @return list<array<string, mixed>> */
    private function workers(array $jobs): array
    {
        $barrier = 'commission-'.str_replace('-', '', (string) Str::uuid());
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
}
