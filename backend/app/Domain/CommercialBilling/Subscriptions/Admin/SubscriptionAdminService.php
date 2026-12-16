<?php

namespace App\Domain\CommercialBilling\Subscriptions\Admin;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAuditService;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionException;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionLocks;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionPeriodAppender;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader;
use App\Models\Business;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessSubscription;
use App\Models\CommercialAuditRecord;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * SuperAdmin controls over a restaurant's monthly subscription (Phase 4, spec §8.6-8.7). A thin, controlled layer over SubscriptionService:
 * it never switches billing models and never moves money. Every command
 *  - runs in one transaction that takes the business row lock FIRST (the lock order of spec §17), then lets the service take the subscription lock;
 *  - is refused while a billing-model transition is pending for the restaurant (COMMERCIAL_MODEL_TRANSITION_PENDING);
 *  - is idempotent when the caller sends an Idempotency-Key: the same key and the same request replays (no second effect), the same key
 *    with a different request is refused (IDEMPOTENCY_KEY_REUSED). The key lives on one `subscription.admin_command` audit row;
 *  - is audited with its reason (the service writes the domain audit row, this layer writes the command row).
 * The rollout gate (`servicing_enabled`) is enforced by the HTTP route middleware, like every other servicing mutation.
 *
 * @phpstan-type Outcome array{replayed: bool, subscription_id: string, extra: array<string, mixed>}
 */
