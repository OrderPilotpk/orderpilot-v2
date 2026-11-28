<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\Access\CommercialAccessLifecycle;
use App\Domain\CommercialBilling\Access\CommercialFinanceIncidentService;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Models\Business;
use App\Models\BusinessCommercialAccessState;
use App\Models\BusinessCommercialAccessTransition;
use App\Models\CommercialFinanceIncident;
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
 * Phase 7 on real PostgreSQL: commercial access transitions are serialized per restaurant (row lock on its state row, unique
 * business + sequence), the negative-wallet incident is opened once (partial unique index), and simultaneous top-ups, top-up
 * reversals, order holds and scheduled reconciliations always end in the state the final wallet implies — with the ledger
 * intact. The lifecycle is switched on only inside these processes, with the PROPOSED 72 hours as a test value.
 * Run with: php vendor/bin/phpunit -c phpunit.pgsql.xml --filter PostgresCommercialAccessLifecycleConcurrencyTest
 *
 * The suites share one database without refresh: every restaurant is unique to the run.
 */
class PostgresCommercialAccessLifecycleConcurrencyTest extends TestCase
{
    private const LIFECYCLE = [
        'commercial_billing.prepaid_enabled' => true, 'commercial_billing.payg_commission_v2' => true,
        'commercial_billing.access_lifecycle.mode' => 'enforce', 'commercial_billing.access_lifecycle.grace_hours' => 72,
    ];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');
        $this->assertTrue(Schema::hasTable('business_commercial_access_transitions'), 'Run the migrations on the disposable database first.');
        if (! Schema::hasTable('wallet_worker_barriers')) {
            Schema::create('wallet_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
        config(self::LIFECYCLE);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    public function test_eight_parallel_reconciliations_record_exactly_one_transition(): void
    {
        $business = $this->restaurant();

        $results = collect($this->workers(array_fill(0, 8, ['action' => 'reconcile_access', 'business_id' => (string) $business->id, 'config' => self::LIFECYCLE])));

        $this->assertTrue($results->every(fn (array $r) => $r['ok'] === true), json_encode($results->all()));
        $this->assertSame(1, $results->whereNotNull('result.transition_id')->count(), 'one worker records it, seven find nothing to change');
        $transition = BusinessCommercialAccessTransition::query()->where('business_id', $business->id)->sole();
        $this->assertSame(['healthy', 'grace', 1], [$transition->from_state, $transition->to_state, $transition->sequence]);
        $this->assertSame([BusinessCommercialAccessState::GRACE, 1], [$this->state($business)->state, $this->state($business)->sequence]);
    }

    public function test_a_top_up_racing_order_holds_and_reconciliations_ends_in_the_state_the_final_wallet_implies(): void
    {
        $business = $this->restaurant();
        $this->seedPaused($business);
        $topUp = $this->pendingTopUp($business, 100_000);
        $orders = array_map(fn () => $this->rawOrder($business, '500.00'), range(1, 3)); // PKR 25 commission each

        $jobs = [['action' => 'verify_topup', 'topup_id' => $topUp, 'admin_id' => (string) $this->admin->id, 'config' => self::LIFECYCLE]];
        foreach ($orders as $order) {
            $jobs[] = ['action' => 'reserve_order', 'order_id' => (string) $order->id, 'config' => self::LIFECYCLE];
        }
        foreach (range(1, 4) as $i) {
            $jobs[] = ['action' => 'reconcile_access', 'business_id' => (string) $business->id, 'config' => self::LIFECYCLE];
        }
        $results = collect($this->workers($jobs));

        $this->assertTrue($results->first()['ok'], json_encode($results->all()));
        // A hold that raced ahead of the credit is refused alone (insufficient funds); none can overspend.
        $this->assertTrue($results->where('ok', false)->every(fn (array $r) => str_contains((string) $r['error'], 'insufficient') || str_contains((string) $r['class'], 'Insufficient')), json_encode($results->all()));
        $summary = app(WalletService::class)->summary((string) $business->id);
        $held = (int) WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->where('status', 'active')->sum('amount_minor');
        $this->assertSame([100_000, $held, 100_000 - $held], [$summary['balance_minor'], $summary['reserved_minor'], $summary['available_minor']]);
        $this->assertTrue(app(WalletService::class)->verifyIntegrity((string) $business->id)['ok']);

        // Funded now: healthy, recorded once, by whichever trigger came first; the history is contiguous.
        app(CommercialAccessLifecycle::class)->reconcile((string) $business->id, CommercialAccessLifecycle::TRIGGER_MANUAL);
        $this->assertSame(BusinessCommercialAccessState::HEALTHY, $this->state($business)->state);
        $transitions = BusinessCommercialAccessTransition::query()->where('business_id', $business->id)->orderBy('sequence')->get();
        $this->assertSame(range(1, $transitions->count()), $transitions->pluck('sequence')->all());
        $this->assertSame(1, $transitions->where('from_state', 'paused')->where('to_state', 'healthy')->count(), json_encode($transitions->toArray()));
        $this->assertSame('healthy', $transitions->last()->to_state);
    }

    public function test_parallel_top_up_reversals_and_reconciliations_open_exactly_one_finance_incident(): void
    {
        $business = $this->restaurant();
        $topUp = $this->pendingTopUp($business, 50_000);
        app(WalletTopUpService::class)->verify($topUp, (string) $this->admin->id);
        $source = (string) Str::uuid();
        app(WalletService::class)->reserve((string) $business->id, 30_000, WalletService::SOURCE_ORDER, $source, 'pg-hold-'.$source);
        app(WalletService::class)->settle((string) $business->id, WalletService::SOURCE_ORDER, $source, 30_000, 'pg-settle-'.$source);

        $jobs = array_fill(0, 3, ['action' => 'reverse_topup', 'topup_id' => $topUp, 'admin_id' => (string) $this->admin->id, 'config' => self::LIFECYCLE]);
        foreach (range(1, 5) as $i) {
            $jobs[] = ['action' => 'reconcile_access', 'business_id' => (string) $business->id, 'config' => self::LIFECYCLE];
        }
        $results = collect($this->workers($jobs));

        $this->assertTrue($results->every(fn (array $r) => $r['ok'] === true), json_encode($results->all()));
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'reversal')->count(), 'reversed once');
        $this->assertSame(-30_000, app(WalletService::class)->summary((string) $business->id)['balance_minor']);
        $incident = CommercialFinanceIncident::query()->where('business_id', $business->id)->sole();
        $this->assertSame(['open', -30_000], [$incident->status(), $incident->opening_balance_minor]);
        $this->assertSame(BusinessCommercialAccessState::GRACE, $this->state($business)->state);
        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('created_at', '>', $incident->opened_at)->whereNotIn('type', ['reversal'])->count(), 'nothing is charged to recover the debt');

