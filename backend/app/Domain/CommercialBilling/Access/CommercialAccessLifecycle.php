<?php

namespace App\Domain\CommercialBilling\Access;

use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessCommercialAccessState;
use App\Models\BusinessCommercialAccessTransition;
use App\Models\WalletTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The commercial access lifecycle of a PAYG restaurant after its free trial (Phase 7, contract §11a):
 *
 *   healthy ──funds below the admission floor──▶ grace ──grace length elapsed──▶ paused
 *      ▲                                           │                               │
 *      └───────────── available funds reach the admission floor again ◀────────────┘
 *
 * - It is ONE dimension. Approval, manual suspension, security and tenant authorization are checked before it everywhere and
 *   always win; a funded wallet never lifts a suspension, and this class never writes `is_active`.
 * - It never decides a WhatsApp AI order. Every paid AI order needs its exact commission held in the wallet when it is
 *   created (WalletOrderLifecycle::reserveForOrder, under the wallet row lock); grace cannot admit an order the wallet cannot
 *   cover, and an expired, unfunded trial refuses new paid AI orders immediately, whatever this state says.
 * - It only restricts public QR / web order intake, and only in enforce mode with a configured grace length.
 *
 * Determinism: decide() derives the state from the durable row, the live wallet and the clock, so a pause takes effect at
 * the exact second the grace ends even if no job has run yet. reconcile() records each change once, under a row lock on the
 * restaurant's state row (always taken last: after the business and wallet locks of any caller), as an immutable transition
 * numbered per restaurant. Replays, retries and parallel triggers find nothing to change and write nothing.
 *
 * Grace is not reset by funds that come and go: a new episode continues the previous episode's clock unless the total of
 * verified, non-reversed top-ups has grown since that episode started (released holds, refunds and recalled money never reset it). An episode that began while only observing gets a full grace when
 * enforcement starts. Recovery needs available funds (verified money only: pending top-ups are never funds) that reach
 * the admission floor; the trial is never restarted and no charge is touched.
 */
final class CommercialAccessLifecycle
{
    public const TRIGGER_WALLET = 'wallet_change';

    public const TRIGGER_SCHEDULE = 'scheduled_reconciliation';

    public const TRIGGER_MANUAL = 'manual';

    public function __construct(
        private readonly CommercialAccessPolicySettings $settings,
        private readonly BusinessAccessPolicy $access,
        private readonly WalletService $wallet,
        private readonly CommercialFinanceIncidentService $incidents,
    ) {}

    public function settings(): CommercialAccessPolicySettings
    {
        return $this->settings;
    }

    /** The commercial access of a restaurant right now. Read-only. */
    public function decide(Business $business): CommercialAccessDecision
    {
        if (! $this->settings->tracking()) {
            return $this->notApplicable(CommercialAccessDecision::REASON_LIFECYCLE_OFF);
        }

        return $this->derive($business, BusinessCommercialAccessState::query()->find($business->id));
    }

    /**
     * Refuses a NEW public order of a channel that the policy closes in the restaurant's current state. Call it for genuinely
     * new orders only (after the idempotency check), so a retried order that already exists is always returned.
     *
     * @throws CommercialAccessPausedException
     */
    public function assertPublicOrderingAllowed(Business $business, string $channel): void
    {
        if (! $this->decide($business)->channelOpen($channel)) {
            throw new CommercialAccessPausedException($channel);
        }
    }

