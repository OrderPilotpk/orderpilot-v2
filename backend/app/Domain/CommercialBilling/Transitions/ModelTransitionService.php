<?php

namespace App\Domain\CommercialBilling\Transitions;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAuditService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Domain\CommercialBilling\Subscriptions\MonthlyEnrollmentService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionLocks;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionTransitionRecorder;
use App\Models\Business;
use App\Models\BusinessCommercialModel as Model;
use App\Models\BusinessCommercialModelTransition as Transition;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Billing-model transitions (spec §5, contract MT-1..MT-9): the immediate switch PAYG <-> monthly, scheduled monthly -> PAYG at the end of
 * the paid period, the executor, and the recovery actions (cancel, reschedule, retry) of a blocked one. See
 * docs/billing/BILLING_MODEL_TRANSITIONS_API.md for the state machine and the recovery process.
 *
 * Every mutation: SuperAdmin only, reason required, one transaction that takes the BUSINESS row lock first, then the subscription row,
 * then the transition row (spec §17), re-validates readiness under the lock, and audits. Nothing here touches the wallet, a payment, an
 * order or an order's commercial-model pin (MT-8, MT-9). A failure rolls the whole switch back (a savepoint), so a half-switched
 * restaurant cannot exist: either the history row, the subscription and the pricing all change, or none does.
 */
class ModelTransitionService
{
    public function __construct(
        private readonly ModelTransitionReadinessService $readiness,
        private readonly BillingModeService $modes,
        private readonly MonthlyEnrollmentService $enrollment,
        private readonly CommercialModelHistoryWriter $history,
        private readonly SubscriptionStatusReader $reader,
        private readonly SubscriptionTransitionRecorder $recorder,
        private readonly CommercialAuditService $audit,
    ) {}

    /** The reason recorded on a request made through the owner door; with the actor it identifies a transition the owner may withdraw. */
    public const OWNER_REASON = 'Requested by the restaurant owner';

    /**
     * Blockers that pass by themselves (an order finishes, a payment is verified or rejected): a scheduled transition that meets ONLY these
     * at its effective time stays `scheduled` and is re-checked on a bounded cadence until `grace_hours` after the effective time. Anything
     * structural (suspended account, open payment exception, an invoice that is not an unused reactivation invoice) blocks it at once.
     */
    public const INVOICE_RELEASE_MISMATCH = 'RELEASABLE_INVOICE_MISMATCH';

    /** What the SuperAdmin does about each blocker (shown with the blocker and in the recovery notes). Unknown codes get the generic line. */
    private const NEXT_ACTIONS = [
        'OPEN_PAYMENT_EXCEPTION' => 'Resolve the open subscription payment exception, then retry.',
        'OPEN_SUBSCRIPTION_INVOICE' => 'Get the open subscription invoice paid, or void it (only if nothing was paid against it), then retry.',
        'PENDING_SUBSCRIPTION_PAYMENT' => 'Verify or reject the pending subscription payment, then retry.',
        'PENDING_TOPUPS' => 'Verify or reject the pending wallet top-up, then retry.',
        'UNRESOLVED_FINANCE_INCIDENT' => 'Resolve the open finance incident, then retry.',
        'NEGATIVE_WALLET' => 'Settle the negative wallet balance, then retry.',
        'OPEN_WALLET_HOLDS' => 'Wait for the in-flight orders to settle, then retry.',
        'ACTIVE_PURCHASED_ADDON' => 'Wait until the purchased add-on ends, then retry.',
        'IN_PROGRESS_ORDERS' => 'Let the in-progress orders finish or cancel them, then retry.',
        'RECENT_COMPLETED_ORDERS_UNSETTLED' => 'Wait for the billing job to settle the completed orders, then retry.',
        self::INVOICE_RELEASE_MISMATCH => 'Check the restaurant\'s open subscription invoices and payments; the transition re-checks automatically.',
    ];

    public static function nextAction(string $code): string
    {
        return self::NEXT_ACTIONS[$code] ?? 'Resolve the blocker, then retry.';
    }

    public const TEMPORARY_BLOCKERS = ['IN_PROGRESS_ORDERS', 'RECENT_COMPLETED_ORDERS_UNSETTLED', 'PENDING_SUBSCRIPTION_PAYMENT'];

    public function enabled(): bool
    {
        return (bool) config('commercial_billing.monthly.transitions_enabled');
    }

    // ---- immediate switch -----------------------------------------------------------------------------------------------------

    /**
     * @return array{transition: Transition, replayed: bool}
     *
     * @throws TransitionException
     */
    public function switchNow(string $businessId, string $to, string $actorId, string $reason, string $idempotencyKey, ?string $planVersionId = null, ?string $pricingChoice = null, ?string $cancelPendingTransitionId = null, ?CarbonImmutable $now = null, bool $actorIsOwner = false): array
    {
        $this->assertEnabled();
        if ($actorIsOwner) {
            // The owner door only ever starts PAYG -> monthly now; monthly -> PAYG is scheduled, and a pending row is never cancelled by an owner's switch.
            if ($to !== Model::MODEL_MONTHLY || $cancelPendingTransitionId !== null) {
                throw new TransitionException('COMMERCIAL_MODEL_FORBIDDEN', 'An owner can only start the switch to a monthly plan from pay-as-you-go.', 403);
            }
            $this->assertOwnerOf($actorId, $businessId);
        } else {
            $this->assertSuperAdmin($actorId);
        }
        $reason = $this->requireReason($reason);
        $key = $this->requireKey($idempotencyKey);
        $hash = $this->hash(['kind' => Transition::KIND_IMMEDIATE, 'to' => $to, 'plan' => $planVersionId, 'pricing' => $pricingChoice]);
        $now ??= CarbonImmutable::now();

        return DB::transaction(function () use ($businessId, $to, $actorId, $reason, $key, $hash, $planVersionId, $pricingChoice, $cancelPendingTransitionId, $now): array {
            $business = SubscriptionLocks::lockBusiness($businessId);                       // MT-1: business lock first
            if ($replayed = $this->replay($businessId, $key, $hash)) {
                return ['transition' => $replayed, 'replayed' => true];
            }
            $from = $this->modes->modelOrNull($businessId);
            $subscription = $from === Model::MODEL_MONTHLY ? BusinessSubscription::query()->where('business_id', $businessId)->where('current_guard', BusinessSubscription::GUARD_CURRENT)->lockForUpdate()->first() : null;   // subscription before the transition row
            if ($cancelPendingTransitionId !== null) {
                $this->cancelPendingForSwitch($businessId, $cancelPendingTransitionId, $actorId, $reason, $now);
            }
            PendingTransitionGuard::assertNone($businessId, 'an immediate billing-model switch');
            $this->validateTargetInputs($to, $planVersionId, $pricingChoice, $businessId);

            $readiness = $this->readiness->preview($business, $to, null, null, $planVersionId);
            if (! $readiness['eligible']) {
                throw new TransitionException('COMMERCIAL_MODEL_NOT_READY', 'The billing model cannot be changed yet. Every blocker is listed; nothing was changed.', 409, ['blockers' => $readiness['blockers'], 'readiness' => $readiness]);
            }

            $transitionId = (string) Str::uuid();
            $historyId = (string) Str::uuid();
            $result = $this->perform($business, (string) $from, $to, $subscription, $now, $actorId, $reason, $transitionId, $historyId, $readiness, $planVersionId, $pricingChoice, 'transition_immediate');

            $row = new Transition;
            $row->forceFill([
                'id' => $transitionId, 'business_id' => $businessId, 'from_model' => $from, 'to_model' => $to, 'kind' => Transition::KIND_IMMEDIATE, 'status' => Transition::STATUS_EXECUTED,
                'effective_at' => $now, 'pricing_choice' => $pricingChoice, 'plan_version_id' => $planVersionId, 'subscription_id' => $subscription?->id ?? ($result['subscription_id'] ?? null),
                'reason' => $reason, 'scheduled_by_id' => $actorId, 'idempotency_key' => $key, 'request_hash' => $hash, 'lock_version' => 0, 'readiness_snapshot' => $readiness,
                'executed_at' => $now, 'executed_by_id' => $actorId, 'executed_history_id' => $historyId, 'result' => $result,
            ])->save();
            $this->audit->record($businessId, 'billing_model.switched', $row, 'user', $actorId, $reason, null, ['model' => $from], ['model' => $to, 'kind' => 'immediate', 'history_id' => $historyId] + $result, 'billing-model-switch:'.$transitionId);

            return ['transition' => $row, 'replayed' => false];
        });
    }

