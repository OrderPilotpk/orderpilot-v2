<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class PostgresCommercialBillingConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');

        if (! Schema::hasTable('commercial_billing_worker_barriers')) {
            Schema::create('commercial_billing_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
    }

    public function test_postgres_unique_constraint_and_concurrent_billing_of_one_order_are_idempotent(): void
    {
        $constraint = DB::selectOne("SELECT conname, pg_get_constraintdef(oid) AS definition
            FROM pg_constraint
            WHERE conrelid = 'order_billing_entries'::regclass
              AND contype = 'u'
              AND pg_get_constraintdef(oid) LIKE '%business_id%restaurant_order_id%'");

        $this->assertNotNull($constraint, 'PostgreSQL unique constraint was not found.');
        $this->assertSame('UNIQUE (business_id, restaurant_order_id)', $constraint->definition);

        $business = $this->business('eligible');
        $this->pricing($business);
        $order = $this->order($business, 'qr_menu');

        $results = $this->workers($order->id, 2);

        $this->assertCount(2, $results);
        $this->assertTrue(collect($results)->every(fn (array $result) => ($result['ok'] ?? false) === true), json_encode($results));
        $this->assertSame(1, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());
        $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->firstOrFail();
        $this->assertSame(OrderBillingEntry::STATUS_EXCLUDED, $entry->billing_status, 'QR and web orders are free under pay-as-you-go');
        $this->assertSame(12000, $entry->eligible_value_minor);
        $this->assertSame(0, $entry->fee_amount_minor);
        $this->assertSame($entry->id, $results[0]['result']['entry_id']);
        $this->assertSame($entry->id, $results[1]['result']['entry_id']);

        $retry = app(CommercialOrderBillingService::class)->process($order->id);
        $this->assertSame($entry->id, $retry->id);
        $this->assertSame(1, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());
        $this->assertSame(0, $retry->fee_amount_minor);
        $this->assertSame(1000, $retry->rate_snapshot_basis_points);

        $order->refresh();
        $this->assertSame('completed', $order->status);
    }

    public function test_missing_pricing_race_creates_one_pending_entry_and_later_retry_completes_it(): void
    {
        $business = $this->business('missing');
        $order = $this->order($business, 'web');

        $results = $this->workers($order->id, 2);

        $this->assertCount(2, $results);
        $this->assertTrue(collect($results)->every(fn (array $result) => ($result['ok'] ?? false) === true), json_encode($results));
        $this->assertSame(1, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());
        $pending = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->firstOrFail();
        $this->assertSame(OrderBillingEntry::STATUS_PENDING, $pending->billing_status);
        $this->assertSame('missing_pricing', $pending->exclusion_reason);
        $this->assertSame(0, $pending->fee_amount_minor);

        $this->pricing($business);
        $charged = app(CommercialOrderBillingService::class)->process($order->id);
        $this->assertSame($pending->id, $charged->id);
        $this->assertSame(OrderBillingEntry::STATUS_EXCLUDED, $charged->billing_status, 'the pending entry is completed once a price exists; a web order is free');
        $this->assertSame(0, $charged->fee_amount_minor);
        $this->assertSame(1, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());
    }

    public function test_composite_key_allows_independent_tenants_without_collision(): void
    {
        $businessA = $this->business('tenant-a');
        $businessB = $this->business('tenant-b');
        $this->pricing($businessA);
        $this->pricing($businessB);
        $orderA = $this->order($businessA, 'whatsapp_ai');
        $orderB = $this->order($businessB, 'table_qr');

        $entryA = app(CommercialOrderBillingService::class)->process($orderA->id);
        $entryB = app(CommercialOrderBillingService::class)->process($orderB->id);

        $this->assertNotSame($entryA->id, $entryB->id);
        $this->assertSame($businessA->id, $entryA->business_id);
        $this->assertSame($businessB->id, $entryB->business_id);
        $this->assertSame(2, OrderBillingEntry::withoutGlobalScopes()->whereIn('restaurant_order_id', [$orderA->id, $orderB->id])->count());
    }

    private function workers(string $orderId, int $count): array
    {
        $barrier = 'commercial-'.str_replace('-', '', (string) Str::uuid());
        $processes = [];
        $pipesByProcess = [];

        foreach (range(1, $count) as $_) {
            $command = [PHP_BINARY, __DIR__.'/commercial_billing_worker.php', $orderId, $barrier, (string) $count];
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

        DB::table('commercial_billing_worker_barriers')->where('barrier', $barrier)->delete();

        return $results;
    }

    private function business(string $suffix): Business
    {
        return Business::create([
            'name' => 'PG Commercial '.$suffix.' '.uniqid(),
            'slug' => 'pg-commercial-'.$suffix.'-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
    }

    private function pricing(Business $business): BusinessBillingPricingVersion
    {
        return app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage',
            'rate_basis_points' => 1000,
            'billable_sources' => ['whatsapp_ai', 'web', 'table_qr'],
            'eligible_value_components' => ['items', 'delivery'],
            'discount_treatment' => 'after_discount',
            'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order',
            'currency' => 'PKR',
            'effective_from' => now()->subDay(),
        ]);
    }

    private function order(Business $business, string $source): RestaurantOrder
    {
        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'PG Commercial Customer',
            'phone' => '+92300'.random_int(1000000, 9999999),
        ]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'order_number' => 'PG-COM-'.uniqid(),
            'customer_id' => $customer->id,
            'status' => 'completed',
            'fulfillment_type' => 'delivery',
            'subtotal' => '100.00',
            'delivery_fee' => '20.00',
            'discount' => '0.00',
            'total' => '120.00',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'source' => $source,
            'is_test' => false,
            'placed_at' => now()->subHour(),
            'completed_at' => now(),
        ]);
        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id,
            'item_name_snapshot' => 'Pizza',
            'unit_price' => '100.00',
            'quantity' => 1,
            'variant_price_adjustment' => '0.00',
            'line_total' => '100.00',
        ]);

        return $order->fresh('items');
    }
}
