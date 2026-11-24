<?php

namespace App\Domain\CommercialBilling;

use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gives a newly approved restaurant its pay-as-you-go pricing, so no restaurant is left without a price.
 *
 * - During the free trial the rate is 0, so orders are recorded but cost nothing.
 * - From the end of the trial the SuperAdmin's PAYG terms in force at that moment apply (they always exist, at least as the
 *   launch defaults).
 * - A restaurant that already has any pricing version is never touched: a price set by hand always wins.
 */
final class CommercialPricingProvisioner
{
    public const APPLIED = 'applied';

    public const ALREADY_PRICED = 'already_priced';

    public const FAILED = 'failed';

    public function __construct(
        private readonly CommercialPricingVersionService $pricing,
        private readonly PaygPricingSettingsService $payg,
        private readonly PaygPricingResolver $paygPricing,
    ) {}

    /** @return self::APPLIED|self::ALREADY_PRICED|self::FAILED */
    public function applyPlatformTemplate(Business $business, CarbonInterface $approvedAt, CarbonInterface $trialEndsAt, ?string $actorId = null): string
    {
        // Existing pricing is checked first: a restored restaurant keeps the price it already has.
        if (BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->exists()) {
            return self::ALREADY_PRICED;
        }

        return $this->applyPaygPricing($business, $approvedAt, $trialEndsAt, $actorId);
    }

    /**
     * A new restaurant: 0% for the free trial, then the PAYG terms in force when the trial ends (completed WhatsApp AI orders
     * only; QR and web are free). If the terms change before the trial ends, the restaurant moves to the new terms at its first
     * order after the trial.
     */
    private function applyPaygPricing(Business $business, CarbonInterface $approvedAt, CarbonInterface $trialEndsAt, ?string $actorId): string
    {
        try {
            DB::transaction(function () use ($business, $approvedAt, $trialEndsAt, $actorId): void {
                $hasTrial = $trialEndsAt->greaterThan($approvedAt);
                if ($hasTrial) {
                    $this->pricing->create($business->id, $this->paygPricing->trialAttributes($business, $approvedAt, $trialEndsAt), $actorId);
                }

                $paidFrom = $hasTrial ? $trialEndsAt : $approvedAt;
                $this->pricing->create($business->id, $this->paygPricing->attributes($business, $this->payg->effectiveAt($paidFrom), $paidFrom), $actorId);
            });
        } catch (Throwable $exception) {
            Log::error('PAYG pricing could not be applied after approval.', [
                'business_id' => $business->id,
                'error' => class_basename($exception).': '.$exception->getMessage(),
            ]);

            return self::FAILED;
        }

        return self::APPLIED;
    }
}
