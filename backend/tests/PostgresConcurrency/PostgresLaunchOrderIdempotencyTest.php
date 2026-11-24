<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Models\WalletReservation;
use App\Models\WalletTopUp;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Launch audit: one order creation request replayed by many processes at the same instant (a double tap, a retrying client, a
 * webhook delivered twice) must create ONE order and hold the commission ONCE, with the wallet still adding up.
 * Run with: scripts/disposable-pg-test.sh phpunit.pgsql.xml --filter PostgresLaunchOrderIdempotencyTest
 */
class PostgresLaunchOrderIdempotencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.prepaid_enabled' => true]);
        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');
        if (! Schema::hasTable('wallet_worker_barriers')) {
            Schema::create('wallet_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
    }

    public function test_one_client_key_sent_by_many_processes_creates_one_order_and_holds_the_commission_once(): void
    {
        [$business, $conversationId] = $this->fundedBusinessWithCart(50_000);

        $results = $this->workers(array_fill(0, 6, ['action' => 'create_order_from_cart', 'business_id' => (string) $business->id, 'conversation_id' => $conversationId, 'key' => 'client-key-parallel']));

        $this->assertSame(1, RestaurantOrder::withoutGlobalScopes()->where('business_id', $business->id)->count(), json_encode($results));
        $this->assertSame(1, WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $successes = collect($results)->where('ok', true);
        $this->assertGreaterThanOrEqual(1, $successes->count(), json_encode($results));
        $this->assertCount(1, $successes->pluck('result.order_id')->unique(), 'every successful answer must point at the same order: '.json_encode($results));
        $summary = app(WalletService::class)->summary((string) $business->id);
        $this->assertSame([50_000, 3_000], [$summary['balance_minor'], $summary['reserved_minor']], json_encode($results));
        $this->assertTrue(app(WalletService::class)->verifyIntegrity((string) $business->id)['ok']);
    }

    /** @return array{0: Business, 1: string} */
    private function fundedBusiness(): Business
    {
        $business = Business::create([
            'name' => 'PG Launch '.uniqid(), 'slug' => 'pg-launch-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'plan' => 'Business', 'is_active' => true, 'approval_status' => 'approved',
            'metadata' => [
                'delivery_fee' => 0.0, 'accept_orders_when_closed' => true,
                'payment_settings' => ['cod_enabled' => true, 'default_payment_method' => 'cod'],
                'delivery_pricing' => ['zones' => [['name' => 'Default Zone', 'fee' => 0, 'min_order' => 0]]],
            ],
        ]);
        $approved = now()->subDays(40);
        $this->assertSame(CommercialPricingProvisioner::APPLIED, app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $approved, $approved->copy()->addDays(14)));
        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));

        return $business;
    }

    /** @return array{0: Business, 1: string} */
    private function fundedBusinessWithCart(int $amountMinor): array
    {
        $business = $this->fundedBusiness();
        $admin = User::factory()->create(['is_superadmin' => true]);
        $owner = User::factory()->create();
        $unique = Str::lower(Str::random(12));
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'ref-'.$unique,
            'reference_key' => 'bank_transfer:REF'.strtoupper($unique), 'status' => WalletTopUp::STATUS_VERIFIED, 'idempotency_key' => 'pg-'.$unique, 'minimum_applied_minor' => 50_000,
            'proof_disk' => 'local', 'proof_path' => 'proofs/'.$unique.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 10, 'proof_sha256' => hash('sha256', $unique),
            'proof_key' => hash('sha256', $unique), 'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $owner->id,
            'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $admin->id,
        ]);
        app(WalletService::class)->creditVerifiedTopUp((string) $business->id, $topUp);

        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Parallel', 'phone' => '+92300'.random_int(1000000, 9999999), 'delivery_address' => 'Test Address 123', 'is_test' => false]);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'status' => 'active', 'channel' => 'whatsapp']);
        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Mains', 'sort_order' => 1, 'is_active' => true]);
        $item = MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'Feast', 'price' => 1_000, 'is_available' => true]);
        $carts = app(RestaurantCartService::class);
        $cart = $carts->getOrCreateCart($business->id, (string) $conversation->id);
        $cart->update(['customer_id' => $customer->id]);
        $carts->addItem($cart, $item->id, 1);

        return [$business, (string) $conversation->id];
    }

    /** @param array<int, array<string, mixed>> $jobs @return array<int, array<string, mixed>> */
    private function workers(array $jobs): array
    {
        $barrier = 'launch-'.str_replace('-', '', (string) Str::uuid());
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
