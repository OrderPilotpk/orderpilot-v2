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
                // Founder decision 1 (changed from STATUS_BLOCKED): an in-progress order is a TEMPORARY blocker, so inside the grace the row stays scheduled.
                $this->assertSame(Transition::STATUS_SCHEDULED, $row->status, 'the in-progress order deferred it: '.json_encode($results));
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
    // ---- decisions 1 and 2: deferral, stale recovery, automatic blocked re-check. NOT RUN locally: PostgreSQL only runs in CI. ----------------

    /**
     * A DUE (or stale) owner-door transition: the paid period ended `$endedAgoSeconds` ago. 73 h ago is past the stale deadline (72 h grace).
     *
     * @return array{0: Business, 1: BusinessSubscription, 2: Transition, 3: string, 4: string} business, subscription, row, owner id, superadmin id
     */
    private function dueOwnerTransition(int $endedAgoSeconds, string $status = Transition::STATUS_SCHEDULED, bool $inProgressOrder = false): array
    {
        [$business, $subscription, $row, $admin] = $this->dueTransition($endedAgoSeconds);
        $owner = User::factory()->create();
        \App\Models\BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $update = ['reason' => \App\Domain\CommercialBilling\Transitions\ModelTransitionService::OWNER_REASON, 'scheduled_by_id' => (string) $owner->id];
        if ($status === Transition::STATUS_BLOCKED) {
            $update += ['status' => Transition::STATUS_BLOCKED, 'blocked_at' => $this->t0->subHour(), 'block_attempts' => 1, 'blocked_reasons' => json_encode([['code' => 'IN_PROGRESS_ORDERS', 'message' => 'x']])];
        }
        DB::table('business_commercial_model_transitions')->where('id', $row->id)->update($update);
        if ($inProgressOrder) {
            $customer = \App\Models\Customer::create(['business_id' => $business->id, 'name' => 'PG', 'phone' => '+92300'.random_int(1000000, 9999999)]);
            RestaurantOrder::create(['business_id' => $business->id, 'commercial_model' => 'monthly_subscription', 'order_number' => 'PG-'.Str::upper(Str::random(10)), 'customer_id' => $customer->id, 'status' => 'preparing',
                'fulfillment_type' => 'delivery', 'subtotal' => '1000.00', 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => '1000.00', 'payment_method' => 'cod', 'payment_status' => 'pending',
                'source' => 'whatsapp_ai', 'is_test' => false, 'placed_at' => now()]);
        }

        return [$business, $subscription, $row->fresh(), (string) $owner->id, $admin];
    }

    private function auditCount(string $businessId, string $action): int
    {
        return DB::table('commercial_audit_records')->where('business_id', $businessId)->where('action', $action)->count();
    }

    public function test_scheduled_execution_racing_the_owner_cancel_ends_executed_or_cancelled_never_both_and_never_unbilled(): void
    {
        for ($round = 0; $round < 4; $round++) {
            [$business, $subscription, $row, $owner] = $this->dueOwnerTransition(5);
            $results = $this->workers([['action' => 'execute', 'transition_id' => $row->id], ['action' => 'owner_cancel', 'transition_id' => $row->id, 'actor_id' => $owner]]);

            $row = $row->fresh();
            $this->assertContains($row->status, [Transition::STATUS_EXECUTED, Transition::STATUS_CANCELLED], json_encode($results));
            if ($row->status === Transition::STATUS_EXECUTED) {
                $this->assertNull($row->cancelled_at, 'an executed row was never also cancelled');
                $this->assertSame('payg', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($business->id));
                $this->assertNull($subscription->fresh()->current_guard);
                $this->assertSame('COMMERCIAL_MODEL_TRANSITION_NOT_PENDING', $results[1]['refused'] ?? null, 'the late cancel is refused');
            } else {
                $this->assertNull($row->executed_at);
                $this->assertSame('monthly_subscription', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($business->id));
                $this->assertSame('current', $subscription->fresh()->current_guard);
                // renewal behaviour restored exactly once
                $invoices = app(\App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService::class);
                $invoices->issueDue((string) $subscription->id, CarbonImmutable::now('UTC'));
                $invoices->issueDue((string) $subscription->id, CarbonImmutable::now('UTC'));
                $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->count());
            }
            $this->assertSame($row->status === Transition::STATUS_EXECUTED ? 1 : 0, BusinessCommercialModel::query()->where('business_id', $business->id)->where('model', 'payg')->count(), 'one PAYG history row if and only if it executed');
            $this->assertConsistent($business->id);
        }
    }

    public function test_stale_recovery_racing_invoice_issuance_leaves_one_or_no_invoice_and_never_a_gap(): void
    {
        for ($round = 0; $round < 4; $round++) {
            // (a) nothing blocks: the stale row executes; whichever side won, the end state has NO open invoice and at most one (void) invoice.
            [$business, $subscription, $row] = $this->dueOwnerTransition(73 * 3600);
            $results = $this->workers([['action' => 'execute', 'transition_id' => $row->id], ['action' => 'issue', 'subscription_id' => $subscription->id]]);
            $this->assertSame(Transition::STATUS_EXECUTED, $row->fresh()->status, json_encode($results));
            $this->assertSame('payg', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($business->id));
            $all = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->get();
            $this->assertLessThanOrEqual(1, $all->count(), 'never two invoices: '.json_encode($results));
            $this->assertSame(0, $all->where('status', 'open')->count(), 'an unused reactivation invoice is closed, never left open');
            $this->assertSame(0, $all->where('status', 'paid')->count());
            $this->assertSame($all->count() === 1, ($results[1]['result']['issued'] ?? false) === true, 'an invoice exists only if the issuer ran before the switch');
            $this->assertConsistent($business->id);

            // (b) an order in progress: the stale row is blocked, so renewal invoicing resumes: exactly ONE invoice in the end, never none (gap), never two.
            [$business, $subscription, $row] = $this->dueOwnerTransition(73 * 3600, Transition::STATUS_SCHEDULED, true);
            $results = $this->workers([['action' => 'execute', 'transition_id' => $row->id], ['action' => 'issue', 'subscription_id' => $subscription->id]]);
            $this->assertSame(Transition::STATUS_BLOCKED, $row->fresh()->status, json_encode($results));
            app(\App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService::class)->issueDue((string) $subscription->id, CarbonImmutable::now('UTC'));
            $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->count(), 'exactly one: '.json_encode($results));
            $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->distinct('issue_key')->count('issue_key'));
            $this->assertSame('monthly_subscription', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($business->id));
            $this->assertConsistent($business->id);
        }
    }

    public function test_two_simultaneous_stale_recovery_runs_recover_once(): void
    {
        for ($round = 0; $round < 3; $round++) {
            [$business, , $row] = $this->dueOwnerTransition(73 * 3600, Transition::STATUS_SCHEDULED, true);
            $this->workers([['action' => 'execute_due'], ['action' => 'execute_due'], ['action' => 'execute', 'transition_id' => $row->id]]);

            $row = $row->fresh();
            $this->assertSame(Transition::STATUS_BLOCKED, $row->status);
            $this->assertSame(1, (int) $row->block_attempts, 'one recovery attempt, the others saw it');
            $this->assertSame(1, $this->auditCount($business->id, 'billing_model.transition_stale_recovered'), 'one stale record');
            $this->assertSame(1, $this->auditCount($business->id, 'billing_model.transition_blocked'), 'one blocked record');
            $this->assertConsistent($business->id);
        }
    }

    public function test_two_simultaneous_deferrals_of_a_temporary_blocker_count_one_attempt(): void
    {
        [$business, , $row] = $this->dueOwnerTransition(5, Transition::STATUS_SCHEDULED, true);
        $this->workers([['action' => 'execute_due'], ['action' => 'execute_due'], ['action' => 'execute', 'transition_id' => $row->id]]);

        $row = $row->fresh();
        $this->assertSame(Transition::STATUS_SCHEDULED, $row->status, 'owner intent survives the temporary blocker');
        $this->assertSame(1, (int) $row->block_attempts);
        $this->assertSame(1, $this->auditCount($business->id, 'billing_model.transition_deferred'));
        $this->assertSame(0, SubscriptionInvoice::query()->where('business_id', $business->id)->count(), 'no renewal invoice while deferred');
        $this->assertConsistent($business->id);
    }

    public function test_a_blocked_retry_racing_the_owner_cancel_ends_executed_or_cancelled_never_both(): void
    {
        foreach (['execute', 'retry'] as $action) {
            for ($round = 0; $round < 3; $round++) {
                [$business, $subscription, $row, $owner, $admin] = $this->dueOwnerTransition(73 * 3600, Transition::STATUS_BLOCKED);
                $job = $action === 'retry' ? ['action' => 'retry', 'transition_id' => $row->id, 'actor_id' => $admin] : ['action' => 'execute', 'transition_id' => $row->id];
                $results = $this->workers([$job, ['action' => 'owner_cancel', 'transition_id' => $row->id, 'actor_id' => $owner]]);

                $row = $row->fresh();
                $this->assertContains($row->status, [Transition::STATUS_EXECUTED, Transition::STATUS_CANCELLED], $action.' '.json_encode($results));
                if ($row->status === Transition::STATUS_EXECUTED) {
                    $this->assertNull($row->cancelled_at);
                    $this->assertSame('payg', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($business->id));
                    $this->assertSame('COMMERCIAL_MODEL_TRANSITION_NOT_PENDING', $results[1]['refused'] ?? null);
                } else {
                    $this->assertNull($row->executed_at);
                    $this->assertSame('monthly_subscription', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($business->id));
                    $this->assertSame('current', $subscription->fresh()->current_guard);
                }
                $this->assertSame(0, SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('status', 'open')->count());
                $this->assertConsistent($business->id);
            }
        }
    }
}