    /**
     * The restaurant owner moves their PAYG restaurant to a published public monthly plan, now. The same switchNow(): same readiness
     * (every blocker still refuses, there is no owner override), locks, history, audit and idempotency. The caller (the controller) has
     * already bound the owner's consent to the exact plan version and price shown. The wallet, orders, commissions and holds are untouched
     * and no trial or grace is granted again (MonthlyEnrollmentService mirrors the existing trial and grants grace to a first subscription only).
     *
     * @return array{transition: Transition, replayed: bool}
     */
    public function switchToMonthlyAsOwner(string $businessId, string $ownerId, string $planVersionId, string $idempotencyKey, ?CarbonImmutable $now = null): array
    {
        return $this->switchNow($businessId, Model::MODEL_MONTHLY, $ownerId, self::OWNER_REASON, $idempotencyKey, $planVersionId, null, null, $now, true);
    }

    // ---- scheduling -----------------------------------------------------------------------------------------------------------

    /**
     * Schedules monthly -> PAYG for the end of the latest paid period (MT-4). The date is computed, never chosen.
     *
     * @return array{transition: Transition, replayed: bool}
     *
     * @throws TransitionException
     */
    public function schedule(string $businessId, string $actorId, string $reason, string $idempotencyKey, ?string $pricingChoice, ?CarbonImmutable $now = null, bool $actorIsOwner = false): array
    {
        $this->assertEnabled();
        $actorIsOwner ? $this->assertOwnerOf($actorId, $businessId) : $this->assertSuperAdmin($actorId);
        $reason = $this->requireReason($reason);
        $key = $this->requireKey($idempotencyKey);
        $hash = $this->hash(['kind' => Transition::KIND_SCHEDULED, 'to' => Model::MODEL_PAYG, 'pricing' => $pricingChoice]);
        $now ??= CarbonImmutable::now();

        return DB::transaction(function () use ($businessId, $actorId, $reason, $key, $hash, $pricingChoice, $now): array {
            $business = SubscriptionLocks::lockBusiness($businessId);
            if ($replayed = $this->replay($businessId, $key, $hash)) {
                return ['transition' => $replayed, 'replayed' => true];
            }
            $this->validateTargetInputs(Model::MODEL_PAYG, null, $pricingChoice, $businessId);
            $subscription = $this->lockedCurrentSubscription($businessId);
            $boundary = $this->readiness->paidBoundary($businessId);
            $when = $boundary !== null && $boundary->greaterThan($now) ? $boundary : $now->addSecond();
            $readiness = $this->readiness->preview($business, Model::MODEL_PAYG, $when, null, null);
            if (! $readiness['eligible']) {
                throw new TransitionException('COMMERCIAL_MODEL_NOT_READY', 'The transition cannot be scheduled yet. Every blocker is listed; nothing was changed.', 409, ['blockers' => $readiness['blockers'], 'readiness' => $readiness]);
            }
            $row = $this->createScheduled($businessId, $subscription, $boundary, $actorId, $reason, $key, $hash, $pricingChoice, $readiness, null);
            $this->audit->record($businessId, 'billing_model.transition_scheduled', $row, 'user', $actorId, $reason, null, ['model' => Model::MODEL_MONTHLY], [
                'to_model' => Model::MODEL_PAYG, 'effective_at' => $boundary->toIso8601String(), 'pricing_choice' => $pricingChoice,
            ], 'billing-model-scheduled:'.$row->id);

            return ['transition' => $row, 'replayed' => false];
        });
    }

    /**
     * The restaurant owner asks to leave the monthly subscription at the end of the period already paid: the same schedule() with the
     * same readiness checks, rollout control, locks and audit, run for the owner of THAT restaurant. The owner chooses nothing financial:
     * the pricing choice is the current PAYG terms (open financial question: keep-current-percentage is not offered). No money moves.
     *
     * @return array{transition: Transition, replayed: bool}
     */
    public function scheduleAsOwner(string $businessId, string $ownerId, string $idempotencyKey, ?CarbonImmutable $now = null): array
    {
        return $this->schedule($businessId, $ownerId, self::OWNER_REASON, $idempotencyKey, BillingModeService::PRICING_PAYG_TERMS, $now, true);
    }

    /** The owner withdraws a pending transition of their own restaurant (never gated by the rollout control, like the SuperAdmin cancel). */
    public function cancelAsOwner(string $transitionId, string $ownerId, ?CarbonImmutable $now = null): Transition
    {
        return $this->cancel($transitionId, $ownerId, 'Withdrawn by the restaurant owner', null, $now, true);
    }

    // ---- recovery actions -----------------------------------------------------------------------------------------------------

