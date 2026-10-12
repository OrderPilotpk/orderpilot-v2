<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPaymentReadService;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\BillingAdjustment;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessBillingStatementItem;
use App\Models\CommercialPayment;
use App\Models\CommercialPaymentAllocation;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class PostgresCommercialAccountingConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'));
        if (! Schema::hasTable('commercial_accounting_worker_barriers')) {
            Schema::create('commercial_accounting_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
    }

    public function test_statement_generation_finalization_and_collection_races_are_safe(): void
    {
        $business = $this->business();
        app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage', 'rate_basis_points' => 1000,
            'billable_sources' => ['web'], 'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order', 'currency' => 'PKR', 'effective_from' => now()->subDay(),
        ]);
        $order = $this->order($business);
        app(CommercialOrderBillingService::class)->process($order->id);
        $start = now()->startOfDay();
        $end = $start->copy()->addDay();

        $drafts = $this->workers(['action' => 'draft', 'business_id' => $business->id, 'start' => $start->toIso8601String(), 'end' => $end->toIso8601String()], 2);
        $this->assertTrue(collect($drafts)->every(fn (array $result) => ($result['ok'] ?? false) === true), json_encode($drafts));
        $this->assertSame($drafts[0]['result']['statement_id'], $drafts[1]['result']['statement_id']);

        $statementId = $drafts[0]['result']['statement_id'];
        $finalizations = $this->workers(['action' => 'finalize', 'statement_id' => $statementId], 2);
        $this->assertTrue(collect($finalizations)->every(fn (array $result) => ($result['ok'] ?? false) === true), json_encode($finalizations));
        $this->assertSame($finalizations[0]['result']['statement_id'], $finalizations[1]['result']['statement_id']);

        $collections = $this->workers(['action' => 'collect', 'business_id' => $business->id, 'statement_id' => $statementId, 'amount_minor' => 600], 2);
        $this->assertSame(1, collect($collections)->where('ok', true)->count());
        $this->assertSame(1, collect($collections)->where('ok', false)->count());
        $this->assertSame(600, (int) DB::table('commercial_billing_collections')->where('business_billing_statement_id', $statementId)->sum('amount_minor'));
    }

    public function test_overlapping_statements_cannot_concurrently_claim_the_same_order_entry(): void
    {
        $constraint = DB::selectOne("SELECT conname, pg_get_constraintdef(oid) AS definition
            FROM pg_constraint
            WHERE conrelid = 'business_billing_statement_items'::regclass
              AND contype = 'u'
              AND pg_get_constraintdef(oid) = 'UNIQUE (order_billing_entry_id)'");
        $this->assertNotNull($constraint, 'PostgreSQL statement membership unique constraint was not found.');

        $business = $this->business();
        app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage', 'rate_basis_points' => 1000,
            'billable_sources' => ['web'], 'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order', 'currency' => 'PKR', 'effective_from' => now()->subDay(),
        ]);
        $order = $this->order($business);
        $entry = app(CommercialOrderBillingService::class)->process($order->id);
        $service = app(CommercialStatementService::class);
        $first = $service->generateDraft($business->id, now()->subHours(2), now()->addHours(2));
        $second = $service->generateDraft($business->id, now()->subHour(), now()->addHours(3));

        $finalizations = $this->workers([
            'action' => 'finalize',
            'statement_ids' => [$first->id, $second->id],
        ], 2);

        $this->assertSame(1, collect($finalizations)->where('ok', true)->count(), json_encode($finalizations));
        $this->assertSame(1, collect($finalizations)->where('ok', false)->count(), json_encode($finalizations));
        $this->assertStringContainsString('COMMERCIAL_STATEMENT_ENTRY_ALREADY_CLAIMED', (string) collect($finalizations)->firstWhere('ok', false)['error']);
        $this->assertSame(1, BusinessBillingStatementItem::withoutGlobalScopes()->where('order_billing_entry_id', $entry->id)->count());
        $this->assertSame(1, BusinessBillingStatement::withoutGlobalScopes()->whereIn('id', [$first->id, $second->id])->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)->count());
        $this->assertSame(1, BusinessBillingStatement::withoutGlobalScopes()->whereIn('id', [$first->id, $second->id])->where('statement_status', BusinessBillingStatement::STATUS_OPEN)->count());
    }

    public function test_same_payment_concurrent_verification_creates_one_effective_allocation(): void
    {
        $business = $this->business();
        $statement = $this->finalizedStatement($business, 500);
        $payment = $this->payment($business, 500);

        $results = $this->workers([
            'action' => 'verify_payment',
            'payment_id' => $payment->id,
            'statement_id' => $statement->id,
            'amount_minor' => 500,
        ], 2);

        $this->assertTrue(collect($results)->every(fn (array $result) => ($result['ok'] ?? false) === true), json_encode($results));
        $this->assertSame(1, CommercialPaymentAllocation::withoutGlobalScopes()->where('commercial_payment_id', $payment->id)->count());
        $this->assertSame(500, $statement->fresh()->settled_minor);
        $this->assertSame(0, $statement->fresh()->outstanding_minor);
    }

    public function test_different_payments_cannot_concurrently_overconsume_statement_outstanding(): void
    {
        $business = $this->business();
        $statement = $this->finalizedStatement($business, 500);
        $first = $this->payment($business, 400);
        $second = $this->payment($business, 400);

        $results = $this->workers([
            'action' => 'verify_payment',
            'payment_ids' => [$first->id, $second->id],
            'statement_id' => $statement->id,
            'amount_minor' => 400,
        ], 2);

        $this->assertSame(1, collect($results)->where('ok', true)->count(), json_encode($results));
        $this->assertSame(1, collect($results)->where('ok', false)->count(), json_encode($results));
        $this->assertStringContainsString('COMMERCIAL_PAYMENT_OVERALLOCATION', (string) collect($results)->firstWhere('ok', false)['error']);
        $this->assertSame(400, $statement->fresh()->settled_minor);
        $this->assertSame(100, $statement->fresh()->outstanding_minor);
        $this->assertSame(1, CommercialPayment::withoutGlobalScopes()->whereIn('id', [$first->id, $second->id])->where('status', CommercialPayment::STATUS_VERIFIED)->count());
        $this->assertSame(1, CommercialPayment::withoutGlobalScopes()->whereIn('id', [$first->id, $second->id])->where('status', CommercialPayment::STATUS_PENDING)->count());
    }

    public function test_postgres_payment_search_casts_uuid_safely(): void
    {
        $business = $this->business();
        $payment = $this->payment($business, 100);

        $page = app(CommercialPaymentReadService::class)->adminPayments(['search' => substr($payment->id, 0, 8)]);

        $this->assertTrue(collect($page->items())->contains(fn (array $row): bool => $row['id'] === $payment->id));
    }

    public function test_concurrent_statement_finalization_and_entry_adjustment_race_preserves_freeze_invariant(): void
    {
        $business = $this->business();
        app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage', 'rate_basis_points' => 1000,
            'billable_sources' => ['web'], 'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order', 'currency' => 'PKR', 'effective_from' => now()->subDay(),
        ]);
        $order = $this->order($business);
        $entry = app(CommercialOrderBillingService::class)->process($order->id);

        $start = now()->subHours(2);
        $end = now()->addHours(2);
        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);

        $finalizePayload = [
            'action' => 'finalize',
            'statement_id' => $statement->id,
        ];
        $adjustmentPayload = [
            'action' => 'add_adjustment',
            'business_id' => $business->id,
            'order_billing_entry_id' => $entry->id,
            'amount_minor' => -200,
            'reason' => 'Concurrent race discount',
        ];

        $results = $this->workers([$finalizePayload, $adjustmentPayload], 2);

        $finalizeResult = $results[0];
        $adjustmentResult = $results[1];

        $this->assertTrue($finalizeResult['ok'] ?? false, 'Statement finalization failed: '.json_encode($finalizeResult));
        $finalized = $statement->fresh();
        $this->assertSame(BusinessBillingStatement::STATUS_FINALIZED, $finalized->statement_status);

        $adjustmentRecord = BillingAdjustment::withoutGlobalScopes()
            ->where('order_billing_entry_id', $entry->id)
            ->where('amount_minor', -200)
            ->first();

        // Exactly one of two valid outcomes must hold:
        // Outcome A: Adjustment committed first, then statement finalized including it.
        // Outcome B: Finalization committed first, then adjustment was rejected with COMMERCIAL_STATEMENT_FROZEN.
        if (($adjustmentResult['ok'] ?? false) === true) {
            $this->assertNotNull($adjustmentRecord);
            $this->assertSame(-200, (int) $finalized->adjustments_minor);
            $this->assertSame((int) $entry->fee_amount_minor - 200, (int) $finalized->final_payable_minor);
        } else {
            $this->assertNull($adjustmentRecord, 'Late adjustment was created despite worker reporting failure.');
            $this->assertStringContainsString('COMMERCIAL_STATEMENT_FROZEN', (string) ($adjustmentResult['error'] ?? ''));
            $this->assertSame(0, (int) $finalized->adjustments_minor);
            $this->assertSame((int) $entry->fee_amount_minor, (int) $finalized->final_payable_minor);
        }

        // Invariant: Impossible state (finalized statement excludes adjustment, yet adjustment exists) must never occur.
        $this->assertFalse(
            $finalized->adjustments_minor !== -200 && $adjustmentRecord !== null,
            'INVARIANT VIOLATION: Adjustment was created but excluded from finalized statement totals.'
        );
    }

    private function workers(array $payload, int $count): array
    {
        $barrier = 'accounting-'.str_replace('-', '', (string) Str::uuid());
        $processes = [];
        $pipesByProcess = [];
        $isList = array_is_list($payload);
        foreach (range(0, $count - 1) as $index) {
            $workerPayload = $isList ? $payload[$index] : $payload;
            if (isset($payload['statement_ids'][$index])) {
                $workerPayload['statement_id'] = $payload['statement_ids'][$index];
            }
            if (isset($payload['payment_ids'][$index])) {
                $workerPayload['payment_id'] = $payload['payment_ids'][$index];
            }
            unset($workerPayload['statement_ids']);
            unset($workerPayload['payment_ids']);
            $command = [PHP_BINARY, __DIR__.'/commercial_accounting_worker.php', base64_encode(json_encode($workerPayload, JSON_THROW_ON_ERROR)), $barrier, (string) $count];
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
        DB::table('commercial_accounting_worker_barriers')->where('barrier', $barrier)->delete();

        return $results;
    }

    private function business(): Business
    {
        return Business::create(['name' => 'PG Accounting '.uniqid(), 'slug' => 'pg-accounting-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved']);
    }

    private function order(Business $business): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'PG Accounting Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'PG-ACC-'.uniqid(), 'status' => 'completed', 'fulfillment_type' => 'delivery', 'subtotal' => '100.00', 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => '100.00', 'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => 'web', 'is_test' => false, 'placed_at' => now()->subHour(), 'completed_at' => now()]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Pizza', 'unit_price' => '100.00', 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => '100.00']);

        return $order->fresh('items');
    }

    private function finalizedStatement(Business $business, int $amountMinor): BusinessBillingStatement
    {
        return BusinessBillingStatement::withoutGlobalScopes()->create([
            'business_id' => $business->id,
            'statement_number' => 'PG-PAY-'.uniqid(),
            'period_start' => now()->subDays(2),
            'period_end' => now()->subDay(),
            'billable_orders' => 0,
            'eligible_order_value_minor' => 0,
            'gross_fee_minor' => 0,
            'adjustments_minor' => $amountMinor,
            'final_payable_minor' => $amountMinor,
            'settled_minor' => 0,
            'outstanding_minor' => $amountMinor,
            'currency' => 'PKR',
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => BusinessBillingStatement::COLLECTION_UNPAID,
            'entry_snapshot' => [],
            'finalized_at' => now(),
            'due_at' => now()->addWeek(),
            'finalized_by_type' => 'user',
            'finalized_by_id' => 'pg-admin',
        ]);
    }

    private function payment(Business $business, int $amountMinor): CommercialPayment
    {
        return app(CommercialPaymentService::class)->submit($business->id, [
            'amount_minor' => $amountMinor,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'external_reference' => 'PG-PAYMENT-'.uniqid(),
        ], 'pg-owner');
    }
}
