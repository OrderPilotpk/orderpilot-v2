<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\Subscriptions\FeatureGrantService;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionPaymentService;
use App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionReconciliationService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionLedgerInvariants;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentException;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\MonthlyPhase3\Reversal\ReversalHarness;
use Tests\Support\LockOrderRecorder;
use Tests\TestCase;

/**
 * Lock-order verification on REAL PostgreSQL (disposable container only; docs/billing/LOCK_ORDER_VERIFICATION.md).
 * The documented order is business -> advisory reference lock -> subscription -> invoice -> payment -> exception/grant (-> counter leaf).
 * 1. The recorder is proven to see violations and advisory locks (so a green run means something).
 * 2. Every monthly flow runs once with the recorder on, and every observed transaction must follow the order.
 * 3. Several processes run a seeded random mix of all flows against the same restaurants; each records its own transactions, and the run
 *    must produce zero PostgreSQL deadlocks (40P01), zero order violations and a clean ledger afterwards.
 */
class PostgresMonthlyLockOrderTest extends TestCase
{
    use ReversalHarness;

    private LockOrderRecorder $recorder;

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
        $this->recorder = new LockOrderRecorder;
    }

    protected function tearDown(): void
    {
        $this->recorder->stop();
        $this->tearDownScenario();
        parent::tearDown();
    }

    public function test_the_recorder_detects_an_inverted_order_and_sees_advisory_locks(): void
    {
        $this->bootScenario();
        $this->recorder->start();
        DB::transaction(function () {
            SubscriptionInvoice::query()->where('subscription_id', $this->sub->id)->lockForUpdate()->get();
            BusinessSubscription::query()->whereKey($this->sub->id)->lockForUpdate()->first();              // subscription AFTER invoice
        });
        $this->assertNotSame([], $this->recorder->violations(), 'an inverted order must be reported');

        $this->recorder->reset();
        DB::transaction(function () {
            Business::query()->whereKey($this->business->id)->lockForUpdate()->first();
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['lock-order-self-test']);
            BusinessSubscription::query()->whereKey($this->sub->id)->lockForUpdate()->first();
        });
        $this->assertSame([], $this->recorder->violations());
        $this->assertSame([['business', 'reference', 'subscription']], $this->recorder->sequences());
    }

    public function test_every_monthly_flow_follows_the_documented_lock_order(): void
    {
        $this->bootScenario();
        $payments = app(SubscriptionPaymentService::class);
        $recon = app(SubscriptionReconciliationService::class);
        $subs = app(SubscriptionService::class);
        $invoices = app(SubscriptionInvoiceService::class);
        $flows = [];
        $run = function (string $name, callable $fn) use (&$flows): void {
            $this->recorder->reset();
            $this->recorder->start();
            try {
                $fn();
            } finally {
                $this->recorder->stop();
            }
            $this->assertSame([], $this->recorder->violations(), "flow {$name}");
            $flows[$name] = $this->recorder->sequences();
        };

        $invoice = null;
        $payment = null;
        $run('issue invoice', function () use (&$invoice) {
            $invoice = $this->issue('2026-03-05 09:00:00') ?? $this->openInvoice();
        });
        $this->assertNotNull($invoice);
        $run('submit payment', function () use (&$payment, $invoice) {
            $payment = $this->pay($invoice);
        });
        $run('reject payment', function () use ($payments, &$payment) {
            $payments->reject((string) $payment->id, 'wrong proof', (string) $this->verifier->id);
        });
        $run('submit again', function () use (&$payment, $invoice) {
            $payment = $this->pay($invoice->refresh());
        });
        $run('verify payment', function () use (&$payment) {
            $payment = $this->verifyPayment($payment);
        });
        $run('reverse payment', function () use (&$payment) {
            $payment = $this->reversePayment($payment);
        });
        $reopened = $this->openInvoice();
        $this->assertNotNull($reopened, 'the reversal reopened the invoice');
        $run('pay and verify the reopened invoice', function () use ($reopened) {
            $this->payAndVerify($reopened);
        });
        $run('renewal issue', function () {
            $this->issue('2026-03-30 09:00:00');
        });
        $run('void open invoice', function () use ($invoices) {
            $open = $this->openInvoice();
            if ($open) {
                $invoices->voidOpenInvoice((string) $open->id, (string) $this->verifier->id, 'issued in error');
            }
        });
        $run('reactivation invoice', function () use ($invoices) {
            $invoices->issueReactivationInvoice((string) $this->sub->id, (string) $this->verifier->id, 'customer returns', CarbonImmutable::now()->addDays(40));
        });
        $run('exception open', function () use ($recon, &$exception) {
            $exception = $recon->open(['business_id' => (string) $this->business->id, 'kind' => 'unmatched_receipt', 'amount_minor' => 777000, 'reason' => 'lock order', 'payment_method' => 'bank_transfer', 'reference' => 'LOCKORDER-'.Str::random(8)], (string) $this->verifier->id);
        });
        $run('exception refund request', function () use ($recon, &$exception) {
            $recon->resolve((string) $exception->id, 'refund', ['payment_method' => 'bank_transfer', 'reference' => 'LOCKRFD-'.Str::random(8)], (string) $this->verifier->id);
        });
        $run('exception confirm refund', function () use ($recon, &$exception) {
            $recon->confirmRefund((string) $exception->id, (string) $this->reverser->id);
        });
        $run('exception dismiss', function () use ($recon) {
            $e = $recon->open(['business_id' => (string) $this->business->id, 'kind' => 'unmatched_receipt', 'amount_minor' => 1000, 'reason' => 'dismiss me'], (string) $this->verifier->id);
            $recon->resolve((string) $e->id, 'dismiss', ['reason' => 'noise'], (string) $this->verifier->id);
        });
        $run('exception link', function () use ($recon) {
            $open = $this->openInvoice();
            $e = $recon->open(['business_id' => (string) $this->business->id, 'kind' => 'unmatched_receipt', 'amount_minor' => (int) ($open?->amount_minor ?? 1), 'reason' => 'link me', 'payment_method' => 'bank_transfer', 'reference' => 'LOCKLINK-'.Str::random(8)], (string) $this->verifier->id);
            if ($open) {
                $recon->resolve((string) $e->id, 'link', ['invoice_id' => (string) $open->id], (string) $this->verifier->id);
            }
        });
        $run('complimentary period', function () use ($subs) {
            $subs->grantComplimentary((string) $this->sub->id, 1, 'goodwill', (string) $this->verifier->id);
        });
        $run('schedule plan change', function () {
            $this->scheduleV2('2026-12-05 09:00:00', 650000);
        });
        $run('cancel scheduled change', function () use ($subs) {
            $subs->cancelScheduledPlanChange((string) $this->sub->id, 'changed mind', (string) $this->verifier->id);
        });
        $run('grant and revoke feature', function () {
            $grants = app(FeatureGrantService::class);
            $grant = $grants->grant($this->business, 'analytics', 'trial of analytics', CarbonImmutable::now()->addDays(5), (string) $this->verifier->id);
            $grants->revoke($this->business, (string) $grant->id, 'done', (string) $this->verifier->id);
        });
        $run('reconcile command', function () {
            Artisan::call('subscriptions:reconcile');
        });
        $run('payment for a cancelled subscription becomes an exception', function () use ($subs) {
            $subs->cancelImmediately((string) $this->sub->id, 'closing', (string) $this->verifier->id);
        });

        $classes = array_unique(array_merge(...array_merge(...array_values($flows))));
        foreach (['business', 'subscription', 'invoice', 'payment', 'exception', 'reference'] as $class) {
            $this->assertContains($class, $classes, "the flows exercised a {$class} lock");
        }
        $this->assertSame([], SubscriptionLedgerInvariants::violations((string) $this->sub->id));
    }

    /**
     * @return array{business_id: string, subscription_id: string}
     */
    private function stressTarget(): array
    {
        $this->bootScenario();
        $this->tearDownScenario();                                                    // workers run on the real clock

        return ['business_id' => (string) $this->business->id, 'subscription_id' => (string) $this->sub->id];
    }

    public function test_interleaved_mixed_operations_produce_no_deadlock_and_keep_the_ledger_clean(): void
    {
        $targets = [$this->stressTarget(), $this->stressTarget(), $this->stressTarget()];
        $admins = [(string) $this->verifier->id, (string) $this->reverser->id, (string) User::factory()->create(['is_superadmin' => true])->id];
        $deadlocksBefore = (int) DB::table('pg_stat_database')->where('datname', 'orderpilot_concurrency_test')->value('deadlocks');
        $barrier = 'lock-'.str_replace('-', '', (string) Str::uuid());
        $workers = 5;
        $processes = [];
        foreach (range(1, $workers) as $i) {
            $payload = ['seed' => 9100 + $i, 'iterations' => 150, 'targets' => $targets, 'admins' => $admins, 'owner_id' => (string) $this->owner->id];
            $command = [PHP_BINARY, __DIR__.'/lock_order_worker.php', base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), $barrier, (string) $workers];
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
            $results[] = json_decode($stdout ?: '{}', true) ?? ['ok' => false, 'errors' => ['unparsable: '.$stdout.$stderr.' exit '.$exit]];
            if ($stdout === '') {
                $results[count($results) - 1] = ['ok' => false, 'errors' => ['worker exit '.$exit.': '.$stderr]];
            }
        }
        DB::table('payment_worker_barriers')->where('barrier', $barrier)->delete();

        $operations = 0;
        $transactions = 0;
        foreach ($results as $r) {
            $this->assertSame([], $r['errors'] ?? ['missing result'], 'worker errors: '.json_encode($r));
            $this->assertSame(0, $r['deadlocks'] ?? -1, 'a deadlock was raised: '.json_encode($r));
            $this->assertSame([], $r['violations'] ?? ['missing'], 'lock-order violations: '.json_encode($r['violations'] ?? null));
            $operations += array_sum($r['counts'] ?? []);
            $transactions += (int) ($r['transactions'] ?? 0);
        }
        $this->assertSame($workers * 150, $operations);
        $this->assertGreaterThan(100, $transactions, 'the run must have exercised many transactions');
        $this->assertSame($deadlocksBefore, (int) DB::table('pg_stat_database')->where('datname', 'orderpilot_concurrency_test')->value('deadlocks'), 'PostgreSQL itself recorded no deadlock');
        foreach ($targets as $t) {
            $this->assertSame([], SubscriptionLedgerInvariants::violations($t['subscription_id']), 'ledger invariants after the stress run');
        }
        fwrite(STDERR, "\n[lock-order stress] ".$workers.' workers, '.$operations.' operations, '.$transactions.' recorded transactions, outcomes '.json_encode(array_map(fn ($r) => $r['refused'] ?? [], $results))."\n");
    }
}
