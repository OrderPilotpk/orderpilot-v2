<?php

namespace App\Domain\Business\Services;

use App\Domain\CommercialBilling\BillingModeService;
use App\Models\BusinessCommercialModel;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\Onboarding\SignupPlanConsentService;
use App\Domain\CommercialBilling\Onboarding\SignupTermsReconsentService;
use App\Models\Business;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\PlatformSettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The one way a pending business becomes approved (billing contract §4, decisions D3/D4, plan V1.1 §21.2).
 *
 * - Only a `pending` business can be approved. Any other state is a conflict and nothing changes (no trial reset, no new
 *   pricing, no subscription change). Concurrent approvals are serialized on the business row: exactly one wins.
 * - Approval, trial dates, billing mode, pricing and the compatibility subscription commit together or not at all. If the
 *   restaurant cannot be priced, the approval is refused and the business stays pending.
 * - A genuinely new restaurant is approved onto wallet-funded PAYG only; if PAYG onboarding is unavailable the approval is refused
 *   (PAYG_ONBOARDING_UNAVAILABLE) and nothing is written. Never a silent weekly-billed restaurant.
 * - A new PAYG business gets exactly 14 days from the approval instant. Any other `trial_days` is refused. A legacy weekly
 *   approval keeps the historical, configurable trial (0..365 days) and its subscription semantics.
 * - A business whose trial was already started (an archived business that was restored) keeps its original dates.
 */
final class BusinessApprovalService
{
    public const PAYG_TRIAL_DAYS = 14;

    public const LEGACY_MAX_TRIAL_DAYS = 365;

    public function __construct(
        private readonly BillingModeService $modes,
        private readonly CommercialPricingProvisioner $provisioner,
        private readonly PlatformSettingsService $platform,
    ) {}

    /**
     * @param  array<string, mixed>  $input  request input: optional plan_id, optional trial_days
     *
     * @throws BusinessApprovalException 409: not pending, or pricing could not be provisioned
     * @throws ValidationException 422: trial_days not allowed
     */
    public function approve(string $businessId, array $input, ?string $actorId): BusinessApprovalResult
    {
        return DB::transaction(function () use ($businessId, $input, $actorId): BusinessApprovalResult {
            $business = Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();

            if ($business->approval_status !== 'pending') {
                throw $business->approval_status === 'approved'
                    ? new BusinessApprovalException('BUSINESS_ALREADY_APPROVED', 'This business is already approved. Its free trial and pricing were not changed.')
                    : new BusinessApprovalException('BUSINESS_NOT_PENDING', 'Only a business waiting for approval can be approved.');
            }

            // Authoritative fresh-consent check on the row just locked (propose and accept take the same lock): this approval applies PAYG, so the
            // customer must have accepted PAYG, with no proposal or moved terms waiting. Holds for every caller (SuperAdmin, auto-approve, jobs),
            // not only the controller gate. A business with no recorded selection (legacy / SuperAdmin-created) is unaffected.
            $reconsent = app(SignupTermsReconsentService::class);
            $accepted = $reconsent->selection($business);
            if ($accepted !== null && app(SignupPlanConsentService::class)->enabled()
                && (($accepted['model'] ?? null) !== BusinessCommercialModel::MODEL_PAYG || $reconsent->pending($business) !== null)) {
                throw new BusinessApprovalException(SignupTermsReconsentService::REQUIRED, 'The customer has not accepted these terms yet. This restaurant cannot be approved until they do.');
            }

            $payg = $this->modes->isEligibleAsNewBusiness($business);
            // A restored (archived, then pending again) business already had its trial: its dates are never restarted.
            $trialAlreadyStarted = $business->trial_started_at !== null || $business->trial_ends_at !== null;
            // PAYG-only onboarding: a genuinely NEW restaurant (never approved, not prepaid) can only be approved onto wallet-funded PAYG.
            // When PAYG onboarding is not available it is refused here, before anything is written, instead of silently becoming a
            // weekly-billed restaurant. Restored and already-prepaid restaurants keep their existing behaviour.
            if (! $payg && ! $trialAlreadyStarted && ! in_array($this->modes->modelOrNull((string) $business->id), [BusinessCommercialModel::MODEL_PAYG, BusinessCommercialModel::MODEL_MONTHLY], true)) {
                throw new BusinessApprovalException('PAYG_ONBOARDING_UNAVAILABLE', $this->modes->prepaidEnabled()
                    ? 'The business was not approved: it already has billing history, so it cannot be onboarded as a new pay-as-you-go restaurant. Nothing was changed.'
                    : 'The business was not approved: new restaurants are onboarded on wallet-funded pay-as-you-go only, and PAYG onboarding is not enabled in this environment (COMMERCIAL_PREPAID_BILLING_ENABLED). Nothing was changed; enable it and approve again.');
            }
            $trialDays = $this->trialDays($input, $payg);
            // One approval instant, passed to everything this approval writes: trial dates, pricing boundaries, billing mode and
            // compatibility subscription (nothing below calls now() for those). Whole seconds, because the columns hold whole
            // seconds: the in-memory value (used in the response and for comparisons) then equals what is stored.
            $approvedAt = now()->startOfSecond();

            $business->approval_status = 'approved';
            $business->is_active = true;
            if (! $trialAlreadyStarted) {
                $business->forceFill(['trial_started_at' => $approvedAt, 'trial_ends_at' => $approvedAt->copy()->addDays($trialDays)]);
            }
            $business->save();

            $pricing = $this->provisioner->applyPlatformTemplate($business, $business->trial_started_at ?? $approvedAt, $business->trial_ends_at ?? $approvedAt, $actorId);
            $priced = $payg
                ? $pricing === CommercialPricingProvisioner::APPLIED && $this->modes->isPrepaid((string) $business->id)
                : in_array($pricing, [CommercialPricingProvisioner::APPLIED, CommercialPricingProvisioner::ALREADY_PRICED], true);
            if (! $priced) {
                throw new BusinessApprovalException('COMMERCIAL_PRICING_NOT_PROVISIONED', $pricing === CommercialPricingProvisioner::TEMPLATE_NOT_CONFIGURED
                    ? 'The business was not approved: the platform pricing template is not configured. Set it in Finance > Setup and approve again.'
                    : 'The business was not approved: its pricing could not be set up. Nothing was changed; try again or set the pricing in Finance > Setup.');
            }

            if (! $trialAlreadyStarted) {
                $this->writeCompatibilitySubscription($business, $input, $trialDays, $payg);
            }

            return new BusinessApprovalResult($business->fresh(), $pricing, $trialDays, $payg, $trialAlreadyStarted);
        });
    }

