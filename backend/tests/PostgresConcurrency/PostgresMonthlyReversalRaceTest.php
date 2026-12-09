<?php

namespace Tests\PostgresConcurrency;

use App\Models\CommercialAuditRecord;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\MonthlyPhase3\Reversal\ReversalHarness;
use Tests\TestCase;

/**
 * Reversal races on REAL PostgreSQL (disposable container only; scenario R8 of docs/billing/SUBSCRIPTION_REVERSAL_SCENARIOS.md): concurrent
 * double reversal and a reversal racing the verification of the renewal payment. Whatever the interleaving, the ledger invariants hold.
 */
class PostgresMonthlyReversalRaceTest extends TestCase
{
    use ReversalHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'));
        if (! Schema::hasTable('payment_worker_barriers')) {
            Schema::create('payment_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownScenario();
        parent::tearDown();
    }

    /**
     * @param  list<array<string, mixed>>  $jobs
     * @return list<array<string, mixed>>
     */
    private function workers(array $jobs): array
    {
        $this->tearDownScenario();                                                  // the workers run on the real clock
        $barrier = 'rev-'.str_replace('-', '', (string) Str::uuid());
        $processes = [];
        foreach ($jobs as $job) {
            $command = [PHP_BINARY, __DIR__.'/monthly_payment_worker.php', base64_encode(json_encode($job, JSON_THROW_ON_ERROR)), $barrier, (string) count($jobs)];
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
            $results[] = json_decode($stdout ?: json_encode(['ok' => false, 'error' => $stderr ?: "worker exit {$exit}"]), true) ?? ['ok' => false, 'error' => 'unparsable: '.$stdout.$stderr];
        }
        DB::table('payment_worker_barriers')->where('barrier', $barrier)->delete();

        return $results;
    }

    public function test_concurrent_double_reversal_reopens_the_invoice_exactly_once(): void
    {
        $this->bootScenario();
        $invoice = $this->issue('2026-03-05 09:00:00');
        [, $payment] = $this->payAndVerify($invoice);

        $jobs = array_fill(0, 4, ['action' => 'reverse', 'payment_id' => (string) $payment->id, 'actor_id' => (string) $this->reverser->id]);
        $results = $this->workers($jobs);

        foreach ($results as $r) {
            $this->assertTrue($r['ok'], json_encode($r));
        }
        $this->assertSame('reversed', $payment->refresh()->status);
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $this->sub->id)->where('status', 'open')->count(), 'the reversed invoice reopened once');
        $this->assertSame('open', $invoice->refresh()->status);
        $this->assertSame(0, SubscriptionPeriod::query()->where('subscription_id', $this->sub->id)->whereNull('voided_at')->count());
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $this->business->id)->where('action', 'subscription_invoice.reopened_after_reversal')->count(), 'one reopen audit row');
        $this->assertLedger('after the double reversal');
    }

    public function test_a_reversal_racing_the_verification_of_the_renewal_payment_leaves_a_consistent_ledger(): void
    {
        $this->bootScenario();
        $first = $this->issue('2026-03-05 09:00:00');
        [, $p1] = $this->payAndVerify($first);
        $renewal = $this->issue('2026-03-30 09:00:00');
        $this->assertNotNull($renewal);
        $p2 = $this->pay($renewal);

        $results = $this->workers([
            ['action' => 'reverse', 'payment_id' => (string) $p1->id, 'actor_id' => (string) $this->reverser->id],
            ['action' => 'verify', 'payment_id' => (string) $p2->id, 'actor_id' => (string) $this->verifier->id, 'amount' => (int) $p2->amount_minor],
        ]);

        foreach ($results as $r) {
            $this->assertTrue($r['ok'], json_encode($r));
            $this->assertContains($r['refused'] ?? null, [null, 'SUBSCRIPTION_REVERSAL_BLOCKED', 'SUBSCRIPTION_INVOICE_NOT_OPEN', 'SUBSCRIPTION_PAYMENT_INVALID_TRANSITION'], json_encode($r));
        }
        $this->assertLessThanOrEqual(1, SubscriptionInvoice::query()->where('subscription_id', $this->sub->id)->where('status', 'open')->count(), 'never two open invoices');
        $live = SubscriptionPeriod::query()->where('subscription_id', $this->sub->id)->whereNull('voided_at')->orderBy('starts_at')->get();
        for ($i = 1; $i < $live->count(); $i++) {
            $this->assertTrue($live[$i]->starts_at >= $live[$i - 1]->ends_at, 'live periods never overlap');
        }
        $this->assertSame(
            SubscriptionPayment::query()->where('business_id', $this->business->id)->where('status', 'verified')->whereNull('reversed_at')->count(),
            $live->count(), 'one live period per collected payment'
        );
        $this->assertLedger('after the reversal/verification race');
    }
}
