<?php

namespace App\Domain\Business\Services;

use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Models\Business;
use App\Models\Plan;
use App\Models\Subscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The one way a pending business becomes approved (billing contract §4, decisions D3/D4, plan V1.1 §21.2).
 *
 * - Only a `pending` business can be approved. Any other state is a conflict and nothing changes (no trial reset, no new
 *   pricing, no subscription change). Concurrent approvals are serialized on the business row: exactly one wins.
 * - Approval, trial dates, billing mode, pricing and the compatibility subscription commit together or not at all. If the
 *   restaurant cannot be priced, the approval is refused and the business stays pending.
 * - Every restaurant is approved onto wallet-funded PAYG (weekly billing has been retired).
 * - A new business gets exactly 14 days from the approval instant. Any other `trial_days` is refused.
 * - A business whose trial was already started (an archived business that was restored) keeps its original dates.
 */
final class BusinessApprovalService
{
    public const PAYG_TRIAL_DAYS = 14;

    public function __construct(
        private readonly CommercialPricingProvisioner $provisioner,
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

            // Every restaurant is onboarded onto wallet-funded PAYG (weekly billing has been retired), so the trial is always the
            // fixed 14 days. A restored (archived, then pending again) business already had its trial: its dates are never restarted.
            $payg = true;
            $trialAlreadyStarted = $business->trial_started_at !== null || $business->trial_ends_at !== null;
            $trialDays = $this->trialDays($input);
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
            $priced = in_array($pricing, [CommercialPricingProvisioner::APPLIED, CommercialPricingProvisioner::ALREADY_PRICED], true);
            if (! $priced) {
                throw new BusinessApprovalException('COMMERCIAL_PRICING_NOT_PROVISIONED', 'The business was not approved: its pricing could not be set up. Nothing was changed; try again or review the pay-as-you-go terms in Finance > Finance Settings.');
            }

            if (! $trialAlreadyStarted) {
                $this->writeCompatibilitySubscription($business, $input);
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

    /** The trial length for this approval: only 14 (or nothing given). */
    private function trialDays(array $input): int
    {
        $given = $input['trial_days'] ?? null;
        if ($given !== null && filter_var($given, FILTER_VALIDATE_INT) !== self::PAYG_TRIAL_DAYS) {
            throw ValidationException::withMessages(['trial_days' => ['The free trial is always '.self::PAYG_TRIAL_DAYS.' days and cannot be changed.']]);
        }

        return self::PAYG_TRIAL_DAYS;
    }

    /**
     * The legacy subscription record some screens and plan features still read (D4): a zero-amount trial record — never a
     * price, never a charge, and Business::isTrialExpired ignores it.
     */
    private function writeCompatibilitySubscription(Business $business, array $input): void
    {
        $planSlug = strtolower((string) ($input['plan_id'] ?? ($business->requested_plan ?: 'business')));
        $planSlug = $planSlug === 'trial' ? 'business' : $planSlug;
        $plan = Plan::where('id', $planSlug)->orWhere('slug', $planSlug)->orWhere('id', 'plan-'.$planSlug)->first()
            ?: Plan::where('slug', 'business')->first();
        Subscription::updateOrCreate(['business_id' => $business->id], [
            'plan_id' => $plan ? $plan->id : 'plan-business',
            'status' => 'trialing',
            'billing_cycle' => 'monthly',
            'amount' => 0.00,
            'currency' => $business->currency ?? 'PKR',
            'starts_at' => $business->trial_started_at,
            'trial_ends_at' => $business->trial_ends_at,
            'current_period_ends_at' => $business->trial_ends_at,
        ]);
    }
}
