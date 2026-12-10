<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Models\SubscriptionInvoice;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\MonthlyPhase3\Invoices\InvoiceFixtures;
use Tests\TestCase;

/**
 * Monthly billing Phase 3 invoices on REAL PostgreSQL (disposable container only): concurrent issuance of the same invoice yields one
 * invoice, concurrent issuance for different subscriptions yields unique numbers, and the invoice guards hold on every write path.
 */
class PostgresMonthlyInvoiceIssuanceTest extends TestCase
{
    use InvoiceFixtures;

    private const NOW = '2027-03-26 00:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'));
        config(['commercial_billing.subscription.invoice_lead_days' => 7]);
        if (! Schema::hasTable('invoice_worker_barriers')) {
            Schema::create('invoice_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
    }

    private function renewing(): string
    {
        $sub = $this->subscription($this->makeBusiness(), $this->plan());
        $this->period($sub, '2027-03-01 00:00:00', '2027-04-01 00:00:00');

        return $sub->id;
    }

    /** @return list<array<string, mixed>> */
    private function workers(array $jobs): array
    {
        $barrier = 'inv-'.str_replace('-', '', (string) Str::uuid());
        $processes = [];
        foreach ($jobs as $job) {
            $command = [PHP_BINARY, __DIR__.'/invoice_worker.php', base64_encode(json_encode($job, JSON_THROW_ON_ERROR)), $barrier, (string) count($jobs)];
            $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }
        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            $results[] = json_decode($stdout ?: json_encode(['ok' => false, 'error' => $stderr ?: "worker exit {$exit}"]), true);
        }
        DB::table('invoice_worker_barriers')->where('barrier', $barrier)->delete();

        return $results;
    }

    public function test_concurrent_issuance_for_one_subscription_produces_exactly_one_invoice(): void
    {
        $subscriptionId = $this->renewing();
        $results = collect($this->workers(array_fill(0, 8, ['subscription_id' => $subscriptionId, 'now' => self::NOW])));

        $this->assertTrue($results->every(fn ($r) => $r['ok'] === true), json_encode($results->all()));
        $this->assertSame(1, $results->where('issued', true)->count(), 'exactly one worker issues');
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $subscriptionId)->count());
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $subscriptionId)->where('status', 'open')->count());
    }

    public function test_concurrent_issuance_for_different_subscriptions_gives_unique_numbers(): void
    {
        $ids = array_map(fn () => $this->renewing(), range(1, 8));
        $results = collect($this->workers(array_map(fn ($id) => ['subscription_id' => $id, 'now' => self::NOW], $ids)));

        $this->assertTrue($results->every(fn ($r) => $r['ok'] === true && $r['issued'] === true), json_encode($results->all()));
        $numbers = $results->pluck('number');
        $this->assertCount(8, $numbers->unique(), 'no duplicate invoice numbers');
        $this->assertTrue($numbers->every(fn ($n) => preg_match('/^OPS-202703-\d{6}$/', $n) === 1));
        $sequence = $numbers->map(fn ($n) => (int) substr($n, -6))->sort()->values();
        $this->assertSame($sequence->first() + 7, $sequence->last(), 'sequential without gaps when nothing rolls back');
        $this->assertSame((int) $sequence->last(), (int) DB::table('subscription_invoice_counters')->where('period_key', '202703')->value('last_number'));
    }

    public function test_the_database_refuses_a_second_open_invoice_and_every_edit_of_an_issued_one(): void
    {
        $subscriptionId = $this->renewing();
        $invoice = app(SubscriptionInvoiceService::class)->issueDue($subscriptionId, $this->at(self::NOW));

        $refused = function (callable $write, string $why, string $needle): void {
            DB::beginTransaction();
            try {
                $write();
                $this->fail("{$why}: accepted");
            } catch (QueryException $e) {
                $this->assertStringContainsString($needle, $e->getMessage(), $why);
            } finally {
                DB::rollBack();
            }
        };
        $copy = fn (array $over) => DB::table('subscription_invoices')->insert(array_merge((array) DB::table('subscription_invoices')->where('id', $invoice->id)->first(), ['id' => (string) Str::uuid()], $over));
        $refused(fn () => $copy(['invoice_number' => 'OPS-PG-1', 'issue_key' => 'pg-other-key']), 'second open invoice', 'subscription_invoices_one_open');
        $refused(fn () => $copy(['invoice_number' => 'OPS-PG-2', 'issue_key' => 'pg-other-key-2', 'status' => 'paid']), 'second live invoice for the same period', 'subscription_invoices_one_per_period');
        $refused(fn () => $copy(['issue_key' => 'pg-other-key-3', 'status' => 'void']), 'duplicate invoice number', 'subscription_invoices_invoice_number_unique');
        $refused(fn () => DB::table('subscription_invoices')->where('id', $invoice->id)->update(['amount_minor' => 1]), 'amount edit', 'SUBSCRIPTION_INVOICE_IMMUTABLE');
        $refused(fn () => DB::table('subscription_invoices')->where('id', $invoice->id)->update(['plan_snapshot' => '{"name":"x"}']), 'snapshot edit', 'SUBSCRIPTION_INVOICE_IMMUTABLE');
        $refused(fn () => DB::table('subscription_invoices')->where('id', $invoice->id)->delete(), 'delete', 'SUBSCRIPTION_INVOICE_IMMUTABLE');
    }

    public function test_a_reversal_reopens_the_same_invoice_and_supersedes_the_later_one_on_postgresql(): void
    {
        $service = app(SubscriptionInvoiceService::class);
        $sub = $this->subscription($this->makeBusiness(), $this->plan());
        $this->period($sub, '2027-03-01 00:00:00', '2027-04-01 00:00:00');
        $invoice = $service->issueDue($sub->id, $this->at(self::NOW));
        $payment = $this->verify($this->pendingPayment($invoice), '2027-03-27 00:00:00');
        $this->period($sub, '2027-04-01 00:00:00', '2027-05-01 00:00:00', $payment);
        $next = $service->issueDue($sub->id, $this->at('2027-04-25 00:00:00'));
        $this->assertNotNull($next);
        $this->reverse($payment, '2027-04-26 00:00:00');

        \App\Models\SubscriptionPeriod::query()->where('subscription_payment_id', $payment->id)->update(['voided_at' => $this->at('2027-04-26 00:00:00'), 'void_reason' => 'payment reversed']);
        $outcome = DB::transaction(fn () => $service->reopenAfterReversal($payment->refresh()));

        $this->assertSame('reopened_superseding', $outcome->action);
        $this->assertSame('open', $invoice->refresh()->status, 'the reversed invoice itself comes back');
        $this->assertSame('void', $next->refresh()->status, 'the later unpaid invoice is superseded');
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->where('status', 'open')->count());
    }
}
