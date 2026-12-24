<?php

namespace App\Domain\CommercialBilling\Onboarding;

use App\Domain\Business\Services\BusinessApprovalException;
use App\Domain\Business\Services\BusinessApprovalService;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAuditService;
use App\Models\Business;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessSignupPricingConsent;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Approval of a pending restaurant onto the MONTHLY model (spec 11, Phase 4 onboarding). It is separate from BusinessApprovalService so the
 * PAYG / legacy approval keeps its exact behaviour.
 *
 * One transaction, business row first (lock order business -> plan -> subscription): the pending check, the approval and the 14-day
 * trial, the append-only model history row, the subscription (through MonthlyEnrollment), the consent confirmation and the audit record.
 * Any failure rolls back all of it: there is never a half-approved restaurant.
 *
 * Deliberately NOT written for a monthly restaurant: the legacy zero-amount compatibility `subscriptions` row, commission pricing
 * versions, a billing agreement, a prepaid billing-mode row or a wallet. Only a genuinely new restaurant qualifies; an existing
 * PAYG / weekly restaurant is never migrated by approval.
 */
final class MonthlyBusinessApprovalService
{
    public const TRIAL_DAYS = 14;

    public function __construct(
        private readonly BillingModeService $modes,
        private readonly MonthlyEnrollment $enrollment,
        private readonly CommercialAuditService $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $input  plan_version_id (optional when the applicant consented), reason, reconsent_required, trial_days
     * @return array{business: Business, subscription: BusinessSubscription, version: SubscriptionPlanVersion, plan_changed: bool, trial_kept: bool}
     *
     * @throws BusinessApprovalException 409 state conflicts
     * @throws OnboardingException plan or confirmation rules
     * @throws ValidationException 422 input
     */
    public function approve(string $businessId, array $input, string $actorId): array
    {
        return DB::transaction(function () use ($businessId, $input, $actorId): array {
            $business = Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();

            if ($business->approval_status !== 'pending') {
                throw $business->approval_status === 'approved'
                    ? new BusinessApprovalException('BUSINESS_ALREADY_APPROVED', 'This business is already approved. Its free trial and subscription were not changed.')
                    : new BusinessApprovalException('BUSINESS_NOT_PENDING', 'Only a business waiting for approval can be approved.');
            }
            if ($this->modes->modelOrNull((string) $business->id) !== BusinessCommercialModel::MODEL_LEGACY_WEEKLY
                || $this->modes->hasBillingHistory((string) $business->id)
                || $this->modes->hasModeRow((string) $business->id)
                || BusinessSubscription::query()->where('business_id', $business->id)->exists()) {
                throw new BusinessApprovalException('MONTHLY_ONBOARDING_NOT_NEW', 'The business was not approved onto monthly billing: it already has a commercial model or billing history. Only a new restaurant is onboarded this way; nothing was changed.');
            }

            $given = $input['trial_days'] ?? null;
            if ($given !== null && filter_var($given, FILTER_VALIDATE_INT) !== self::TRIAL_DAYS) {
                throw ValidationException::withMessages(['trial_days' => ['The free trial is always '.self::TRIAL_DAYS.' days and cannot be changed.']]);
            }

            $consent = BusinessSignupPricingConsent::query()->where('business_id', $business->id)->lockForUpdate()->first();
            $versionId = $input['plan_version_id'] ?? $consent?->plan_version_id;
            if (! is_string($versionId) || $versionId === '') {
                throw ValidationException::withMessages(['plan_version_id' => ['Choose the plan version for this restaurant.']]);
            }

            // Authoritative fresh-consent check, on the row just locked (propose and accept take the same lock): what this approval applies
            // must be exactly what the customer accepted. The controller gate normally answers first; this makes the rule hold for any caller.
            $reconsent = app(SignupTermsReconsentService::class);
            $accepted = $reconsent->selection($business);
            if ($accepted !== null && app(SignupPlanConsentService::class)->enabled()
                && ($reconsent->pending($business) !== null || ($accepted['model'] ?? null) !== BusinessCommercialModel::MODEL_MONTHLY || (string) ($accepted['plan_version_id'] ?? '') !== $versionId)) {
                throw new OnboardingException(SignupTermsReconsentService::REQUIRED, 'The customer has not accepted these terms yet. This restaurant cannot be approved until they do.', 409);
            }
            $planChanged = $consent === null || (string) $consent->plan_version_id !== $versionId;
            $reason = trim((string) ($input['reason'] ?? ''));
            if ($planChanged) {
                $errors = [];
                if (mb_strlen($reason) < 3) {
                    $errors['reason'] = ['Give a reason for choosing a plan the applicant did not accept.'];
                }
                if (! array_key_exists('reconsent_required', $input) || ! is_bool(filter_var($input['reconsent_required'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE))) {
                    $errors['reconsent_required'] = ['Say whether the owner must accept the new plan and price again.'];
                }
                if ($errors !== []) {
                    throw ValidationException::withMessages($errors);
                }
            }
            $reconsentRequired = $planChanged && filter_var($input['reconsent_required'] ?? false, FILTER_VALIDATE_BOOLEAN);

            // The plan row is locked after the business (archive takes the catalogue and plan locks, never a business), so a plan archived
            // before this point is seen as archived and one archived after waits for this transaction.
            $requested = SubscriptionPlanVersion::query()->find($versionId);
            $plan = $requested ? SubscriptionPlan::query()->whereKey($requested->plan_id)->lockForUpdate()->first() : null;
            $version = $requested ? SubscriptionPlanVersion::query()->whereKey($requested->id)->lockForUpdate()->first() : null;
            if (! $plan || ! $version || $plan->status !== SubscriptionPlan::STATUS_PUBLISHED || $version->status !== SubscriptionPlanVersion::STATUS_PUBLISHED) {
                throw new OnboardingException('PLAN_NOT_AVAILABLE', 'That plan version is not available. Choose a published plan; nothing was changed.', 409);
            }

            $approvedAt = now()->startOfSecond();
            $trialKept = $business->trial_started_at !== null || $business->trial_ends_at !== null;
            $business->approval_status = 'approved';
            $business->is_active = true;
            if (! $trialKept) {
                $business->forceFill(['trial_started_at' => $approvedAt, 'trial_ends_at' => $approvedAt->copy()->addDays(self::TRIAL_DAYS)]);
            }
            $business->save();

            // The model history row is appended by the enrollment service itself (one place writes it: MonthlyEnrollmentService).
            $subscription = $this->enrollment->enroll($business->fresh(), $version, $actorId, $reason !== '' ? $reason : 'Monthly onboarding approval', 'onboarding', CarbonImmutable::instance($approvedAt));

            if ($consent !== null) {
                $consent->forceFill(['confirmed_plan_version_id' => $version->id, 'reconsent_required' => $reconsentRequired, 'confirmed_at' => $approvedAt])->save();
            }

            $this->audit->record((string) $business->id, 'business.approved_monthly', $business, 'user', $actorId, $reason !== '' ? $reason : null, null, ['approval_status' => 'pending'], [
                'approval_status' => 'approved', 'commercial_model' => BusinessCommercialModel::MODEL_MONTHLY, 'plan_version_id' => $version->id, 'subscription_id' => $subscription->id,
                'requested_plan_version_id' => $consent?->plan_version_id, 'plan_changed' => $planChanged, 'reconsent_required' => $reconsentRequired,
                'trial_started_at' => $business->trial_started_at?->toIso8601String(), 'trial_ends_at' => $business->trial_ends_at?->toIso8601String(), 'trial_kept' => $trialKept,
            ]);

            return ['business' => $business->fresh(), 'subscription' => $subscription, 'version' => $version, 'plan_changed' => $planChanged, 'trial_kept' => $trialKept];
        });
    }
}