class SubscriptionAdminService
{
    public const COMMAND_ACTION = 'subscription.admin_command';

    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly SubscriptionInvoiceService $invoices,
        private readonly SubscriptionStatusReader $reader,
        private readonly SubscriptionPeriodAppender $appender,
        private readonly BillingModeService $modes,
        private readonly PendingTransitionGuard $transitions,
        private readonly CommercialAuditService $audit,
    ) {}

    /**
     * Starts the restaurant's subscription on a published plan version. Only for a restaurant whose model history is already monthly and that
     * has no current subscription. Trial and grace rules are the service's: the trial is the restaurant's own (never repeated) and a
     * restaurant that has had a subscription before gets none again (A-2). The initial invoice is issued when it is due.
     *
     * @return Outcome
     */
    public function assign(string $businessId, string $versionId, string $reason, string $actorId, ?string $key = null, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $reason = $this->reason($reason);
        $outcome = $this->run($businessId, 'assign', $key, ['version_id' => $versionId], $reason, $actorId, function (Business $business) use ($versionId, $actorId, $now): array {
            if ($business->approval_status !== 'approved') {
                throw new SubscriptionException('BUSINESS_NOT_APPROVED', 'Only an approved restaurant can be given a subscription.', 409);
            }
            $model = $this->modes->modelOrNull((string) $business->id);
            if ($model !== BusinessCommercialModel::MODEL_MONTHLY) {
                throw new SubscriptionException('SUBSCRIPTION_NOT_MONTHLY', 'A subscription can only be assigned to a restaurant whose billing model is already monthly. This control never switches the billing model: use the billing-model transition.', 409, ['billing_model' => $model]);
            }
            $version = SubscriptionPlanVersion::query()->find($versionId);
            if ($version === null || $version->status !== SubscriptionPlanVersion::STATUS_PUBLISHED
                || SubscriptionPlan::query()->whereKey($version->plan_id)->value('status') === SubscriptionPlan::STATUS_ARCHIVED) {
                throw new SubscriptionException('PLAN_VERSION_NOT_AVAILABLE', 'The plan version is not published, or its plan is archived.', 422);
            }
            $subscription = $this->subscriptions->start($business, $version, $now, $actorId);

            return ['subscription_id' => (string) $subscription->id, 'extra' => ['grace_allowed' => (bool) $subscription->grace_allowed]];
        });
        // The initial invoice is issued when due (a running trial issues it inside the lead window). Safe to repeat: replays and the hourly job agree.
        $invoice = $this->invoices->issueDue($outcome['subscription_id'], $now);
        $outcome['extra']['invoice_id'] = $invoice?->id;

        return $outcome;
    }

    /**
     * @param 'period_end'|'immediate' $mode
     * @return Outcome
     */
    public function cancel(string $businessId, string $mode, string $reason, string $actorId, int $lockVersion, ?string $key = null, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $reason = $this->reason($reason);

        return $this->onCurrent($businessId, 'cancel_'.$mode, $key, ['mode' => $mode], $reason, $actorId, function (BusinessSubscription $s) use ($mode, $reason, $actorId, $lockVersion, $now): array {
            $updated = $mode === 'immediate'
                ? $this->subscriptions->cancelImmediately((string) $s->id, $reason, $actorId, $lockVersion, $now)
                : $this->subscriptions->cancelAtPeriodEnd((string) $s->id, $reason, $actorId, $lockVersion, $now);

            return ['subscription_id' => (string) $updated->id, 'extra' => ['effective_at' => $updated->cancelled_at?->toIso8601String(), 'money_movement' => 'none']];
        });
    }

    /** @return Outcome */
    public function uncancel(string $businessId, string $reason, string $actorId, int $lockVersion, ?string $key = null, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $reason = $this->reason($reason);
        $outcome = $this->onCurrent($businessId, 'uncancel', $key, [], $reason, $actorId, function (BusinessSubscription $s) use ($reason, $actorId, $lockVersion, $now): array {
            $updated = $this->subscriptions->uncancel((string) $s->id, $reason, $actorId, $lockVersion, $now);

            return ['subscription_id' => (string) $updated->id, 'extra' => []];
        });
        // While cancelling, no renewal invoice was issued; the hourly job resumes now, and an invoice already inside its lead window is issued at once.
        $invoice = $this->invoices->issueDue($outcome['subscription_id'], $now);
        $outcome['extra']['invoice_id'] = $invoice?->id;

        return $outcome;
    }

    /** @return Outcome */
    public function grantComplimentary(string $businessId, int $months, string $reason, string $actorId, int $lockVersion, string $key, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $reason = $this->reason($reason);

        return $this->onCurrent($businessId, 'complimentary', $key, ['months' => $months], $reason, $actorId, function (BusinessSubscription $s) use ($months, $reason, $actorId, $lockVersion, $now): array {
            $period = $this->subscriptions->grantComplimentary((string) $s->id, $months, $reason, $actorId, $lockVersion, $now);

            return ['subscription_id' => (string) $s->id, 'extra' => ['period_id' => $period->id, 'starts_at' => $period->starts_at->toIso8601String(), 'ends_at' => $period->ends_at->toIso8601String(), 'months' => $months]];
        });
    }

    /**
     * What scheduling `$versionId` would do: prices, the delta, the earliest effective date and the first renewal boundary at or after it.
     * No immediate plan change exists in v1 (D-13): every change takes effect at a renewal.
     *
     * @return array<string, mixed>
     */
    public function planChangePreview(BusinessSubscription $subscription, string $versionId, ?CarbonImmutable $consentNow = null, bool $consented = false, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $target = SubscriptionPlanVersion::query()->with('plan')->find($versionId);
        $current = SubscriptionPlanVersion::query()->with('plan')->find($subscription->plan_version_id);
        if ($target === null || $current === null) {
            throw new SubscriptionException('PLAN_VERSION_NOT_AVAILABLE', 'The plan version does not exist.', 422);
        }
        $notice = (int) config('commercial_billing.subscription.plan_change_notice_days', 30);
        $earliest = $consented ? $now : $now->addDays($notice);
        $suggested = $this->firstRenewalBoundaryOnOrAfter($subscription, $earliest);
        // The next renewal may already be invoiced or paid: a change never replaces that, so it starts at the first boundary AFTER everything issued.
        $issued = \App\Models\SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('status', '<>', 'void')->max('expected_period_start');
        $latestPeriod = \App\Models\SubscriptionPeriod::query()->where('subscription_id', $subscription->id)->whereNull('voided_at')->max('starts_at');
        $floor = collect([$issued, $latestPeriod])->filter()->map(fn ($v) => CarbonImmutable::parse($v, 'UTC'))->max();
        if ($suggested !== null && $floor !== null && $suggested->lessThanOrEqualTo($floor)) {
            $suggested = $this->firstRenewalBoundaryOnOrAfter($subscription, $floor->addSecond());
        }

        return [
            'from' => $this->versionFacts($current), 'to' => $this->versionFacts($target),
            'price_delta_minor' => (int) $target->price_minor - (int) $current->price_minor,
            'direction' => (int) $target->price_minor === (int) $current->price_minor ? 'same_price' : ((int) $target->price_minor > (int) $current->price_minor ? 'upgrade' : 'downgrade'),
            'notice_days' => $notice, 'earliest_effective_start' => $earliest->toIso8601String(), 'suggested_effective_start' => $suggested?->toIso8601String(),
            'consent_shortens_notice' => true,
        ];
    }

    /** @return Outcome */
    public function schedulePlanChange(string $businessId, string $versionId, CarbonImmutable $effectiveStart, int $confirmedDeltaMinor, string $reason, string $actorId, int $lockVersion, ?string $consentReference = null, ?string $key = null, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $reason = $this->reason($reason);

        return $this->onCurrent($businessId, 'schedule_plan_change', $key, ['version_id' => $versionId, 'effective_start' => $effectiveStart->toIso8601String()], $reason, $actorId,
            function (BusinessSubscription $s) use ($versionId, $effectiveStart, $confirmedDeltaMinor, $reason, $actorId, $lockVersion, $consentReference, $now): array {
                $preview = $this->planChangePreview($s, $versionId, null, $consentReference !== null && trim($consentReference) !== '', $now);
                if ($confirmedDeltaMinor !== $preview['price_delta_minor']) {
                    throw new SubscriptionException('PLAN_CHANGE_PRICE_CONFIRMATION_MISMATCH', 'The price difference you confirmed is not the current one. Review the new prices and confirm again.', 409, ['price_delta_minor' => $preview['price_delta_minor']]);
                }
                $updated = $this->subscriptions->schedulePlanChange((string) $s->id, $versionId, $effectiveStart, $reason, $actorId, $consentReference, $lockVersion, $now);

                return ['subscription_id' => (string) $updated->id, 'extra' => ['price_delta_minor' => $preview['price_delta_minor'], 'direction' => $preview['direction']]];
            });
    }

    /** @return Outcome */
    public function cancelPlanChange(string $businessId, string $reason, string $actorId, int $lockVersion, ?string $key = null, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $reason = $this->reason($reason);

        return $this->onCurrent($businessId, 'cancel_plan_change', $key, [], $reason, $actorId, function (BusinessSubscription $s) use ($reason, $actorId, $lockVersion, $now): array {
            $updated = $this->subscriptions->cancelScheduledPlanChange((string) $s->id, $reason, $actorId, $lockVersion, $now);

            return ['subscription_id' => (string) $updated->id, 'extra' => []];
        });
    }

    /** Is a billing-model transition pending for this restaurant? (read side, for the detail screen) */
    public function transitionPending(string $businessId): bool
    {
        return $this->transitions->hasPending($businessId);
    }

    // ---- plumbing -------------------------------------------------------------------------------------------------------------

    /**
     * Runs a command on the restaurant's CURRENT subscription. The subscription is resolved under the business lock, so a concurrent
     * assignment or closure cannot slip between the lookup and the command.
     *
     * @param array<string, mixed> $fingerprint
     * @param callable(BusinessSubscription): array{subscription_id: string, extra: array<string, mixed>} $command
     * @return Outcome
     */
    private function onCurrent(string $businessId, string $name, ?string $key, array $fingerprint, string $reason, string $actorId, callable $command): array
    {
        return $this->run($businessId, $name, $key, $fingerprint, $reason, $actorId, function (Business $business) use ($command): array {
            $subscription = BusinessSubscription::query()->where('business_id', $business->id)->where('current_guard', BusinessSubscription::GUARD_CURRENT)->first();
            if ($subscription === null) {
                $latest = $this->reader->subscriptionFor($business);
                throw $latest === null
                    ? new SubscriptionException('SUBSCRIPTION_NOT_FOUND', 'This restaurant has no subscription.', 404)
                    : new SubscriptionException('SUBSCRIPTION_CLOSED', 'The restaurant\'s subscription is closed. Assign a new subscription instead.', 409);
            }

            return $command($subscription);
        });
    }

    /**
     * @param array<string, mixed> $fingerprint
     * @param callable(Business): array{subscription_id: string, extra: array<string, mixed>} $command
     * @return Outcome
     */
    private function run(string $businessId, string $name, ?string $key, array $fingerprint, string $reason, string $actorId, callable $command): array
    {
        $key = $key !== null && trim($key) !== '' ? trim($key) : null;
        if ($key !== null && (mb_strlen($key) > 120 || ! preg_match('/^[A-Za-z0-9._:-]+$/', $key))) {
            throw new SubscriptionException('IDEMPOTENCY_KEY_INVALID', 'The Idempotency-Key must be 1 to 120 letters, digits or . _ : -', 422);
        }

        return DB::transaction(function () use ($businessId, $name, $key, $fingerprint, $reason, $actorId, $command): array {
            if (! Business::withoutGlobalScopes()->whereKey($businessId)->exists()) {
                throw new SubscriptionException('BUSINESS_NOT_FOUND', 'Restaurant not found.', 404);
            }
            $business = SubscriptionLocks::lockBusiness($businessId);                       // lock order: business first
            if ($key !== null) {
                $previous = CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', self::COMMAND_ACTION)->where('idempotency_key', $key)->first();
                if ($previous !== null) {
                    $recorded = (array) ($previous->new_values ?? []);
                    if (($recorded['command'] ?? null) !== $name || ($recorded['fingerprint'] ?? null) != $fingerprint) {
                        throw new SubscriptionException('IDEMPOTENCY_KEY_REUSED', 'This Idempotency-Key was already used for a different request.', 409);
                    }

                    return ['replayed' => true, 'subscription_id' => (string) ($recorded['subscription_id'] ?? ''), 'extra' => (array) ($recorded['result'] ?? [])];
                }
            }
            if ($this->transitions->hasPending($businessId)) {
                throw new SubscriptionException('COMMERCIAL_MODEL_TRANSITION_PENDING', 'A billing-model transition is pending for this restaurant. Subscription controls are unavailable until it is executed or cancelled.', 409);
            }
            $result = $command($business);
            $this->audit->record($businessId, self::COMMAND_ACTION, 'subscription_admin_command', 'user', $actorId, $reason, null, null, [
                'command' => $name, 'fingerprint' => $fingerprint, 'subscription_id' => $result['subscription_id'], 'result' => $result['extra'],
            ], $key);

            return ['replayed' => false] + $result;
        });
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new SubscriptionException('REASON_REQUIRED', 'A reason is required.', 422);
        }

        return mb_substr($reason, 0, 500);
    }

    /** The first renewal boundary (a month boundary from the covered end) that is at or after `$at`; null when none within 14 months. */
    private function firstRenewalBoundaryOnOrAfter(BusinessSubscription $subscription, CarbonImmutable $at): ?CarbonImmutable
    {
        $covered = $this->appender->coveredUntil($subscription);
        if ($covered === null) {
            return null;
        }
        $boundary = $covered;
        for ($i = 0; $i < 14; $i++) {
            if ($boundary->greaterThanOrEqualTo($at)) {
                return $boundary;
            }
            $boundary = \App\Domain\CommercialBilling\Subscriptions\CalendarBillingAnchor::boundaryAfter($boundary, (int) $subscription->anchor_day, (string) $subscription->anchor_time, (string) $subscription->timezone, 1);
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function versionFacts(SubscriptionPlanVersion $version): array
    {
        return ['id' => $version->id, 'plan_id' => $version->plan_id, 'name' => $version->name, 'version' => (int) $version->version, 'price_minor' => (int) $version->price_minor, 'currency' => $version->currency, 'status' => $version->status];
    }
}
