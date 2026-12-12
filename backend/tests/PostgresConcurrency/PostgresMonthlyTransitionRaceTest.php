<?php

namespace Tests\PostgresConcurrency;

use App\Models\Business;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessCommercialModelTransition as Transition;
use App\Models\BusinessSubscription;
use App\Models\RestaurantOrder;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\MonthlyPhase4\TransitionFixtures;
use Tests\TestCase;

/**
 * Billing-model transitions on REAL PostgreSQL (disposable container only): genuinely concurrent processes prove that the business
 * row lock serialises a scheduled transition against order creation, renewal-invoice issuance, payment verification and cancellation,
 * that a transition executes exactly once, and that concurrent immediate switches produce one history row. Every outcome of a race is
 * accepted only when it leaves a consistent restaurant (never a half-switched one). Real clock, uniquely named rows, no refresh.
 */
class PostgresMonthlyTransitionRaceTest extends TestCase
{
    use TransitionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'));
        $this->t0 = CarbonImmutable::now();                      // real clock: the workers are separate processes
        $this->enable();
        if (! Schema::hasTable('transition_worker_barriers')) {
            Schema::create('transition_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
    }

    /** @param list<array<string, mixed>> $jobs @return list<array<string, mixed>> */
    private function workers(array $jobs): array
    {
        $barrier = 'tr-'.str_replace('-', '', (string) Str::uuid());
        $processes = [];
        foreach ($jobs as $job) {
            $command = [PHP_BINARY, __DIR__.'/transition_worker.php', base64_encode(json_encode($job, JSON_THROW_ON_ERROR)), $barrier, (string) count($jobs)];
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
        DB::table('transition_worker_barriers')->where('barrier', $barrier)->delete();

        foreach ($results as $r) {
            $this->assertTrue($r['ok'] ?? false, json_encode($results));      // a refusal is ok; an exception is not
        }

        return $results;
    }

    private function adminId(): string
    {
        return (string) User::factory()->create(['is_superadmin' => true])->id;
    }

    /** A monthly restaurant whose paid period ended `$endedAgo` seconds ago (negative: ends in the future), plus a DUE scheduled transition row. */
    private function dueTransition(int $endedAgoSeconds = 5): array
    {
        $business = $this->monthlyBusiness($this->t0->subDays(90), $this->t0->subDays(76));
        $version = $this->publishedVersion();
        $subscription = \App\Models\BusinessSubscription::query()->create([
            'business_id' => $business->id, 'plan_id' => $version->plan_id, 'plan_version_id' => $version->id, 'started_at' => $this->t0->subDays(60), 'trial_ends_at' => $business->trial_ends_at,
            'anchor_day' => 1, 'timezone' => 'UTC', 'grace_allowed' => true, 'current_guard' => 'current', 'lock_version' => 0,
        ]);
        $end = $this->t0->subSeconds($endedAgoSeconds);
        $this->coverage($subscription, $end->subMonth(), $end);
        $admin = $this->adminId();
        $row = new Transition;
        $row->forceFill([
            'id' => (string) Str::uuid(), 'business_id' => $business->id, 'from_model' => 'monthly_subscription', 'to_model' => 'payg', 'kind' => 'scheduled', 'status' => 'scheduled', 'effective_at' => $end,
            'pricing_choice' => 'payg_terms', 'subscription_id' => $subscription->id, 'reason' => 'PG race', 'scheduled_by_id' => $admin, 'idempotency_key' => 'pg-'.Str::uuid(), 'request_hash' => 'x', 'lock_version' => 0,
        ])->save();

        return [$business, $subscription, $row, $admin];
    }

    private function assertConsistent(string $businessId): void
    {
        $model = app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($businessId);
        $current = BusinessSubscription::query()->where('business_id', $businessId)->where('current_guard', 'current')->count();
        $this->assertSame($model === 'monthly_subscription' ? 1 : 0, $current, "model {$model} with {$current} current subscription(s): half-switched");
        $this->assertLessThanOrEqual(1, Transition::query()->where('business_id', $businessId)->whereIn('status', Transition::PENDING)->count());
    }

    public function test_double_execution_switches_exactly_once(): void
    {
        [$business, $subscription, $row, $admin] = $this->dueTransition();
        $results = $this->workers(array_fill(0, 6, ['action' => 'execute', 'transition_id' => $row->id]));

        $this->assertSame(['executed'], array_values(array_unique(array_column(array_column($results, 'result'), 'status'))));
        $this->assertSame(1, BusinessCommercialModel::query()->where('business_id', $business->id)->where('model', 'payg')->count(), 'one history row');
        $this->assertSame(Transition::STATUS_EXECUTED, $row->fresh()->status);
        $this->assertSame(1, DB::table('commercial_audit_records')->where('business_id', $business->id)->where('action', 'billing_model.transition_executed')->count(), 'one audit record');
        $this->assertNull($subscription->fresh()->current_guard);
        $this->assertConsistent($business->id);
    }

    public function test_executor_runs_racing_each_other_execute_each_due_row_once(): void
    {
        $rows = array_map(fn () => $this->dueTransition()[2], range(1, 3));
        $this->workers(array_fill(0, 4, ['action' => 'execute_due']));
        foreach ($rows as $row) {
            $this->assertContains($row->fresh()->status, [Transition::STATUS_EXECUTED], 'every due row ran');
            $this->assertSame(1, BusinessCommercialModel::query()->where('business_id', $row->business_id)->where('model', 'payg')->count());
            $this->assertConsistent($row->business_id);
        }
    }

    public function test_concurrent_immediate_switches_produce_one_history_row(): void
    {
        $business = Business::create(['name' => 'PG sw '.uniqid(), 'slug' => 'pg-sw-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC',
            'is_active' => true, 'approval_status' => 'approved', 'trial_started_at' => $this->t0->subDays(80), 'trial_ends_at' => $this->t0->subDays(66)]);
        $this->markPrepaid($business, $this->t0->subDays(90));
        $version = $this->publishedVersion();
        $admin = $this->adminId();

        $distinct = $this->workers(array_map(fn ($i) => ['action' => 'switch', 'business_id' => $business->id, 'to' => 'monthly_subscription', 'actor_id' => $admin, 'key' => "pg-key-{$i}", 'plan_version_id' => $version->id], range(1, 5)));
        $winners = array_filter($distinct, fn ($r) => isset($r['result']));
        $this->assertCount(1, $winners, 'exactly one of five different requests wins: '.json_encode($distinct));
        $this->assertSame(1, BusinessCommercialModel::query()->where('business_id', $business->id)->count());
        $this->assertSame(1, BusinessSubscription::query()->where('business_id', $business->id)->count());
        $this->assertSame(1, Transition::query()->where('business_id', $business->id)->count());
        $this->assertConsistent($business->id);

        $other = Business::create(['name' => 'PG sw2 '.uniqid(), 'slug' => 'pg-sw2-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC',
            'is_active' => true, 'approval_status' => 'approved', 'trial_started_at' => $this->t0->subDays(80), 'trial_ends_at' => $this->t0->subDays(66)]);
        $this->markPrepaid($other, $this->t0->subDays(90));
        $same = $this->workers(array_map(fn () => ['action' => 'switch', 'business_id' => $other->id, 'to' => 'monthly_subscription', 'actor_id' => $admin, 'key' => 'pg-same-key', 'plan_version_id' => $version->id], range(1, 5)));
        $this->assertCount(1, array_filter($same, fn ($r) => ($r['result']['replayed'] ?? null) === false), 'one execution');
        $this->assertCount(4, array_filter($same, fn ($r) => ($r['result']['replayed'] ?? null) === true), 'the others replay it');
        $this->assertSame(1, BusinessCommercialModel::query()->where('business_id', $other->id)->count());
        $this->assertSame(1, BusinessSubscription::query()->where('business_id', $other->id)->count());
    }

    public function test_scheduled_transition_versus_order_creation_never_pins_a_stale_model_and_never_switches_under_an_open_order(): void
    {
        for ($round = 0; $round < 4; $round++) {
            [$business, , $row, $admin] = $this->dueTransition();
            $results = $this->workers([['action' => 'execute', 'transition_id' => $row->id], ['action' => 'order', 'business_id' => $business->id], ['action' => 'order', 'business_id' => $business->id]]);
            $row = $row->fresh();
            $orders = RestaurantOrder::withoutGlobalScopes()->where('business_id', $business->id)->get();
            $this->assertCount(2, $orders);
            if ($row->status === Transition::STATUS_EXECUTED) {
                foreach ($orders as $order) {
                    // an order created before the switch would have blocked it (in progress); one created after is pinned to PAYG
                    $this->assertSame('payg', $order->commercial_model, 'an order placed after the switch carries the new model');
                }
            } else {
                $this->assertSame(Transition::STATUS_BLOCKED, $row->status, 'the in-progress order blocked it: '.json_encode($results));
                $this->assertSame('IN_PROGRESS_ORDERS', $row->blocked_reasons[0]['code']);
                $this->assertContains('monthly_subscription', $orders->pluck('commercial_model')->all());
                $this->assertSame('monthly_subscription', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($business->id));
            }
            $this->assertConsistent($business->id);
        }
    }

    public function test_scheduling_versus_renewal_invoice_issuance_never_leaves_both_an_open_invoice_and_a_transition(): void
    {
        for ($round = 0; $round < 4; $round++) {
            $business = $this->monthlyBusiness($this->t0->subDays(90), $this->t0->subDays(76));
            $version = $this->publishedVersion();
            $subscription = BusinessSubscription::query()->create(['business_id' => $business->id, 'plan_id' => $version->plan_id, 'plan_version_id' => $version->id, 'started_at' => $this->t0->subDays(60),
                'trial_ends_at' => $business->trial_ends_at, 'anchor_day' => 1, 'timezone' => 'UTC', 'grace_allowed' => true, 'current_guard' => 'current', 'lock_version' => 0]);
            $this->coverage($subscription, $this->t0->subDays(27), $this->t0->addDays(3));          // inside the 7-day lead window
            $admin = $this->adminId();

            $results = $this->workers([['action' => 'schedule', 'business_id' => $business->id, 'actor_id' => $admin, 'key' => 'pg-s-'.Str::uuid()], ['action' => 'issue', 'subscription_id' => $subscription->id]]);

            $open = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('status', 'open')->count();
            $pending = Transition::query()->where('business_id', $business->id)->whereIn('status', Transition::PENDING)->count();
            $this->assertFalse($open > 0 && $pending > 0, 'an invoice for the boundary and a transition for it can never both exist: '.json_encode($results));
            $this->assertSame(1, $open + $pending, 'exactly one of them won: '.json_encode($results));
            $this->assertConsistent($business->id);
        }
    }

    public function test_scheduling_versus_cancellation_serialises(): void
    {
        for ($round = 0; $round < 4; $round++) {
            $business = $this->monthlyBusiness($this->t0->subDays(90), $this->t0->subDays(76));
            $version = $this->publishedVersion();
            $subscription = BusinessSubscription::query()->create(['business_id' => $business->id, 'plan_id' => $version->plan_id, 'plan_version_id' => $version->id, 'started_at' => $this->t0->subDays(60),
                'trial_ends_at' => $business->trial_ends_at, 'anchor_day' => 1, 'timezone' => 'UTC', 'grace_allowed' => true, 'current_guard' => 'current', 'lock_version' => 0]);
            $this->coverage($subscription, $this->t0->subDays(20), $this->t0->addDays(10));
            $admin = $this->adminId();

            $results = $this->workers([['action' => 'schedule', 'business_id' => $business->id, 'actor_id' => $admin, 'key' => 'pg-c-'.Str::uuid()], ['action' => 'cancel_subscription', 'subscription_id' => $subscription->id, 'actor_id' => $admin]]);

            $cancelResult = $results[1];
            if (isset($cancelResult['refused'])) {
                $this->assertSame('COMMERCIAL_MODEL_TRANSITION_PENDING', $cancelResult['refused'], 'a cancellation is only refused because the transition got there first');
                $this->assertSame(1, Transition::query()->where('business_id', $business->id)->whereIn('status', Transition::PENDING)->count());
                $this->assertFalse((bool) $subscription->fresh()->cancel_at_period_end);
            } else {
                $this->assertTrue((bool) $subscription->fresh()->cancel_at_period_end, 'the cancellation committed first and the schedule then saw it');
            }
            $this->assertConsistent($business->id);
        }
    }

    public function test_transition_versus_payment_verification_never_loses_a_paid_period(): void
    {
        for ($round = 0; $round < 3; $round++) {
            [$business, $subscription, $row, $admin] = $this->dueTransition(5);
            $invoice = SubscriptionInvoice::query()->create([
                'invoice_number' => 'PG-'.Str::upper(Str::random(12)), 'business_id' => $business->id, 'subscription_id' => $subscription->id, 'plan_version_id' => $subscription->plan_version_id,
                'plan_snapshot' => ['name' => 'PG'], 'amount_minor' => 250000, 'currency' => 'PKR', 'kind' => 'renewal', 'expected_period_start' => $this->t0->subSeconds(5),
                'issued_at' => $this->t0->subDay(), 'due_at' => $this->t0->addDays(2), 'status' => 'open', 'terms_changed' => false, 'issue_key' => 'pg-'.Str::uuid(),
            ]);
            $payment = SubscriptionPayment::query()->create([
                'business_id' => $business->id, 'subscription_invoice_id' => $invoice->id, 'amount_minor' => 250000, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'external_reference' => 'PGR'.Str::upper(Str::random(8)),
                'reference_key' => 'bank_transfer:PG'.Str::upper(Str::random(10)), 'status' => SubscriptionPayment::PENDING, 'accepted_plan_version_id' => $invoice->plan_version_id, 'accepted_amount_minor' => 250000,
                'accepted_at' => now(), 'submitted_by_id' => (string) Str::uuid(), 'submitted_at' => now(), 'idempotency_key' => (string) Str::uuid(),
            ]);

            $this->workers([['action' => 'execute', 'transition_id' => $row->id], ['action' => 'verify', 'payment_id' => $payment->id, 'actor_id' => $admin, 'amount' => 250000]]);

            $row = $row->fresh();
            $this->assertNotSame(Transition::STATUS_EXECUTED, $row->status, 'a transition never executes over a payment that is pending or was verified');
            $this->assertContains($row->status, [Transition::STATUS_BLOCKED, Transition::STATUS_SUPERSEDED]);
            $this->assertSame('current', $subscription->fresh()->current_guard, 'the subscription still stands');
            $this->assertSame('monthly_subscription', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($business->id));
            if ($payment->fresh()->status === SubscriptionPayment::VERIFIED) {
                $this->assertSame(1, SubscriptionPeriod::query()->where('subscription_id', $subscription->id)->whereNull('voided_at')->where('subscription_payment_id', $payment->id)->count(), 'the paid period exists');
            }
            $this->assertConsistent($business->id);
        }
    }

    // ---- owner door races (founder decisions 3, 4, 5, 8). NOT RUN locally: PostgreSQL only runs in CI. ----------------------------------

    /** A monthly restaurant covered until `$daysAhead`, with an owner member. @return array{0: Business, 1: BusinessSubscription, 2: string} */
    private function ownedMonthly(int $daysAhead): array
    {
        $business = $this->monthlyBusiness($this->t0->subDays(90), $this->t0->subDays(76));
        $version = $this->publishedVersion();
        $subscription = BusinessSubscription::query()->create(['business_id' => $business->id, 'plan_id' => $version->plan_id, 'plan_version_id' => $version->id, 'started_at' => $this->t0->subDays(60),
            'trial_ends_at' => $business->trial_ends_at, 'anchor_day' => 1, 'timezone' => 'UTC', 'grace_allowed' => true, 'current_guard' => 'current', 'lock_version' => 0]);
        $this->coverage($subscription, $this->t0->addDays($daysAhead)->subMonth(), $this->t0->addDays($daysAhead));
        $owner = User::factory()->create();
        \App\Models\BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        return [$business, $subscription, (string) $owner->id];
    }

    public function test_two_simultaneous_owner_schedules_create_exactly_one_pending_transition(): void
    {
        for ($round = 0; $round < 3; $round++) {
            [$business, , $owner] = $this->ownedMonthly(10);
            $distinct = $this->workers(array_map(fn ($i) => ['action' => 'owner_schedule', 'business_id' => $business->id, 'actor_id' => $owner, 'key' => 'pg-o-'.$round.'-'.$i], [1, 2]));
            $this->assertCount(1, array_filter($distinct, fn ($r) => isset($r['result'])), 'exactly one of two different requests wins: '.json_encode($distinct));
            $this->assertSame(['COMMERCIAL_MODEL_NOT_READY'], array_values(array_filter(array_column($distinct, 'refused'))), 'the loser is refused by readiness (a transition is already pending)');
            $this->assertSame(1, Transition::query()->where('business_id', $business->id)->count());
            $this->assertConsistent($business->id);

            [$other, , $ownerB] = $this->ownedMonthly(10);
            $same = $this->workers(array_map(fn () => ['action' => 'owner_schedule', 'business_id' => $other->id, 'actor_id' => $ownerB, 'key' => 'pg-o-same-'.$round], [1, 2]));
            $this->assertCount(1, array_filter($same, fn ($r) => ($r['result']['replayed'] ?? null) === false), 'one execution');
            $this->assertCount(1, array_filter($same, fn ($r) => ($r['result']['replayed'] ?? null) === true), 'the other replays it');
            $this->assertSame(1, Transition::query()->where('business_id', $other->id)->count());
        }
    }

    public function test_an_owner_schedule_racing_the_owner_withdrawal_never_leaves_two_live_rows_or_revives_a_cancelled_one(): void
    {
        for ($round = 0; $round < 4; $round++) {
            [$business, , $owner] = $this->ownedMonthly(10);
            $first = app(\App\Domain\CommercialBilling\Transitions\ModelTransitionService::class)->scheduleAsOwner($business->id, $owner, 'pg-r-first-'.$round)['transition'];

            // (a) a NEW request racing the withdrawal of the first
            $results = $this->workers([['action' => 'owner_schedule', 'business_id' => $business->id, 'actor_id' => $owner, 'key' => 'pg-r-new-'.$round], ['action' => 'owner_cancel', 'transition_id' => $first->id, 'actor_id' => $owner]]);
            $this->assertSame(Transition::STATUS_CANCELLED, $first->fresh()->status, 'the withdrawal always lands: '.json_encode($results));
            $live = Transition::query()->where('business_id', $business->id)->whereIn('status', Transition::PENDING)->count();
            $this->assertLessThanOrEqual(1, $live);
            if (isset($results[0]['refused'])) {
                $this->assertSame('COMMERCIAL_MODEL_NOT_READY', $results[0]['refused'], 'the new request only lost because the first was still pending');
                $this->assertSame(0, $live);
            } else {
                $this->assertSame(1, $live, 'the withdrawal committed first, so the new request created the single live row');
            }
            $this->assertConsistent($business->id);

            // (b) a REPLAY of the first key racing a withdrawal of a live row: never a live row with that key after the cancellation
            [$b2, , $owner2] = $this->ownedMonthly(10);
            $row = app(\App\Domain\CommercialBilling\Transitions\ModelTransitionService::class)->scheduleAsOwner($b2->id, $owner2, 'pg-r-replay-'.$round)['transition'];
            $results = $this->workers([['action' => 'owner_schedule', 'business_id' => $b2->id, 'actor_id' => $owner2, 'key' => 'pg-r-replay-'.$round], ['action' => 'owner_cancel', 'transition_id' => $row->id, 'actor_id' => $owner2]]);
            $this->assertSame(Transition::STATUS_CANCELLED, $row->fresh()->status);
            if (isset($results[0]['refused'])) {
                $this->assertSame('IDEMPOTENCY_KEY_CONSUMED', $results[0]['refused'], 'a replay after the cancellation is refused, never answered as scheduled');
            } else {
                $this->assertTrue($results[0]['result']['replayed']);
                $this->assertSame('scheduled', $results[0]['result']['status'], 'the replay won the lock first and saw the live row, before the withdrawal');
            }
            $this->assertSame(1, Transition::query()->where('business_id', $b2->id)->count(), 'a replay never creates a second row');
            $this->assertSame(0, Transition::query()->where('business_id', $b2->id)->whereIn('status', Transition::PENDING)->count());
        }
    }

    public function test_renewal_invoice_issuance_racing_a_transition_cancellation_never_duplicates_and_always_resumes(): void
    {
        for ($round = 0; $round < 4; $round++) {
            [$business, $subscription, $owner] = $this->ownedMonthly(3);                       // inside the 7-day lead window
            $row = app(\App\Domain\CommercialBilling\Transitions\ModelTransitionService::class)->scheduleAsOwner($business->id, $owner, 'pg-i-'.$round)['transition'];

            $results = $this->workers([['action' => 'issue', 'subscription_id' => $subscription->id], ['action' => 'owner_cancel', 'transition_id' => $row->id, 'actor_id' => $owner]]);

            $this->assertSame(Transition::STATUS_CANCELLED, $row->fresh()->status);
            $open = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('status', 'open')->count();
            $this->assertLessThanOrEqual(1, $open, 'never a duplicate: '.json_encode($results));
            $this->assertSame($open === 1, (bool) ($results[0]['result']['issued'] ?? false), 'an invoice exists only if the issuer saw the cancellation first');
            // Either way invoicing has resumed: exactly one invoice for the boundary once the issuer runs again.
            app(\App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService::class)->issueDue((string) $subscription->id, CarbonImmutable::now('UTC'));
            $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->count());
            $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->distinct('issue_key')->count('issue_key'));
            $this->assertConsistent($business->id);
        }
    }