    /** Cancels a pending transition (any pending status). Idempotent. Never gated by the rollout control: turning transitions off must still allow cancelling. */
    public function cancel(string $transitionId, string $actorId, string $reason, ?int $expectedLockVersion = null, ?CarbonImmutable $now = null, bool $actorIsOwner = false): Transition
    {
        if ($actorIsOwner) {
            $probe = Transition::query()->find($transitionId);
            // An id of another restaurant answers exactly like an id that does not exist.
            $probe === null || ! $this->isOwnerOf($actorId, (string) $probe->business_id) ? throw new TransitionException('COMMERCIAL_MODEL_TRANSITION_NOT_FOUND', 'The transition does not exist.', 404) : null;
            if (! $this->isOwnerRequest($probe)) {
                // Scheduled, rescheduled or recovered by OrderPilot: only OrderPilot can withdraw it.
                throw new TransitionException('COMMERCIAL_MODEL_TRANSITION_NOT_WITHDRAWABLE', 'This change was arranged by OrderPilot, so only OrderPilot can withdraw it. Contact support.', 403);
            }
        } else {
            $this->assertSuperAdmin($actorId);
        }
        $reason = $this->requireReason($reason);
        $now ??= CarbonImmutable::now();

        return DB::transaction(function () use ($transitionId, $actorId, $reason, $expectedLockVersion, $now): Transition {
            $row = $this->lockedRow($transitionId);
            if ($row->status === Transition::STATUS_CANCELLED) {
                return $row;                                                    // idempotent
            }
            $this->assertPending($row);
            $this->assertVersion($row, $expectedLockVersion);
            $updated = $this->mutate($row, ['status' => Transition::STATUS_CANCELLED, 'cancelled_at' => $now, 'cancelled_by_id' => $actorId, 'cancel_reason' => $reason, 'recovery_notes' => null]);
            $this->audit->record((string) $row->business_id, 'billing_model.transition_cancelled', $updated, 'user', $actorId, $reason, null, ['status' => $row->status], [
                'status' => Transition::STATUS_CANCELLED, 'effective_at' => $row->effective_at?->toIso8601String(), 'renewal_invoicing_resumes' => $row->from_model === Model::MODEL_MONTHLY,
            ], 'billing-model-cancelled:'.$row->id);

            return $updated;
        });
    }

    /**
     * Moves a pending transition to the CURRENT end of the paid period (it can have moved since). The old row is kept as `superseded`
     * (reason `rescheduled`) and points to the new one. Only possible while that boundary is still in the future.
     *
     * @return array{transition: Transition, replayed: bool}
     */
    public function reschedule(string $transitionId, string $actorId, string $reason, string $idempotencyKey, ?string $pricingChoice = null, ?int $expectedLockVersion = null, ?CarbonImmutable $now = null): array
    {
        $this->assertEnabled();
        $this->assertSuperAdmin($actorId);
        $reason = $this->requireReason($reason);
        $key = $this->requireKey($idempotencyKey);
        $now ??= CarbonImmutable::now();

        return DB::transaction(function () use ($transitionId, $actorId, $reason, $key, $pricingChoice, $expectedLockVersion, $now): array {
            $old = $this->lockedRow($transitionId);
            $businessId = (string) $old->business_id;
            $hash = $this->hash(['kind' => 'reschedule', 'from' => $transitionId, 'pricing' => $pricingChoice ?? $old->pricing_choice]);
            if ($replayed = $this->replay($businessId, $key, $hash)) {
                return ['transition' => $replayed, 'replayed' => true];
            }
            $business = Business::withoutGlobalScopes()->whereKey($businessId)->firstOrFail();
            $this->assertPending($old);
            $this->assertVersion($old, $expectedLockVersion);
            $choice = $pricingChoice ?? $old->pricing_choice;
            $this->validateTargetInputs(Model::MODEL_PAYG, null, $choice, $businessId);
            $subscription = $this->lockedCurrentSubscription($businessId);
            $boundary = $this->readiness->paidBoundary($businessId);
            if ($boundary === null || $boundary->lessThanOrEqualTo($now)) {
                throw new TransitionException('COMMERCIAL_MODEL_RESCHEDULE_NOT_APPLICABLE', 'The paid period has already ended, so there is no later boundary to move to. Retry the transition once its blockers are fixed, cancel it, or switch now.', 409, ['next_steps' => ['retry', 'cancel', 'switch_now']]);
            }
            if ($old->status === Transition::STATUS_SCHEDULED && $old->effective_at !== null && $boundary->equalTo(CarbonImmutable::instance($old->effective_at)) && $choice === $old->pricing_choice) {
                throw new TransitionException('COMMERCIAL_MODEL_RESCHEDULE_NOOP', 'The transition is already scheduled for the end of the paid period.', 409);
            }
            $readiness = $this->readiness->preview($business, Model::MODEL_PAYG, $boundary, $old->id, null);
            if (! $readiness['eligible']) {
                throw new TransitionException('COMMERCIAL_MODEL_NOT_READY', 'The transition cannot be rescheduled yet. Every blocker is listed; nothing was changed.', 409, ['blockers' => $readiness['blockers'], 'readiness' => $readiness]);
            }
            $newId = (string) Str::uuid();
            $this->mutate($old, ['status' => Transition::STATUS_SUPERSEDED, 'superseded_at' => $now, 'supersede_reason' => 'rescheduled', 'replaced_by_id' => $newId, 'recovery_notes' => null]);
            $row = $this->createScheduled($businessId, $subscription, $boundary, $actorId, $reason, $key, $hash, $choice, $readiness, $old->id, $newId);
            $this->audit->record($businessId, 'billing_model.transition_rescheduled', $row, 'user', $actorId, $reason, null, [
                'transition_id' => $old->id, 'effective_at' => $old->effective_at?->toIso8601String(), 'status' => $old->status,
            ], ['transition_id' => $row->id, 'effective_at' => $boundary->toIso8601String()], 'billing-model-rescheduled:'.$row->id);

            return ['transition' => $row, 'replayed' => false];
        });
    }

    /** Re-runs a blocked or failed transition now, once its blockers are fixed. Returns the row in whatever state it ends (executed, blocked again, failed, superseded). Idempotent once executed. */
    public function retry(string $transitionId, string $actorId, ?string $reason = null, ?int $expectedLockVersion = null, ?CarbonImmutable $now = null): Transition
    {
        $this->assertEnabled();
        $this->assertSuperAdmin($actorId);
        $now ??= CarbonImmutable::now();
        $probe = Transition::query()->find($transitionId) ?? throw new TransitionException('COMMERCIAL_MODEL_TRANSITION_NOT_FOUND', 'The transition does not exist.', 404);
        if ($probe->status === Transition::STATUS_EXECUTED && $probe->kind === Transition::KIND_SCHEDULED) {
            return $probe;                                                      // idempotent
        }

        return $this->execute($transitionId, $now, $actorId, true, $expectedLockVersion, $reason);
    }

    // ---- execution ------------------------------------------------------------------------------------------------------------

