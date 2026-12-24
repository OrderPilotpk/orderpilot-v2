<?php

namespace App\Domain\CommercialBilling\Subscriptions;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAuditService;
use App\Domain\CommercialBilling\Transitions\CommercialModelHistoryWriter;
use App\Domain\CommercialBilling\Transitions\TransitionException;
use App\Models\Business;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * THE one way a restaurant becomes a monthly-subscription restaurant. Used by the PAYG -> monthly switch (ModelTransitionService) and by
 * monthly-first onboarding approval (Phase 4, onboarding workstream).
 *
 *     enroll(Business $business, SubscriptionPlanVersion $version, string $actorId, string $reason, string $source, ?CarbonImmutable $now = null): BusinessSubscription
 *
 * In ONE transaction (it joins the caller's, as a savepoint) and under the business row lock it
 *   1. appends the `monthly_subscription` row to the append-only model history, stamped with the real time (MT-3), recording the
 *      previous model and whether grace may ever be used (`grace_granted`, A-2);
 *   2. starts the subscription on the published plan version (SubscriptionService::start): the subscription mirrors the business's
 *      EXISTING trial (`businesses.trial_ends_at`), so the first invoice is due at trial end, or immediately when the trial is over (MT-7);
 *   3. audits it.
 * It never starts, restarts or extends a trial (the trial dates belong to the approval path that created them), never writes the
 * legacy zero-amount `subscriptions` compatibility row, never creates or changes commission pricing, never touches the wallet.
 * Grace is allowed only for a restaurant's FIRST subscription ever (`SubscriptionService::start`): switching back and forth cannot
 * grant free time again.
 *
 * Sources: `onboarding` (a new restaurant approved onto monthly: may start from a restaurant that resolves as legacy_weekly only
 * because it has no billing history at all), `transition` (a SuperAdmin PAYG -> monthly switch: the restaurant must be on PAYG).
 * Any other source is accepted as a label only and is treated like `transition`.
 *
 * @throws TransitionException COMMERCIAL_MODEL_UNSUPPORTED_SOURCE | COMMERCIAL_MODEL_ALREADY_MONTHLY | COMMERCIAL_MODEL_CHANGED_THIS_SECOND | REASON_REQUIRED
 * @throws SubscriptionException PLAN_VERSION_NOT_PUBLISHED | SUBSCRIPTION_ALREADY_CURRENT
 */
class MonthlyEnrollmentService
{
    public const SOURCE_ONBOARDING = 'onboarding';

    public const SOURCE_TRANSITION = 'transition';

    public function __construct(
        private readonly BillingModeService $modes,
        private readonly CommercialModelHistoryWriter $history,
        private readonly SubscriptionService $subscriptions,
        private readonly CommercialAuditService $audit,
    ) {}

    public function enroll(Business $business, SubscriptionPlanVersion $version, string $actorId, string $reason, string $source, ?CarbonImmutable $now = null): BusinessSubscription
    {
        return $this->enrollWithContext($business, $version, $actorId, $reason, $source, $now, []);
    }

    /**
     * Same as enroll() plus details written onto the history row (a transition passes its id and readiness snapshot, because the history
     * row is immutable and cannot be completed afterwards).
     *
     * @param  array{id?: string, readiness_snapshot?: ?array<string, mixed>, source_transition_id?: ?string}  $historyContext
     */
    public function enrollWithContext(Business $business, SubscriptionPlanVersion $version, string $actorId, string $reason, string $source, ?CarbonImmutable $now, array $historyContext): BusinessSubscription
    {
        $now ??= CarbonImmutable::now();
        if (trim($reason) === '') {
            throw new TransitionException('REASON_REQUIRED', 'A reason is required.', 422);
        }

        return DB::transaction(function () use ($business, $version, $actorId, $reason, $source, $now, $historyContext): BusinessSubscription {
            $business = SubscriptionLocks::lockBusiness((string) $business->id);
            $businessId = (string) $business->id;
            $from = $this->modes->modelOrNull($businessId);
            if ($from === BusinessCommercialModel::MODEL_MONTHLY) {
                throw new TransitionException('COMMERCIAL_MODEL_ALREADY_MONTHLY', 'The restaurant is already on the monthly model.', 409);
            }
            $newRestaurant = $source === self::SOURCE_ONBOARDING && $from === BusinessCommercialModel::MODEL_LEGACY_WEEKLY && ! $this->modes->hasBillingHistory($businessId);
            if ($from !== BusinessCommercialModel::MODEL_PAYG && ! $newRestaurant) {
                throw new TransitionException('COMMERCIAL_MODEL_UNSUPPORTED_SOURCE', 'Only a PAYG restaurant (or a brand-new one at onboarding) can become monthly; legacy weekly is not supported in v1.', 409);
            }
            $published = SubscriptionPlanVersion::query()->find($version->id);
            if ($published === null || $published->status !== SubscriptionPlanVersion::STATUS_PUBLISHED) {
                throw new SubscriptionException('PLAN_VERSION_NOT_PUBLISHED', 'A subscription can only start on a published plan version.', 422);
            }
            $graceGranted = ! BusinessSubscription::query()->where('business_id', $businessId)->exists();     // A-2: first subscription ever only

            $row = $this->history->append($businessId, BusinessCommercialModel::MODEL_MONTHLY, $source, $actorId, $reason, $now, $historyContext + [
                'previous_model' => $from, 'grace_granted' => $graceGranted,
            ]);
            $subscription = $this->subscriptions->start($business, $published, $now, $actorId);
            $this->audit->record($businessId, 'billing_model.monthly_enrolled', $row, 'user', $actorId, $reason, null, ['model' => $from], [
                'model' => BusinessCommercialModel::MODEL_MONTHLY, 'source' => $source, 'subscription_id' => $subscription->id, 'plan_version_id' => $published->id,
                'grace_allowed' => (bool) $subscription->grace_allowed, 'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
            ]);

            return $subscription;
        });
    }
}
