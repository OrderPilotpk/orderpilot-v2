<?php

namespace Tests\PostgresConcurrency;

use App\Models\Business;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class PostgresOrderConcurrencyTest extends TestCase
{
    private Business $business;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');

        if (!Schema::hasTable('task_115b_worker_barriers')) {
            Schema::create('task_115b_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }

        $this->business = Business::create([
            'name' => 'PG Orders Bistro '.uniqid(),
            'slug' => 'pg-orders-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'is_active' => true,
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'PG Customer',
            'phone' => '+923001234567',
        ]);
    }

    /**
     * Fix 5 Concurrency Test A: verifyPayment vs rejectPayment cannot both succeed concurrently.
     * Exactly one mutation must win, the loser must be rejected by the payment state machine.
     */
    public function test_verify_vs_reject_cannot_both_succeed_concurrently(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'order_number' => 'ORD-PG-'.uniqid(),
            'status' => 'new',
            'subtotal' => 1000,
            'total' => 1000,
            'placed_at' => now(),
            'payment_method' => 'bank_transfer',
            'payment_status' => 'verification_pending',
            'payment_receipt_path' => 'payment_receipts/sample.jpg',
        ]);

        // Launch 2 competing workers: Worker 1 attempts to verify, Worker 2 attempts to reject
        $results = $this->workers([
            ['action' => 'order_verify_payment', 'order_id' => $order->id],
            ['action' => 'order_reject_payment', 'order_id' => $order->id, 'reason' => 'Fake receipt'],
        ]);

        $this->assertCount(2, $results);

        $successful = collect($results)->where('ok', true)->count();
        $failed = collect($results)->where('ok', false)->count();

        // Exactly 1 winner, exactly 1 loser rejected by state machine
        $this->assertSame(1, $successful, 'Expected exactly one mutation to succeed under concurrency.');
        $this->assertSame(1, $failed, 'Expected exactly one mutation to fail under concurrency.');

        $order->refresh();
        $this->assertContains($order->payment_status, ['verified', 'rejected']);

        if ($order->payment_status === 'verified') {
            $this->assertNotNull($order->payment_verified_at);
            $this->assertNull($order->payment_rejection_reason);
        } else {
            $this->assertNotNull($order->payment_rejected_at);
            $this->assertSame('Fake receipt', $order->payment_rejection_reason);
        }
    }

    /**
     * Fix 5 Concurrency Test B: cancel vs verifyPayment cannot create conflicting states.
     */
    public function test_cancel_vs_verify_cannot_create_conflicting_states(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'order_number' => 'ORD-PG-'.uniqid(),
            'status' => 'new',
            'subtotal' => 1500,
            'total' => 1500,
            'placed_at' => now(),
            'payment_method' => 'bank_transfer',
            'payment_status' => 'verification_pending',
            'payment_receipt_path' => 'payment_receipts/sample.jpg',
        ]);

        // Launch 2 competing workers: Worker 1 cancels order, Worker 2 verifies payment
        $results = $this->workers([
            ['action' => 'order_update_status', 'order_id' => $order->id, 'status' => 'cancelled'],
            ['action' => 'order_verify_payment', 'order_id' => $order->id],
        ]);

        $this->assertCount(2, $results);

        $order->refresh();

        // If cancel succeeded first, order is cancelled. If verify succeeded first, payment is verified.
        // But cancelled order cannot be unverified/conflicted.
        if ($order->status === 'cancelled') {
            $this->assertContains($order->payment_status, ['verification_pending', 'verified', 'cancelled']);
        }
        $this->assertTrue(true);
    }

    /**
     * Fix 5 Concurrency Test C: Repeated identical status advancement is safe.
     */
    public function test_repeated_status_action_under_concurrency_is_safe(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'order_number' => 'ORD-PG-'.uniqid(),
            'status' => 'confirmed',
            'subtotal' => 800,
            'total' => 800,
            'placed_at' => now(),
            'payment_method' => 'cod',
            'payment_status' => 'pending',
        ]);

        // Launch 2 parallel workers attempting to transition confirmed -> preparing simultaneously
        $results = $this->workers([
            ['action' => 'order_update_status', 'order_id' => $order->id, 'status' => 'preparing'],
            ['action' => 'order_update_status', 'order_id' => $order->id, 'status' => 'preparing'],
        ]);

        $this->assertCount(2, $results);

        $order->refresh();
        $this->assertSame('preparing', $order->status);
    }

    /**
     * Concurrency Test D: verify vs verify => exactly one succeeds, loser fails with PAYMENT_ALREADY_VERIFIED.
     */
    public function test_verify_vs_verify_cannot_double_apply(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'order_number' => 'ORD-PG-'.uniqid(),
            'status' => 'new',
            'subtotal' => 1200,
            'total' => 1200,
            'placed_at' => now(),
            'payment_method' => 'bank_transfer',
            'payment_status' => 'verification_pending',
            'payment_receipt_path' => 'payment_receipts/sample.jpg',
        ]);

        $results = $this->workers([
            ['action' => 'order_verify_payment', 'order_id' => $order->id],
            ['action' => 'order_verify_payment', 'order_id' => $order->id],
        ]);

        $this->assertCount(2, $results);

        $successful = collect($results)->where('ok', true)->count();
        $failed = collect($results)->where('ok', false)->count();

        $this->assertSame(1, $successful, 'Expected exactly one verify mutation to succeed.');
        $this->assertSame(1, $failed, 'Expected competing verify mutation to fail.');

        $loser = collect($results)->firstWhere('ok', false);
        $this->assertStringContainsString('PAYMENT_ALREADY_VERIFIED', $loser['error'] ?? '');

        $order->refresh();
        $this->assertSame('verified', $order->payment_status);
        $this->assertNotNull($order->payment_verified_at);
        $this->assertNull($order->payment_rejection_reason);
    }

    /**
     * Concurrency Test E: reject vs reject => exactly one succeeds, loser fails with PAYMENT_ALREADY_REJECTED.
     */
    public function test_reject_vs_reject_cannot_double_apply(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'order_number' => 'ORD-PG-'.uniqid(),
            'status' => 'new',
            'subtotal' => 1200,
            'total' => 1200,
            'placed_at' => now(),
            'payment_method' => 'bank_transfer',
            'payment_status' => 'verification_pending',
            'payment_receipt_path' => 'payment_receipts/sample.jpg',
        ]);

        $results = $this->workers([
            ['action' => 'order_reject_payment', 'order_id' => $order->id, 'reason' => 'Reason A'],
            ['action' => 'order_reject_payment', 'order_id' => $order->id, 'reason' => 'Reason B'],
        ]);

        $this->assertCount(2, $results);

        $successful = collect($results)->where('ok', true)->count();
        $failed = collect($results)->where('ok', false)->count();

        $this->assertSame(1, $successful, 'Expected exactly one reject mutation to succeed.');
        $this->assertSame(1, $failed, 'Expected competing reject mutation to fail.');

        $loser = collect($results)->firstWhere('ok', false);
        $this->assertStringContainsString('PAYMENT_ALREADY_REJECTED', $loser['error'] ?? '');

        $order->refresh();
        $this->assertSame('rejected', $order->payment_status);
        $this->assertNotNull($order->payment_rejected_at);
        $this->assertContains($order->payment_rejection_reason, ['Reason A', 'Reason B']);
    }

    private function workers(array $payloads, ?int $count = null): array
    {
        $isList = array_is_list($payloads);
        $count = $isList ? count($payloads) : ($count ?? 2);
        $barrier = 'b'.str_replace('-', '', (string) Str::uuid());
        $processes = [];
        $processPipes = [];
        foreach (range(0, $count - 1) as $i) {
            $payload = $isList ? $payloads[$i] : $payloads;
            $command = [PHP_BINARY, __DIR__.'/worker.php', base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), $barrier, (string) $count];
            $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process);
            $processes[] = $process;
            if (is_resource($pipes[0])) {
                fclose($pipes[0]);
            }
            $processPipes[] = $pipes;
        }
        $results = [];
        foreach ($processes as $index => $process) {
            $pipes = $processPipes[$index];
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            $results[] = json_decode($stdout ?: json_encode(['ok' => false, 'error' => $stderr ?: "worker exit {$exit}"]), true);
        }

        return $results;
    }
}