    public function test_two_simultaneous_owner_payg_to_monthly_switches_enrol_exactly_once(): void
    {
        $business = Business::create(['name' => 'PG own '.uniqid(), 'slug' => 'pg-own-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC',
            'is_active' => true, 'approval_status' => 'approved', 'trial_started_at' => $this->t0->subDays(80), 'trial_ends_at' => $this->t0->subDays(66)]);
        $this->markPrepaid($business, $this->t0->subDays(90));
        $owner = User::factory()->create();
        \App\Models\BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $version = $this->publishedVersion();

        $results = $this->workers(array_map(fn ($i) => ['action' => 'owner_monthly', 'business_id' => $business->id, 'actor_id' => (string) $owner->id, 'key' => 'pg-om-'.$i, 'plan_version_id' => $version->id], [1, 2, 3]));
        $this->assertCount(1, array_filter($results, fn ($r) => isset($r['result'])), 'exactly one of the different requests wins: '.json_encode($results));
        $this->assertSame(1, BusinessCommercialModel::query()->where('business_id', $business->id)->count(), 'one history row');
        $this->assertSame(1, BusinessSubscription::query()->where('business_id', $business->id)->count(), 'one subscription');
        $this->assertSame(1, Transition::query()->where('business_id', $business->id)->count());
        $this->assertConsistent($business->id);
    }
}