    /**
     * The executor job body: runs every scheduled transition whose time has come, and re-checks the blocked ones, at most once per
     * `transitions.retry_minutes` each. A temporary blocker leaves a scheduled row scheduled (owner intent survives); `grace_hours` after its
     * effective time an unexecuted row is recovered (executed if eligible, else blocked, which restores renewal invoicing). A failed row is
     * left for a SuperAdmin. Does nothing while transitions or servicing are switched off (the rows simply stay scheduled).
     *
     * @return array{disabled: bool, due: int, executed: int, blocked: int, superseded: int, failed: int}
     */
    public function executeDue(?CarbonImmutable $now = null, int $limit = 100): array
    {
        $now ??= CarbonImmutable::now();
        $summary = ['disabled' => false, 'due' => 0, 'executed' => 0, 'blocked' => 0, 'superseded' => 0, 'failed' => 0];
        if (! $this->enabled() || ! (bool) config('commercial_billing.monthly.servicing_enabled')) {
            $summary['disabled'] = true;

            return $summary;
        }
        $ids = Transition::query()->whereIn('status', [Transition::STATUS_SCHEDULED, Transition::STATUS_BLOCKED])->where('effective_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('blocked_at')->orWhere('blocked_at', '<=', $now->subMinutes($this->retryMinutes())))->orderBy('effective_at')->limit($limit)->pluck('id');
        $summary['due'] = $ids->count();
        foreach ($ids as $id) {
            try {
                $row = $this->execute((string) $id, $now, null, false, null, null);
                $key = match ($row->status) {
                    Transition::STATUS_EXECUTED => 'executed', Transition::STATUS_BLOCKED => 'blocked', Transition::STATUS_SUPERSEDED => 'superseded', Transition::STATUS_FAILED => 'failed', default => null,
                };
                if ($key !== null) {
                    $summary[$key]++;
                }
            } catch (Throwable $e) {
                $summary['failed']++;
                report($e);
            }
        }

        return $summary;
    }

    /**
     * Runs one transition under the business lock: re-validates status, lock_version, from_model and readiness at this moment (MT-4).
     *  - premise gone (model or subscription changed, coverage extended)  -> `superseded`, never executes (MT-5)
     *  - readiness fails                                                  -> `blocked` with every reason, SuperAdmin notice event, no retry
     *  - an unexpected error while switching                               -> the switch is rolled back, row `failed`
     *  - all passes                                                       -> history row at the real time, subscription closed, `executed`
     */
    public function execute(string $transitionId, CarbonImmutable $now, ?string $actorId, bool $retry, ?int $expectedLockVersion, ?string $note): Transition
    {
        $probe = Transition::query()->find($transitionId) ?? throw new TransitionException('COMMERCIAL_MODEL_TRANSITION_NOT_FOUND', 'The transition does not exist.', 404);

        return DB::transaction(function () use ($probe, $now, $actorId, $retry, $expectedLockVersion, $note): Transition {
            $business = SubscriptionLocks::lockBusiness((string) $probe->business_id);              // business first
            $subscription = $probe->subscription_id !== null ? BusinessSubscription::query()->whereKey($probe->subscription_id)->lockForUpdate()->first() : null;
            $row = Transition::query()->whereKey($probe->id)->lockForUpdate()->firstOrFail();         // then the transition
            $allowed = $retry ? [Transition::STATUS_BLOCKED, Transition::STATUS_FAILED, Transition::STATUS_SCHEDULED] : [Transition::STATUS_SCHEDULED, Transition::STATUS_BLOCKED];
            if (! in_array($row->status, $allowed, true)) {
                if ($retry && ! $row->isPending() && $row->status !== Transition::STATUS_EXECUTED) {
                    throw new TransitionException('COMMERCIAL_MODEL_TRANSITION_NOT_PENDING', "The transition is {$row->status} and cannot be retried.", 409);
                }

                return $row;                                                                           // already handled by a competing runner: nothing to do
            }
            $this->assertVersion($row, $expectedLockVersion);
            if ($row->effective_at !== null && CarbonImmutable::instance($row->effective_at)->greaterThan($now)) {
                if ($retry) {
                    throw new TransitionException('COMMERCIAL_MODEL_TRANSITION_NOT_DUE', 'The transition is not due yet.', 409, ['effective_at' => $row->effective_at->toIso8601String()]);
                }

                return $row;
            }
            if (! $retry && $row->blocked_at !== null && ($row->status === Transition::STATUS_BLOCKED || $now->lessThan(PendingTransitionGuard::staleAfter(CarbonImmutable::instance($row->effective_at)))) && CarbonImmutable::instance($row->blocked_at)->greaterThan($now->subMinutes($this->retryMinutes()))) {
                return $row;                                                                           // checked a moment ago (also by a competing runner): bounded cadence
            }

            if ($premise = $this->premiseGone($row, $business, $subscription)) {
                $updated = $this->mutate($row, ['status' => Transition::STATUS_SUPERSEDED, 'superseded_at' => $now, 'supersede_reason' => $premise, 'recovery_notes' => null]);
                $this->audit->record((string) $row->business_id, 'billing_model.transition_superseded', $updated, $actorId ? 'user' : 'system', $actorId, $note, null, ['status' => $row->status], ['status' => Transition::STATUS_SUPERSEDED, 'reason' => $premise], 'billing-model-superseded:'.$row->id);

                return $updated;
            }

            $readiness = $this->readiness->preview($business, $row->to_model, null, $row->id, $row->plan_version_id);   // a transition never blocks itself
            $release = [];
            if (! $readiness['eligible']) {
                $release = $this->releasableInvoices($row, $subscription, $readiness);
                if ($release === []) {
                    return $this->notReady($row, $readiness, $now, $actorId, $retry);
                }
            }

            $historyId = (string) Str::uuid();
            try {
                $result = DB::transaction(function () use ($business, $row, $subscription, $now, $actorId, $historyId, $readiness, $release) {
                    $closed = $release === [] ? [] : app(SubscriptionInvoiceService::class)->voidOpenInvoicesForCancellation($subscription, 'Billing model changed to pay-as-you-go: the unused, unpaid reactivation invoice was closed', $actorId, $now);
                    if (count($closed) !== count($release)) {
                        throw new TransitionException(self::INVOICE_RELEASE_MISMATCH, 'An invoice that was to be closed could not be closed; nothing was changed. Check the restaurant\'s open subscription invoices (a payment may have just been attached), then retry.', 409, ['expected' => count($release), 'closed' => count($closed)]);
                    }

                    return $this->perform($business, $row->from_model, $row->to_model, $subscription, $now, $actorId ?? (string) $row->scheduled_by_id, (string) $row->reason, (string) $row->id, $historyId, $readiness, $row->plan_version_id, $row->pricing_choice, 'transition_scheduled') + ($closed === [] ? [] : ['closed_invoice_ids' => array_map(fn ($i) => (string) $i->id, $closed)]);
                });
            } catch (Throwable $e) {
                if ($e instanceof TransitionException && $e->errorCode === self::INVOICE_RELEASE_MISMATCH) {
                    // Recoverable: the savepoint rolled back every void, so nothing is partly closed. The row stays `blocked` (re-checked automatically), not
                    // `failed`, with an audit record, and the next check re-evaluates the invoices from scratch.
                    $reasons = array_merge($this->reasonsOf($readiness), [['code' => self::INVOICE_RELEASE_MISMATCH, 'message' => $e->getMessage(), 'count' => count($release), 'next_action' => self::nextAction(self::INVOICE_RELEASE_MISMATCH)]]);
                    if ($row->status === Transition::STATUS_BLOCKED && ! $retry) {
                        return $this->mutate($row, ['blocked_reasons' => $reasons, 'blocked_at' => $now, 'block_attempts' => (int) $row->block_attempts + 1, 'readiness_snapshot' => $readiness]);
                    }

                    return $this->markBlocked($row, $readiness, $now, $actorId, Transition::STATUS_BLOCKED, $reasons);
                }
                report($e);
                $codes = ['code' => $e instanceof TransitionException ? $e->errorCode : class_basename($e), 'message' => mb_substr($e->getMessage(), 0, 300)];

                return $this->markBlocked($row, $readiness, $now, $actorId, Transition::STATUS_FAILED, [$codes + ['count' => 1]]);
            }
            $updated = $this->mutate($row, [
                'status' => Transition::STATUS_EXECUTED, 'executed_at' => $now, 'executed_by_id' => $actorId, 'executed_history_id' => $historyId, 'result' => $result,
                'readiness_snapshot' => $readiness, 'blocked_reasons' => null, 'recovery_notes' => null,
            ]);
            $this->audit->record((string) $row->business_id, 'billing_model.transition_executed', $updated, $actorId ? 'user' : 'system', $actorId, $note ?? (string) $row->reason, null, ['model' => $row->from_model], [
                'model' => $row->to_model, 'kind' => 'scheduled', 'history_id' => $historyId, 'scheduled_for' => $row->effective_at?->toIso8601String(), 'retry' => $retry,
            ] + $result, 'billing-model-executed:'.$row->id);

            return $updated;
        });
    }

    // ---- reads ----------------------------------------------------------------------------------------------------------------

    /**
     * What the SuperAdmin can do about a pending transition and why (MT-4 recovery). Read only.
     *
     * @return array<string, mixed>
     */
    public function recoveryPlan(Transition $row): array
    {
        if (! $row->isPending() || $row->from_model !== Model::MODEL_MONTHLY) {
            return [];
        }
        $now = CarbonImmutable::now();
        $business = Business::withoutGlobalScopes()->whereKey($row->business_id)->first();
        $boundary = $this->readiness->paidBoundary((string) $row->business_id);
        $lapsed = $boundary !== null && $boundary->lessThanOrEqualTo($now);
        $stuck = in_array($row->status, [Transition::STATUS_BLOCKED, Transition::STATUS_FAILED], true);
        $preview = $business !== null ? $this->readiness->preview($business, $row->to_model, null, $row->id, $row->plan_version_id) : null;
        $ready = $preview !== null && $preview['eligible'];

        return [
            'blockers' => $preview === null ? [] : $this->reasonsOf($preview),
            'subscription_lapsed' => $lapsed && $stuck,
            'note' => $stuck && $lapsed
                ? 'The paid period has ended. This transition is blocked, so renewal invoicing has resumed: a reactivation invoice can be issued for the lapsed period. The transition is re-checked automatically and, when it runs, an unused unpaid reactivation invoice (no payment attached) is closed; any other open invoice, or a payment, still blocks it. Fix the blockers and retry, or cancel the transition to keep the restaurant monthly.'
                : null,
            'actions' => [
                ['action' => 'retry', 'available' => $stuck && $ready, 'description' => $stuck ? ($ready ? 'Every blocker is clear: run the transition now.' : 'Not yet: resolve the blockers first.') : 'Only for a blocked or failed transition.'],
                ['action' => 'reschedule', 'available' => $boundary !== null && $boundary->greaterThan($now), 'description' => 'Move it to the current end of the paid period (only while that is still in the future).'],
                ['action' => 'cancel', 'available' => true, 'description' => 'Keep the restaurant on the monthly model. Renewal invoicing is not suppressed (a reactivation invoice is issued if the period has lapsed).'],
                ['action' => 'switch_now', 'available' => true, 'description' => 'Cancel this transition and switch to PAYG immediately in one step (cancel_pending_transition_id). No refund is made.'],
            ],
        ];
    }

    // ---- not-ready handling (temporary blockers, stale recovery, unused reactivation invoices) -----------------------------------------

    private function retryMinutes(): int
    {
        return max(1, (int) config('commercial_billing.transitions.retry_minutes', 15));
    }

    /**
     * The open invoices that stand in the way ONLY because a blocked or late transition let a reactivation invoice be issued: when the sole
     * blocker is OPEN_SUBSCRIPTION_INVOICE and EVERY open invoice of the restaurant is an unpaid reactivation invoice issued after the
     * transition's effective time, with no pending or verified payment and no reversal behind it, the owner's confirmed intent to leave wins and
     * they are closed (existing audited cancellation void, system actor) in the same savepoint as the switch. Anything else returns [].
     *
     * @param array<string, mixed> $readiness
     *
     * @return list<SubscriptionInvoice>
     */
    private function releasableInvoices(Transition $row, ?BusinessSubscription $subscription, array $readiness): array
    {
        if ($subscription === null || $row->from_model !== Model::MODEL_MONTHLY || $row->effective_at === null || array_column($readiness['blockers'], 'code') !== ['OPEN_SUBSCRIPTION_INVOICE']) {
            return [];
        }
        $open = SubscriptionInvoice::query()->where('business_id', $row->business_id)->where('status', SubscriptionInvoice::STATUS_OPEN)->get();
        foreach ($open as $invoice) {
            $live = SubscriptionPayment::query()->where('subscription_invoice_id', $invoice->id)->whereIn('status', [SubscriptionPayment::PENDING, SubscriptionPayment::VERIFIED])->exists();
            if ($invoice->kind !== SubscriptionInvoice::KIND_REACTIVATION || (string) $invoice->subscription_id !== (string) $subscription->id || $invoice->reversed_payment_id !== null || $live
                || CarbonImmutable::instance($invoice->issued_at)->lessThan(CarbonImmutable::instance($row->effective_at))) {
                return [];
            }
        }

        return $open->all();
    }

    /** What happens to a transition that cannot run now (the caller holds the locks). */
    private function notReady(Transition $row, array $readiness, CarbonImmutable $now, ?string $actorId, bool $retry): Transition
    {
        $codes = array_column($readiness['blockers'], 'code');
        $effective = $row->effective_at !== null ? CarbonImmutable::instance($row->effective_at) : $now;
        $staleAfter = PendingTransitionGuard::staleAfter($effective);
        if ($row->status === Transition::STATUS_SCHEDULED && ! $retry) {
            if ($codes !== [] && array_diff($codes, self::TEMPORARY_BLOCKERS) === [] && $now->lessThan($staleAfter)) {
                return $this->defer($row, $readiness, $now, $staleAfter);
            }
            $blocked = $this->markBlocked($row, $readiness, $now, $actorId, Transition::STATUS_BLOCKED);
            if ($now->greaterThanOrEqualTo($staleAfter)) {
                $this->alarmStale($blocked, $codes, $now, $staleAfter);
            }

            return $blocked;
        }
        if ($row->status === Transition::STATUS_BLOCKED && ! $retry) {
            return $this->reblock($row, $readiness, $now);                                            // the automatic re-check: quiet (no audit or notice per attempt)
        }

        return $this->markBlocked($row, $readiness, $now, $actorId, Transition::STATUS_BLOCKED);
    }

    /** @return list<array<string, mixed>> */
    private function reasonsOf(array $readiness): array
    {
        return array_map(fn (array $b) => array_filter(['code' => $b['code'], 'message' => $b['message'], 'count' => $b['count'] ?? null, 'details' => $b['details'] ?? null, 'next_action' => self::nextAction((string) $b['code'])]), $readiness['blockers']);
    }

    /** A temporary blocker at the effective time: the row STAYS scheduled (the confirmed intent is kept, nothing is invoiced, no access is added), re-checked on the cadence. */
    private function defer(Transition $row, array $readiness, CarbonImmutable $now, CarbonImmutable $staleAfter): Transition
    {
        $first = (int) $row->block_attempts === 0;
        $updated = $this->mutate($row, [
            'blocked_reasons' => $this->reasonsOf($readiness), 'blocked_at' => $now, 'block_attempts' => (int) $row->block_attempts + 1, 'readiness_snapshot' => $readiness,
            'recovery_notes' => 'Waiting for a temporary blocker to clear (for example an order in progress). The restaurant\'s request to leave monthly billing is kept and re-checked every '.$this->retryMinutes()
                .' minutes until '.$staleAfter->toIso8601String().'; no renewal invoice is issued and no access is added meanwhile. After that it runs if eligible, otherwise it becomes blocked and renewal invoicing resumes.',
        ]);
        if ($first) {
            $this->audit->record((string) $row->business_id, 'billing_model.transition_deferred', $updated, 'system', null, null, null, ['status' => $row->status], [
                'status' => $row->status, 'blockers' => array_column($readiness['blockers'], 'code'), 'retry_until' => $staleAfter->toIso8601String(),
            ], 'billing-model-deferred:'.$row->id);
        }

        return $updated;
    }

    /** An automatic re-check of a blocked row that is still blocked: bookkeeping only. */
    private function reblock(Transition $row, array $readiness, CarbonImmutable $now): Transition
    {
        return $this->mutate($row, ['blocked_reasons' => $this->reasonsOf($readiness), 'blocked_at' => $now, 'block_attempts' => (int) $row->block_attempts + 1, 'readiness_snapshot' => $readiness]);
    }

    /** A scheduled transition that did not execute in time and cannot run now: audit record and an alarm line (the SuperAdmin notice event comes from markBlocked). */
    private function alarmStale(Transition $row, array $codes, CarbonImmutable $now, CarbonImmutable $staleAfter): void
    {
        $this->audit->record((string) $row->business_id, 'billing_model.transition_stale_recovered', $row, 'system', null, null, null, ['status' => Transition::STATUS_SCHEDULED], [
            'status' => $row->status, 'blockers' => $codes, 'stale_after' => $staleAfter->toIso8601String(), 'renewal_invoicing_resumes' => true,
        ], 'billing-model-stale:'.$row->id);
        Log::warning('billing_model.transition_stale', ['transition_id' => (string) $row->id, 'business_id' => (string) $row->business_id, 'blockers' => $codes, 'stale_after' => $staleAfter->toIso8601String()]);
    }

    // ---- internals ------------------------------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function perform(Business $business, string $from, string $to, ?BusinessSubscription $subscription, CarbonImmutable $now, string $actorId, string $reason, string $transitionId, string $historyId, array $readiness, ?string $planVersionId, ?string $pricingChoice, string $source): array
    {
        $businessId = (string) $business->id;
        if ($to === Model::MODEL_MONTHLY) {
            $version = SubscriptionPlanVersion::query()->findOrFail($planVersionId);
            $created = $this->enrollment->enrollWithContext($business, $version, $actorId, $reason, MonthlyEnrollmentService::SOURCE_TRANSITION, $now, ['id' => $historyId, 'source_transition_id' => $transitionId, 'readiness_snapshot' => $readiness]);
            $firstInvoice = $this->issueFirstInvoice((string) $created->id, $now);
            $this->raiseSwitched(SubscriptionLifecycleEvent::MODEL_SWITCHED_TO_MONTHLY, $businessId, (string) $created->id, $transitionId, $now, $from, $to);

            return [
                'history_id' => $historyId, 'subscription_id' => $created->id, 'plan_version_id' => $version->id, 'grace_allowed' => (bool) $created->grace_allowed,
                'trial_ends_at' => $created->trial_ends_at?->toIso8601String(), 'first_invoice_id' => $firstInvoice?->id, 'wallet' => 'untouched', 'money_movement' => 'none',
            ];
        }

        $pricing = $this->modes->establishPaygPricing($business, (string) $pricingChoice, $actorId);
        $this->history->append($businessId, Model::MODEL_PAYG, $source, $actorId, $reason, $now, [
            'id' => $historyId, 'previous_model' => $from, 'readiness_snapshot' => $readiness, 'source_transition_id' => $transitionId,
        ]);
        $closed = false;
        if ($subscription !== null) {
            $closed = $this->closeSubscription($subscription, $now);
            $this->raiseSwitched(SubscriptionLifecycleEvent::MODEL_SWITCHED_TO_PAYG, $businessId, (string) $subscription->id, $transitionId, $now, $from, $to);
        }

        return ['history_id' => $historyId, 'pricing_version_id' => (string) $pricing->id, 'pricing_choice' => $pricingChoice, 'subscription_id' => $subscription?->id, 'subscription_closed' => $closed, 'wallet' => 'untouched', 'money_movement' => 'none'];
    }

    /**
     * QA-BILL-13: the first invoice is issued inside the switch, by the same issuer and the same rule the scheduled `subscriptions:issue-invoices`
     * uses (issueDue: nothing before the lead window of a still-running trial, one invoice per issue_key and period), so the scheduled run finds
     * it and issues nothing more. Like that command it only runs while monthly servicing is on. A failure here never undoes the owner's switch:
     * the savepoint is rolled back, it is logged, and the next scheduled run issues the invoice.
     */
    private function issueFirstInvoice(string $subscriptionId, CarbonImmutable $now): ?SubscriptionInvoice
    {
        if (! config('commercial_billing.monthly.servicing_enabled')) {
            return null;
        }
        try {
            return app(SubscriptionInvoiceService::class)->issueDue($subscriptionId, $now);
        } catch (Throwable $e) {
            Log::error('First subscription invoice could not be issued at the billing-model switch; the scheduled run will issue it.', ['subscription_id' => $subscriptionId, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return null;
        }
    }

    /** QA-BILL-2: the customer is told the model changed (instead of a "subscription cancelled" notice). Raised after commit, deduped per transition. */
    private function raiseSwitched(string $kind, string $businessId, string $subscriptionId, string $transitionId, CarbonImmutable $now, string $from, string $to): void
    {
        DB::afterCommit(fn () => event(new SubscriptionLifecycleEvent($kind, $businessId, $subscriptionId, $transitionId, "model-switched:{$transitionId}", $now, ['from_model' => $from, 'to_model' => $to])));
    }

    /** Closes the subscription at the switch (no refund, no money movement). Idempotent. */
    private function closeSubscription(BusinessSubscription $subscription, CarbonImmutable $now): bool
    {
        [, $locked] = SubscriptionLocks::lock((string) $subscription->id);
        $alreadyClosed = $locked->current_guard === null && $locked->cancelled_at !== null && CarbonImmutable::instance($locked->cancelled_at)->lessThanOrEqualTo($now);
        if ($alreadyClosed) {
            return false;
        }
        $cancelledAt = $locked->cancelled_at !== null && CarbonImmutable::instance($locked->cancelled_at)->lessThanOrEqualTo($now) ? $locked->cancelled_at : $now;
        $updated = SubscriptionLocks::mutate($locked, [
            'cancel_at_period_end' => false, 'cancelled_at' => $cancelledAt, 'cancel_reason' => 'Billing model changed to pay-as-you-go',
            'scheduled_plan_version_id' => null, 'scheduled_effective_period_start' => null, 'scheduled_notice_at' => null,
        ]);
        $this->recorder->record($updated, $now, 'billing_model_transition');

        return true;
    }

    /** @param array<int, array<string, mixed>>|null $override */
    private function markBlocked(Transition $row, array $readiness, CarbonImmutable $now, ?string $actorId, string $status, ?array $override = null): Transition
    {
        $reasons = $override ?? $this->reasonsOf($readiness);
        $subscription = $row->subscription_id !== null ? BusinessSubscription::query()->find($row->subscription_id) : null;
        $boundary = $subscription ? $this->reader->statusOf($subscription, $now)->coveredUntil : null;
        $lapsed = $boundary !== null && $boundary->lessThanOrEqualTo($now);
        $listed = implode(' ', array_map(fn (array $r) => '['.($r['code'] ?? '?').'] '.($r['next_action'] ?? self::nextAction((string) ($r['code'] ?? ''))), $reasons));
        $notes = ($status === Transition::STATUS_FAILED ? 'The switch failed unexpectedly and was rolled back completely. Nothing changed. Retry, or cancel.' : 'Blocked by: '.$listed.' Then retry, or cancel the transition, or switch now.')
            .($lapsed ? ' The paid period has ended and a blocked transition no longer suppresses renewal invoicing, so a reactivation invoice can be issued for the lapsed period. The transition is re-checked automatically; when it runs, an unused unpaid reactivation invoice is closed. Cancel the transition if the restaurant should stay monthly.' : '');
        $updated = $this->mutate($row, [
            'status' => $status, 'blocked_reasons' => $reasons, 'blocked_at' => $now, 'block_attempts' => (int) $row->block_attempts + 1, 'recovery_notes' => $notes, 'readiness_snapshot' => $readiness,
        ]);
        $this->audit->record((string) $row->business_id, $status === Transition::STATUS_FAILED ? 'billing_model.transition_failed' : 'billing_model.transition_blocked', $updated, $actorId ? 'user' : 'system', $actorId, null, null, ['status' => $row->status], [
            'status' => $status, 'blockers' => array_column($reasons, 'code'), 'attempt' => $updated->block_attempts,
        ], 'billing-model-blocked:'.$row->id.':'.$updated->lock_version);
        $businessId = (string) $row->business_id;
        $subscriptionId = (string) ($row->subscription_id ?? '');
        $rowId = (string) $row->id;
        $attempt = (int) $updated->block_attempts;
        $codes = array_values(array_filter(array_column($reasons, 'code')));
        DB::afterCommit(fn () => event(new SubscriptionLifecycleEvent(SubscriptionLifecycleEvent::MODEL_TRANSITION_BLOCKED, $businessId, $subscriptionId, $rowId, "model-transition-blocked:{$rowId}:{$attempt}", $now, [
            'status' => $status, 'attempt' => $attempt, 'blocker_codes' => implode(',', $codes),
        ])));

        return $updated;
    }

    /** The reason the premise of a scheduled transition no longer holds, or null. */
    private function premiseGone(Transition $row, Business $business, ?BusinessSubscription $subscription): ?string
    {
        $businessId = (string) $business->id;
        if ($this->modes->modelOrNull($businessId) !== $row->from_model) {
            return 'model_changed';
        }
        if ($row->from_model === Model::MODEL_MONTHLY) {
            $latest = $this->reader->subscriptionFor($businessId);
            if ($subscription === null || $latest === null || (string) $latest->id !== (string) $subscription->id) {
                return 'subscription_replaced';
            }
            $covered = $this->reader->statusOf($subscription)->coveredUntil;
            if ($covered !== null && $row->effective_at !== null && $covered->greaterThan(CarbonImmutable::instance($row->effective_at))) {
                return 'coverage_extended';               // a later period was paid or granted: this boundary is no longer the end
            }
        }

        return null;
    }

    private function createScheduled(string $businessId, BusinessSubscription $subscription, ?CarbonImmutable $boundary, string $actorId, string $reason, string $key, string $hash, ?string $pricingChoice, array $readiness, ?string $previousId, ?string $id = null): Transition
    {
        $row = new Transition;
        $row->forceFill([
            'id' => $id ?? (string) Str::uuid(), 'business_id' => $businessId, 'from_model' => Model::MODEL_MONTHLY, 'to_model' => Model::MODEL_PAYG, 'kind' => Transition::KIND_SCHEDULED,
            'status' => Transition::STATUS_SCHEDULED, 'effective_at' => $boundary, 'pricing_choice' => $pricingChoice, 'subscription_id' => $subscription->id, 'reason' => $reason,
            'scheduled_by_id' => $actorId, 'idempotency_key' => $key, 'request_hash' => $hash, 'lock_version' => 0, 'readiness_snapshot' => $readiness, 'previous_transition_id' => $previousId,
        ])->save();

        return $row;
    }

    private function cancelPendingForSwitch(string $businessId, string $pendingId, string $actorId, string $reason, CarbonImmutable $now): void
    {
        $pending = Transition::query()->whereKey($pendingId)->where('business_id', $businessId)->lockForUpdate()->first();
        if ($pending === null || ! in_array($pending->status, [Transition::STATUS_BLOCKED, Transition::STATUS_FAILED], true)) {
            throw new TransitionException('COMMERCIAL_MODEL_TRANSITION_NOT_BLOCKED', 'Only a blocked or failed transition of this restaurant can be cancelled by an immediate switch. A scheduled one must be cancelled explicitly first.', 409);
        }
        $updated = $this->mutate($pending, ['status' => Transition::STATUS_CANCELLED, 'cancelled_at' => $now, 'cancelled_by_id' => $actorId, 'cancel_reason' => 'Cancelled by an immediate switch: '.$reason, 'recovery_notes' => null]);
        $this->audit->record($businessId, 'billing_model.transition_cancelled', $updated, 'user', $actorId, $reason, null, ['status' => $pending->status], ['status' => Transition::STATUS_CANCELLED, 'by' => 'immediate_switch'], 'billing-model-cancelled:'.$pending->id);
    }

    private function replay(string $businessId, string $key, string $hash): ?Transition
    {
        $existing = Transition::query()->where('business_id', $businessId)->where('idempotency_key', $key)->first();
        if ($existing === null) {
            return null;
        }
        if ($existing->request_hash !== $hash) {
            throw new TransitionException('IDEMPOTENCY_KEY_REUSED', 'This idempotency key was already used for a different request.', 422);
        }
        if (in_array($existing->status, [Transition::STATUS_CANCELLED, Transition::STATUS_SUPERSEDED], true)) {
            // A replay must never revive, recreate or pretend to be a live operation that was withdrawn: the caller needs a fresh key.
            throw new TransitionException('IDEMPOTENCY_KEY_CONSUMED', "The request made with this key is {$existing->status}. It is not repeated; start a new request with a new idempotency key.", 409, [
                'transition_id' => (string) $existing->id, 'status' => $existing->status,
            ]);
        }

        return $existing;
    }

    private function lockedCurrentSubscription(string $businessId): BusinessSubscription
    {
        $subscription = BusinessSubscription::query()->where('business_id', $businessId)->where('current_guard', BusinessSubscription::GUARD_CURRENT)->lockForUpdate()->first();
        if ($subscription === null) {
            throw new TransitionException('SUBSCRIPTION_NOT_FOUND', 'The restaurant has no current subscription.', 404);
        }

        return $subscription;
    }

    private function lockedRow(string $transitionId): Transition
    {
        $probe = Transition::query()->find($transitionId) ?? throw new TransitionException('COMMERCIAL_MODEL_TRANSITION_NOT_FOUND', 'The transition does not exist.', 404);
        SubscriptionLocks::lockBusiness((string) $probe->business_id);                       // business first, then the subscription, then the row
        if ($probe->subscription_id !== null) {
            BusinessSubscription::query()->whereKey($probe->subscription_id)->lockForUpdate()->first();
        }

        return Transition::query()->whereKey($transitionId)->lockForUpdate()->firstOrFail();
    }

    private function assertPending(Transition $row): void
    {
        if (! $row->isPending()) {
            throw new TransitionException('COMMERCIAL_MODEL_TRANSITION_NOT_PENDING', "The transition is {$row->status}; only a pending transition can be changed.", 409, ['status' => $row->status]);
        }
    }

    private function assertVersion(Transition $row, ?int $expected): void
    {
        if ($expected !== null && (int) $row->lock_version !== $expected) {
            throw new TransitionException('COMMERCIAL_MODEL_TRANSITION_VERSION_CONFLICT', 'The transition changed since it was read. Reload and try again.', 409);
        }
    }

    /** Optimistic write on top of the row lock; only a pending row can change. @param array<string, mixed> $attributes */
    private function mutate(Transition $row, array $attributes): Transition
    {
        foreach (['blocked_reasons', 'result', 'readiness_snapshot'] as $json) {
            if (array_key_exists($json, $attributes) && $attributes[$json] !== null) {
                $attributes[$json] = json_encode($attributes[$json], JSON_THROW_ON_ERROR);
            }
        }
        $version = (int) $row->lock_version;
        $affected = DB::table('business_commercial_model_transitions')->where('id', $row->id)->where('lock_version', $version)->whereIn('status', Transition::PENDING)
            ->update($attributes + ['lock_version' => $version + 1, 'updated_at' => now()]);
        if ($affected !== 1) {
            throw new TransitionException('COMMERCIAL_MODEL_TRANSITION_VERSION_CONFLICT', 'The transition changed while this action was running. Reload and try again.', 409);
        }

        return $row->fresh();
    }

    private function validateTargetInputs(string $to, ?string $planVersionId, ?string $pricingChoice, ?string $businessId = null): void
    {
        if ($to === Model::MODEL_MONTHLY && ($planVersionId === null || $planVersionId === '')) {
            throw new TransitionException('PLAN_VERSION_REQUIRED', 'Choose the published plan version the restaurant will start on.', 422);
        }
        if ($to === Model::MODEL_PAYG && ! in_array($pricingChoice, [BillingModeService::PRICING_PAYG_TERMS, BillingModeService::PRICING_KEEP_CURRENT], true)) {
            throw new TransitionException('PRICING_CHOICE_REQUIRED', 'Choose how the restaurant is priced on PAYG: '.BillingModeService::PRICING_PAYG_TERMS.' or '.BillingModeService::PRICING_KEEP_CURRENT.'.', 422);
        }
        if ($to === Model::MODEL_PAYG && $pricingChoice === BillingModeService::PRICING_KEEP_CURRENT && $businessId !== null
            && app(CommercialPricingVersionService::class)->resolve($businessId, CarbonImmutable::now()) === null) {
            throw new TransitionException('PRICING_NOTHING_TO_KEEP', 'The restaurant has no pricing to keep. Choose '.BillingModeService::PRICING_PAYG_TERMS.'.', 422);
        }
    }

    private function assertEnabled(): void
    {
        if (! $this->enabled()) {
            throw new TransitionException('COMMERCIAL_MODEL_TRANSITIONS_DISABLED', 'Billing-model transitions are switched off.', 409);
        }
    }

    /** A row the owner may withdraw: made through the owner door (its reason) by a non-SuperAdmin who is an owner of that restaurant. A SuperAdmin schedule, reschedule or recovery never qualifies. */
    public function isOwnerRequest(Transition $row): bool
    {
        if ($row->reason !== self::OWNER_REASON || $row->scheduled_by_id === null) {
            return false;
        }
        $maker = User::query()->find($row->scheduled_by_id);

        return $maker !== null && ! $maker->is_superadmin && $this->isOwnerOf((string) $maker->id, (string) $row->business_id);
    }

    private function isOwnerOf(string $userId, string $businessId): bool
    {
        return \App\Models\BusinessMember::query()->where('business_id', $businessId)->where('user_id', $userId)->where('is_active', true)->where('role', \App\Enums\BusinessMemberRole::OWNER->value)->exists();
    }

    private function assertOwnerOf(string $userId, string $businessId): void
    {
        if (! $this->isOwnerOf($userId, $businessId)) {
            throw new TransitionException('COMMERCIAL_MODEL_FORBIDDEN', 'Only the restaurant owner can ask for this change.', 403);
        }
    }

    private function assertSuperAdmin(string $actorId): void
    {
        $actor = User::query()->find($actorId);
        if ($actor === null || ! $actor->is_superadmin) {
            throw new TransitionException('COMMERCIAL_MODEL_FORBIDDEN', 'Only a SuperAdmin can change a restaurant\'s billing model.', 403);
        }
    }

    private function requireReason(string $reason): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new TransitionException('REASON_REQUIRED', 'A reason of at least 5 characters is required.', 422);
        }

        return mb_substr($reason, 0, 500);
    }

    private function requireKey(string $key): string
    {
        $key = trim($key);
        if ($key === '' || mb_strlen($key) > 191) {
            throw new TransitionException('IDEMPOTENCY_KEY_REQUIRED', 'An idempotency key of 1 to 191 characters is required.', 422);
        }

        return $key;
    }

    /** @param array<string, mixed> $parts */
    private function hash(array $parts): string
    {
        ksort($parts);

        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
    }
}