    /**
     * Records the restaurant's state if it changed. Idempotent; safe to call any number of times from any trigger.
     * Returns the new transition, or null when nothing changed (or the lifecycle is off / not applicable).
     */
    public function reconcile(string $businessId, string $trigger, ?string $walletTransactionId = null): ?BusinessCommercialAccessTransition
    {
        if (! $this->settings->tracking()) {
            return null;
        }
        $business = Business::withoutGlobalScopes()->find($businessId);
        if (! $business || ! $this->access->isPrepaid($business)) {
            return null;
        }
        $this->ensureStateRow($businessId);

        return DB::transaction(function () use ($businessId, $trigger, $walletTransactionId): ?BusinessCommercialAccessTransition {
            $stored = BusinessCommercialAccessState::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
            // Read everything again under the lock: another trigger may have changed it while we waited.
            $business = Business::withoutGlobalScopes()->findOrFail($businessId);
            $this->incidents->syncNegativeBalance($businessId, $walletTransactionId);

            $decision = $this->derive($business, $stored);
            if (! $decision->tracked() || ! $this->changes($stored, $decision)) {
                return null;
            }

            $now = CarbonImmutable::now();
            $sequence = (int) $stored->sequence + 1;
            $transition = BusinessCommercialAccessTransition::query()->create([
                'business_id' => $businessId, 'sequence' => $sequence, 'from_state' => $stored->state, 'to_state' => $decision->state,
                'reason_code' => $decision->reasonCode, 'trigger' => $trigger,
                'grace_started_at' => $decision->graceStartedAt, 'grace_ends_at' => $decision->graceEndsAt, 'grace_hours' => $decision->graceHours,
                'policy_mode' => $decision->mode, 'available_minor' => (int) $decision->availableMinor, 'admission_floor_minor' => $decision->admissionFloorMinor,
                'wallet_transaction_id' => $walletTransactionId, 'grace_funding_minor' => $decision->graceFundingMinor, 'occurred_at' => $now, 'created_at' => $now,
            ]);

            $update = ['state' => $decision->state, 'reason_code' => $decision->reasonCode, 'sequence' => $sequence, 'last_transition_at' => $now];
            if ($decision->restricted()) {
                // The latest episode is kept after recovery: a later shortfall without new verified funding continues its clock.
                $update += [
                    'grace_started_at' => $decision->graceStartedAt, 'grace_ends_at' => $decision->graceEndsAt,
                    'grace_hours' => $decision->graceHours, 'grace_mode' => $decision->graceMode, 'grace_funding_minor' => $decision->graceFundingMinor,
                ];
            }
            $stored->forceFill($update)->save();

            return $transition;
        });
    }

    /**
     * Called after every committed wallet change (WalletService). Never throws: the money movement has already committed and
     * must not look failed; the scheduled reconciliation repairs a missed evaluation.
     */
    public function walletChanged(string $businessId, ?string $walletTransactionId): void
    {
        if (! $this->settings->tracking()) {
            return;
        }
        try {
            $this->reconcile($businessId, self::TRIGGER_WALLET, $walletTransactionId);
        } catch (Throwable $exception) {
            Log::error('Commercial access lifecycle could not be evaluated after a wallet change.', [
                'business_id' => $businessId, 'wallet_transaction_id' => $walletTransactionId, 'error' => mb_substr($exception->getMessage(), 0, 300),
            ]);
        }
    }

    // --------------------------------------------------------------------------------------------------------------

    private function derive(Business $business, ?BusinessCommercialAccessState $stored): CommercialAccessDecision
    {
        if (! $this->access->isPrepaid($business)) {
            return $this->notApplicable(CommercialAccessDecision::REASON_NOT_PREPAID);
        }
        if (($business->approval_status ?? 'approved') !== 'approved') {
            return $this->notApplicable(CommercialAccessDecision::REASON_NOT_APPROVED);
        }
        if (! $business->isTrialExpired()) {
            return $this->healthy(CommercialAccessDecision::REASON_TRIAL_ACTIVE);
        }

        $floor = $this->access->admissionFloorMinor($business);
        $available = $this->wallet->summary((string) $business->id)['available_minor'];
        if ($floor === null) {
            return $this->healthy(CommercialAccessDecision::REASON_PRICING_UNAVAILABLE, $available, null);
        }
        if ($available >= $floor) {
            return $this->healthy(CommercialAccessDecision::REASON_FUNDED, $available, $floor);
        }

        // A shortfall after the trial.
        $now = CarbonImmutable::now();
        $mode = $this->settings->effectiveMode();
        $active = $stored !== null && in_array($stored->state, [BusinessCommercialAccessState::GRACE, BusinessCommercialAccessState::PAUSED], true) && $stored->grace_started_at !== null;
        $previous = $stored?->grace_started_at !== null ? CarbonImmutable::instance($stored->grace_started_at) : null;
        // An episode that started while only observing is not held against the restaurant once enforcement begins.
        $usable = $previous !== null && ! ($mode === CommercialAccessPolicySettings::MODE_ENFORCE && $stored->grace_mode !== CommercialAccessPolicySettings::MODE_ENFORCE);
        $inherited = false;
        $funding = $this->verifiedFundingMinor((string) $business->id);
        // New verified money since the previous episode started = the total of verified, non-reversed top-ups grew. A count
        // of money, not a timestamp, so events within one second are ordered exactly.
        $newFunding = $stored?->grace_funding_minor === null || $funding > (int) $stored->grace_funding_minor;

        if ($active && $usable) {
            [$start, $hours, $episodeMode, $marker] = [$previous, $stored->grace_hours ?? $this->settings->graceHours(), $stored->grace_mode, $stored->grace_funding_minor];
        } elseif (! $active && $usable && ! $newFunding) {
            [$start, $hours, $episodeMode, $marker, $inherited] = [$previous, $stored->grace_hours ?? $this->settings->graceHours(), $stored->grace_mode, $stored->grace_funding_minor, true];
        } else {
            [$start, $hours, $episodeMode, $marker] = [$now, $this->settings->graceHours(), $mode, $funding];
        }

        $ends = $hours !== null ? $start->addHours($hours) : null;
        $paused = $ends !== null && $now->greaterThanOrEqualTo($ends);
        $state = $paused ? CommercialAccessDecision::STATE_PAUSED : CommercialAccessDecision::STATE_GRACE;
        $reason = ! $paused ? CommercialAccessDecision::REASON_INSUFFICIENT_FUNDS
            : ($inherited ? CommercialAccessDecision::REASON_GRACE_ALREADY_USED : CommercialAccessDecision::REASON_GRACE_ELAPSED);

        return new CommercialAccessDecision(
            $state, $reason, $mode, $this->settings->enforcing(), $start, $ends, $hours, $available, $floor, $this->channelsFor($state, $business), $episodeMode,
            $marker === null ? null : (int) $marker,
        );
    }