        // A second burst of reconciliations changes nothing.
        $this->workers(array_fill(0, 4, ['action' => 'reconcile_access', 'business_id' => (string) $business->id, 'config' => self::LIFECYCLE]));
        $this->assertSame(1, CommercialFinanceIncident::query()->where('business_id', $business->id)->count());
        $this->assertTrue(app(WalletService::class)->verifyIntegrity((string) $business->id)['ok']);
    }

    public function test_simultaneous_verified_top_ups_recover_a_paused_restaurant_exactly_once(): void
    {
        $business = $this->restaurant();
        $this->seedPaused($business);
        $a = $this->pendingTopUp($business, 60_000);
        $b = $this->pendingTopUp($business, 40_000);

        $jobs = [
            ['action' => 'verify_topup', 'topup_id' => $a, 'admin_id' => (string) $this->admin->id, 'config' => self::LIFECYCLE],
            ['action' => 'verify_topup', 'topup_id' => $b, 'admin_id' => (string) $this->admin->id, 'config' => self::LIFECYCLE],
        ];
        foreach (range(1, 4) as $i) {
            $jobs[] = ['action' => 'reconcile_access', 'business_id' => (string) $business->id, 'config' => self::LIFECYCLE];
        }
        $results = collect($this->workers($jobs));

        $this->assertTrue($results->every(fn (array $r) => $r['ok'] === true), json_encode($results->all()));
        $this->assertSame(100_000, app(WalletService::class)->summary((string) $business->id)['balance_minor']);
        $transitions = BusinessCommercialAccessTransition::query()->where('business_id', $business->id)->orderBy('sequence')->get();
        $this->assertSame([['paused', 'healthy']], $transitions->map(fn ($t) => [$t->from_state, $t->to_state])->all(), 'one recovery, no flapping');
        $this->assertSame(1, $this->state($business)->sequence);
        $fresh = $business->fresh();
        $this->assertSame([$business->trial_started_at->toIso8601String(), $business->trial_ends_at->toIso8601String()], [$fresh->trial_started_at->toIso8601String(), $fresh->trial_ends_at->toIso8601String()], 'the trial is never restarted');
    }

    /** Review P1-a: while the wallet is negative, parallel resolutions are all refused; parallel acknowledgements record one. */
    public function test_parallel_resolutions_while_negative_are_refused_and_the_incident_stays_outstanding(): void
    {
        $business = $this->restaurant();
        [$incident] = $this->negativeIncident($business);
        $admin = (string) $this->admin->id;
        $jobs = array_merge(
            array_fill(0, 4, ['action' => 'resolve_incident', 'incident_id' => $incident->id, 'reason' => 'Close it now', 'admin_id' => $admin, 'config' => self::LIFECYCLE]),
            array_fill(0, 3, ['action' => 'acknowledge_incident', 'incident_id' => $incident->id, 'note' => 'Owner contacted', 'admin_id' => $admin, 'config' => self::LIFECYCLE]),
            array_fill(0, 2, ['action' => 'reconcile_access', 'business_id' => (string) $business->id, 'config' => self::LIFECYCLE]),
        );
        $results = collect($this->workers($jobs));

        $resolves = $results->slice(0, 4);
        $this->assertTrue($resolves->every(fn (array $r) => $r['ok'] === false && str_contains((string) $r['error'], 'FINANCE_INCIDENT_NOT_CLEARED')), json_encode($results->all()));
        $acks = $results->slice(4, 3);
        $this->assertTrue($acks->every(fn (array $r) => $r['ok'] === true), json_encode($results->all()));
        $this->assertSame([1, 2], [$acks->where('result.replayed', false)->count(), $acks->where('result.replayed', true)->count()]);
        $fresh = $incident->fresh();
        $this->assertSame(['acknowledged', true, null], [$fresh->status(), $fresh->outstanding(), $fresh->resolved_at]);
        $this->assertSame(1, CommercialFinanceIncident::query()->where('business_id', $business->id)->count());
        $this->assertSame(1, CommercialFinanceIncident::query()->where('business_id', $business->id)->whereNull('cleared_at')->whereNull('resolved_at')->count(), 'still outstanding and unresolved');
    }

    /** Review P1-a: partial top-ups racing resolutions — a resolution can only ever land after the clearing. */
    public function test_partial_top_ups_racing_resolutions_resolve_only_after_clearance(): void
    {
        $business = $this->restaurant();
        [$incident] = $this->negativeIncident($business); // -30,000
        $a = $this->pendingTopUp($business, 20_000);
        $b = $this->pendingTopUp($business, 20_000);
        $admin = (string) $this->admin->id;
        $jobs = [
            ['action' => 'verify_topup', 'topup_id' => $a, 'admin_id' => $admin, 'config' => self::LIFECYCLE],
            ['action' => 'verify_topup', 'topup_id' => $b, 'admin_id' => $admin, 'config' => self::LIFECYCLE],
        ];
        foreach (range(1, 4) as $i) {
            $jobs[] = ['action' => 'resolve_incident', 'incident_id' => $incident->id, 'reason' => 'Covered by top-ups', 'admin_id' => $admin, 'config' => self::LIFECYCLE];
        }
        $jobs[] = ['action' => 'reconcile_access', 'business_id' => (string) $business->id, 'config' => self::LIFECYCLE];
        $jobs[] = ['action' => 'reconcile_access', 'business_id' => (string) $business->id, 'config' => self::LIFECYCLE];
        $results = collect($this->workers($jobs));

        $this->assertTrue($results->slice(0, 2)->every(fn (array $r) => $r['ok'] === true), json_encode($results->all()));
        $resolves = $results->slice(2, 4);
        $this->assertTrue($resolves->every(fn (array $r) => $r['ok'] === true || str_contains((string) $r['error'], 'FINANCE_INCIDENT_NOT_CLEARED')), json_encode($results->all()));
        $this->assertLessThanOrEqual(1, $resolves->where('ok', true)->where('result.replayed', false)->count(), 'at most one real resolution');
        $this->assertSame(10_000, app(WalletService::class)->summary((string) $business->id)['balance_minor']);

        $fresh = $incident->fresh();
        $this->assertNotNull($fresh->cleared_at);
        $crossing = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'credit')->where('balance_after_minor', '>=', 0)
            ->whereRaw('(balance_after_minor - balance_delta_minor) < 0')->sole();
        $this->assertSame([(string) $crossing->id, CommercialFinanceIncident::CAUSE_IDENTIFIED, 10_000], [(string) $fresh->clearing_wallet_transaction_id, $fresh->clearing_cause, $fresh->clearing_balance_minor], 'the credit that crossed zero, not the other one');
        if ($fresh->resolved_at !== null) {
            $this->assertTrue($fresh->resolved_at->greaterThanOrEqualTo($fresh->cleared_at), 'never resolved before clearance');
        }

        // Eventually resolvable; the same resolution replays and a different one conflicts.
        $final = app(CommercialFinanceIncidentService::class)->resolve($incident->id, 'Covered by top-ups', $admin);
        $this->assertSame('resolved', $final['incident']->status());
        try {
            app(CommercialFinanceIncidentService::class)->resolve($incident->id, 'A different reason', $admin);
            $this->fail('a second, different resolution must conflict');
        } catch (CommercialAccountingException $exception) {
            $this->assertStringStartsWith('FINANCE_INCIDENT_ALREADY_RESOLVED', $exception->getMessage());
        }
        $this->assertTrue(app(WalletService::class)->verifyIntegrity((string) $business->id)['ok']);
    }

    /** Review P1-b: a missed reversal callback, then zero-amount activity racing schedulers, still names the real reversal. */
    public function test_a_missed_reversal_callback_is_recovered_by_parallel_schedulers_with_the_true_cause(): void
    {
        $business = $this->restaurant();
        config(['commercial_billing.access_lifecycle.mode' => 'off']); // the reversal's after-commit evaluation is missed
        [, $reversal] = $this->negativeIncident($business, expectIncident: false);
        config(self::LIFECYCLE);
        $this->assertSame(0, CommercialFinanceIncident::query()->where('business_id', $business->id)->count());
        sleep(1); // later activity in a later second

        // Three parallel zero-amount holds: every after-commit evaluation reports ITS OWN (wrong) transaction, and one of them
        // opens the incident. Nothing else races them, so the reported-id path is always the one taken.
        $zeros = collect($this->workers(array_map(fn (int $n) => ['action' => 'reserve', 'business_id' => (string) $business->id, 'amount_minor' => 0,
            'source_id' => (string) Str::uuid(), 'key' => "pg-zero-{$n}-".Str::random(8), 'config' => self::LIFECYCLE], range(1, 3))));
        $this->assertTrue($zeros->every(fn (array $r) => $r['ok'] === true), json_encode($zeros->all()));
        // Then a burst of schedulers changes nothing.
        $schedulers = collect($this->workers(array_fill(0, 4, ['action' => 'reconcile_access', 'business_id' => (string) $business->id, 'config' => self::LIFECYCLE])));
        $this->assertTrue($schedulers->every(fn (array $r) => $r['ok'] === true), json_encode($schedulers->all()));

        $incident = CommercialFinanceIncident::query()->where('business_id', $business->id)->sole();
        $this->assertSame([(string) $reversal->id, CommercialFinanceIncident::CAUSE_IDENTIFIED, -30_000],
            [(string) $incident->opening_wallet_transaction_id, $incident->opening_cause, $incident->opening_balance_minor]);
        $this->assertNotContains((string) $incident->opening_wallet_transaction_id, $zeros->pluck('result.transaction_id')->map(fn ($id) => (string) $id)->all());
    }

    // --------------------------------------------------------------------------------------------------------------

    /**
     * Funds 50,000, spends 30,000 (ledger hold + settle) and reverses the top-up: the balance is -30,000.
     *
     * @return array{0: ?CommercialFinanceIncident, 1: WalletTransaction}
     */
    private function negativeIncident(Business $business, bool $expectIncident = true): array
    {
        $topUp = $this->pendingTopUp($business, 50_000);
        app(WalletTopUpService::class)->verify($topUp, (string) $this->admin->id);
        $source = (string) Str::uuid();
        app(WalletService::class)->reserve((string) $business->id, 30_000, WalletService::SOURCE_ORDER, $source, 'pg-hold-'.$source);
        app(WalletService::class)->settle((string) $business->id, WalletService::SOURCE_ORDER, $source, 30_000, 'pg-settle-'.$source);
        app(WalletTopUpService::class)->reverse($topUp, 'Bank recall', (string) $this->admin->id);
        $reversal = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'reversal')->sole();
        $this->assertSame(-30_000, app(WalletService::class)->summary((string) $business->id)['balance_minor']);
        $incident = CommercialFinanceIncident::query()->where('business_id', $business->id)->first();
        $this->assertSame($expectIncident, $incident !== null);

        return [$incident, $reversal];
    }

    private function restaurant(): Business
    {
        $business = Business::create([
            'name' => 'PG Access '.uniqid(), 'slug' => 'pg-access-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        $start = now()->subDays(40)->startOfSecond();
        app(BillingModeService::class)->assignToNewBusiness($business);
        // An explicit override at the Phase 3 terms (5%, no cap, items only): overrides never follow the global terms, so no
        // global price leaks into later suites sharing this database (the Phase 3 report section 9.2 pattern).
        app(CommercialPricingVersionService::class)->create($business->id, [
            'rate_basis_points' => 500, 'minimum_fee_minor' => null, 'maximum_fee_minor' => null, 'billable_sources' => ['whatsapp_ai'],
            'eligible_value_components' => ['items'], 'discount_treatment' => 'after_discount', 'currency' => 'PKR',
            'effective_from' => $start->copy()->addDays(14), 'pricing_source' => PaygPricingResolver::SOURCE_OVERRIDE,
        ]);
        $business->forceFill(['trial_started_at' => $start, 'trial_ends_at' => $start->copy()->addDays(14)])->save();

        return $business->fresh();
    }

    /** A restaurant whose grace already elapsed (seeded directly: worker processes cannot share a test clock). */
    private function seedPaused(Business $business): void
    {
        BusinessCommercialAccessState::query()->create([
            'business_id' => $business->id, 'state' => BusinessCommercialAccessState::PAUSED, 'reason_code' => 'GRACE_ELAPSED',
            'grace_started_at' => now()->subHours(100), 'grace_ends_at' => now()->subHours(28), 'grace_hours' => 72, 'grace_mode' => 'enforce',
            'grace_funding_minor' => 0, 'sequence' => 0,
        ]);
        $this->assertSame('paused', app(CommercialAccessLifecycle::class)->decide($business)->state);
    }

    private function state(Business $business): BusinessCommercialAccessState
    {
        return BusinessCommercialAccessState::query()->findOrFail($business->id);
    }

    private function pendingTopUp(Business $business, int $amountMinor): string
    {
        $owner = User::factory()->create();
        $unique = Str::lower(Str::random(12));

        return (string) WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer',
            'reference' => 'ref-'.$unique, 'reference_key' => 'bank_transfer:REF'.strtoupper($unique), 'status' => WalletTopUp::STATUS_PENDING,
            'idempotency_key' => 'pg-'.$unique, 'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'proofs/'.$unique.'.png',
            'proof_mime_type' => 'image/png', 'proof_size_bytes' => 10, 'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique),
            'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $owner->id,
        ])->id;
    }

    private function rawOrder(Business $business, string $items): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'PG Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'PG7-'.uniqid(), 'customer_id' => $customer->id, 'status' => 'confirmed',
            'fulfillment_type' => 'delivery', 'subtotal' => $items, 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => $items,
            'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => 'whatsapp_ai', 'is_test' => false, 'placed_at' => now(),
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Dish', 'unit_price' => $items, 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => $items]);

        return $order;
    }

    /** @param  list<array<string, mixed>>  $jobs  @return list<array<string, mixed>> */
    private function workers(array $jobs): array
    {
        $barrier = 'access-'.str_replace('-', '', (string) Str::uuid());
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