    /**
     * Rejects a pending registration (contract §4: only pending → rejected). An approved business is never rejected through
     * this path — suspension is a separate action — so a reject racing an approve ends in exactly one of the two states.
     *
     * @throws BusinessApprovalException 409 when the business is not pending
     */
    public function reject(string $businessId): Business
    {
        return DB::transaction(function () use ($businessId): Business {
            $business = Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
            if ($business->approval_status !== 'pending') {
                throw new BusinessApprovalException('BUSINESS_NOT_PENDING', 'Only a business waiting for approval can be rejected. To stop an approved business, suspend it.');
            }
            $business->approval_status = 'rejected';
            $business->is_active = false;
            $business->save();

            return $business;
        });
    }

    /** The trial length for this approval. PAYG: only 14 (or nothing). Legacy weekly: an integer 0..365, default the platform setting. */
    private function trialDays(array $input, bool $payg): int
    {
        $given = $input['trial_days'] ?? null;
        if ($payg) {
            if ($given !== null && filter_var($given, FILTER_VALIDATE_INT) !== self::PAYG_TRIAL_DAYS) {
                throw ValidationException::withMessages(['trial_days' => ['The free trial is always '.self::PAYG_TRIAL_DAYS.' days and cannot be changed.']]);
            }

            return self::PAYG_TRIAL_DAYS;
        }
        if ($given === null) {
            return $this->platform->getTrialDays();
        }
        if (filter_var($given, FILTER_VALIDATE_INT) === false || (int) $given < 0 || (int) $given > self::LEGACY_MAX_TRIAL_DAYS) {
            throw ValidationException::withMessages(['trial_days' => ['The trial length must be a whole number of days between 0 and '.self::LEGACY_MAX_TRIAL_DAYS.'.']]);
        }

        return (int) $given;
    }

    /**
     * The legacy subscription record some screens and plan features still read (D4). For PAYG it is a zero-amount trial
     * record — never a price, never a charge, and Business::isTrialExpired ignores it. Legacy weekly approvals keep the
     * historical record (a 0-day trial makes it an active plan subscription, as before).
     */
    private function writeCompatibilitySubscription(Business $business, array $input, int $trialDays, bool $payg): void
    {
        $planSlug = strtolower((string) ($input['plan_id'] ?? ($business->requested_plan ?: 'business')));
        $planSlug = $planSlug === 'trial' ? 'business' : $planSlug;
        $plan = Plan::where('id', $planSlug)->orWhere('slug', $planSlug)->orWhere('id', 'plan-'.$planSlug)->first()
            ?: Plan::where('slug', 'business')->first();
        $legacyPaid = ! $payg && $trialDays === 0;

        Subscription::updateOrCreate(['business_id' => $business->id], [
            'plan_id' => $plan ? $plan->id : 'plan-business',
            'status' => $legacyPaid ? 'active' : 'trialing',
            'billing_cycle' => 'monthly',
            'amount' => $legacyPaid && $plan ? $plan->price_monthly : 0.00,
            'currency' => $business->currency ?? 'PKR',
            'starts_at' => $business->trial_started_at,
            'trial_ends_at' => $business->trial_ends_at,
            'current_period_ends_at' => $business->trial_ends_at,
        ]);
    }
}