    /** All verified top-up money credited to the wallet and not reversed (integer paisa). Pending top-ups are never counted. */
    private function verifiedFundingMinor(string $businessId): int
    {
        return (int) WalletTransaction::withoutGlobalScopes()
            ->where('business_id', $businessId)->where('type', WalletTransaction::TYPE_CREDIT)->where('source_type', WalletService::SOURCE_TOPUP)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))->from('wallet_transactions as r')->whereColumn('r.reverses_transaction_id', 'wallet_transactions.id');
            })
            ->sum('amount_minor');
    }

    private function changes(BusinessCommercialAccessState $stored, CommercialAccessDecision $decision): bool
    {
        if ($stored->state !== $decision->state) {
            return true;
        }
        if (! $decision->restricted()) {
            return false;
        }
        $storedStart = $stored->grace_started_at?->getTimestamp();

        return $storedStart !== $decision->graceStartedAt?->getTimestamp() || $stored->grace_mode !== $decision->graceMode;
    }

    /** @return array<string, bool> */
    private function channelsFor(string $state, ?Business $business = null): array
    {
        $channels = [];
        foreach (CommercialAccessPolicySettings::CHANNELS as $channel) {
            $restricted = in_array($state, [CommercialAccessDecision::STATE_GRACE, CommercialAccessDecision::STATE_PAUSED], true);
            $channels[$channel] = ! ($this->settings->enforcing() && $restricted) || $this->settings->channelOpen($state, $channel)
                // Optionally (COMMERCIAL_ACCESS_FREE_CHANNELS_STAY_OPEN): a channel the SuperAdmin does not charge is never paused by an empty wallet.
                || ($business !== null && config('commercial_billing.access_lifecycle.free_channels_stay_open') && ! $this->access->isChannelCharged($business, $channel));
        }

        return $channels;
    }

    private function healthy(string $reason, ?int $available = null, ?int $floor = null): CommercialAccessDecision
    {
        return new CommercialAccessDecision(
            CommercialAccessDecision::STATE_HEALTHY, $reason, $this->settings->effectiveMode(), $this->settings->enforcing(),
            null, null, null, $available, $floor, $this->channelsFor(CommercialAccessDecision::STATE_HEALTHY),
        );
    }

    private function notApplicable(string $reason): CommercialAccessDecision
    {
        return new CommercialAccessDecision(
            CommercialAccessDecision::STATE_NOT_APPLICABLE, $reason, $this->settings->effectiveMode(), $this->settings->enforcing(),
            channels: $this->channelsFor(CommercialAccessDecision::STATE_NOT_APPLICABLE),
        );
    }

    private function ensureStateRow(string $businessId): void
    {
        if (BusinessCommercialAccessState::query()->whereKey($businessId)->exists()) {
            return;
        }
        $now = now();
        // insertOrIgnore: a parallel trigger may create it first; either way exactly one row exists.
        DB::table('business_commercial_access_states')->insertOrIgnore([
            'business_id' => $businessId, 'state' => BusinessCommercialAccessState::HEALTHY, 'reason_code' => 'INITIAL',
            'sequence' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
}
