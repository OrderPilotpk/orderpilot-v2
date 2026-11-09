<?php

namespace App\Domain\CommercialBilling;

use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gives a newly approved restaurant its commercial pricing from the platform pricing template, so no restaurant is
 * left without a price (its orders would stay "pricing not configured" and no fee would be charged).
 *
 * - During the free trial the rate is 0, so orders are recorded but cost nothing.
 * - From the end of the trial the template rate applies.
 * - A restaurant that already has any pricing version is never touched: a price set by hand always wins.
 * - If the template is not configured nothing is created and the caller is told, so the SuperAdmin can set it.
 * - A new restaurant (no billing history) is also put on prepaid billing here; see BillingModeService.
 */
final class CommercialPricingProvisioner
{
    public const APPLIED = 'applied';

    public const ALREADY_PRICED = 'already_priced';

    public const TEMPLATE_NOT_CONFIGURED = 'template_not_configured';

    public const FAILED = 'failed';

    public function __construct(
        private readonly CommercialPlatformPolicyService $policy,
        private readonly CommercialPricingVersionService $pricing,
        private readonly BillingModeService $modes,
    ) {}

    /** @return self::APPLIED|self::ALREADY_PRICED|self::TEMPLATE_NOT_CONFIGURED|self::FAILED */
    public function applyPlatformTemplate(Business $business, CarbonInterface $approvedAt, CarbonInterface $trialEndsAt, ?string $actorId = null): string
    {
        // Every newly approved restaurant pays from the prepaid wallet; an existing account (any billing history) is left alone.
        try {
            $this->modes->assignToNewBusiness($business, $actorId);
        } catch (Throwable $exception) {
            Log::error('Prepaid billing mode could not be assigned after approval.', ['business_id' => $business->id, 'error' => class_basename($exception).': '.$exception->getMessage()]);
        }

        $template = $this->policy->getPolicyView()['pricing_template'];
        if (! $template['configured']) {
            return self::TEMPLATE_NOT_CONFIGURED;
        }

        if (BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->exists()) {
            return self::ALREADY_PRICED;
        }

        $shared = [
            'billable_sources' => $template['billable_sources'],
            'eligible_value_components' => $template['eligible_components'],
            'discount_treatment' => $template['discount_treatment'],
            'currency' => strtoupper((string) ($business->currency ?: 'PKR')),
        ];

        try {
            // Both versions or none: a restaurant must never end up with only the free period.
            DB::transaction(function () use ($business, $shared, $template, $approvedAt, $trialEndsAt, $actorId): void {
                $hasTrial = $trialEndsAt->greaterThan($approvedAt);
                if ($hasTrial) {
                    $this->pricing->create($business->id, $shared + [
                        'rate_basis_points' => 0,
                        'effective_from' => $approvedAt,
                        'effective_until' => $trialEndsAt,
                    ], $actorId);
                }

                $this->pricing->create($business->id, $shared + [
                    'rate_basis_points' => (int) $template['rate_basis_points'],
                    'effective_from' => $hasTrial ? $trialEndsAt : $approvedAt,
                    'effective_until' => null,
                ], $actorId);
            });
        } catch (Throwable $exception) {
            // Approval must still succeed; the SuperAdmin can set the pricing by hand.
            Log::error('Commercial pricing could not be applied after approval.', [
                'business_id' => $business->id,
                'error' => class_basename($exception).': '.$exception->getMessage(),
            ]);

            return self::FAILED;
        }

        return self::APPLIED;
    }
}
