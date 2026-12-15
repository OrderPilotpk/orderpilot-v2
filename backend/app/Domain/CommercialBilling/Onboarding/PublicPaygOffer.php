<?php

namespace App\Domain\CommercialBilling\Onboarding;

use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;

/**
 * The public pay-as-you-go option shown next to the monthly plans. Every figure is read from the PAYG terms in force
 * (PaygPricingSettingsService: a SuperAdmin version, else the built-in defaults); nothing is hardcoded here.
 * `terms_version` is a fingerprint of those terms: an applicant who accepts PAYG at sign-up sends it back, and a mismatch
 * (the terms changed since they were shown) refuses the sign-up so no account holds a consent to terms it never saw.
 */
final class PublicPaygOffer
{
    public function __construct(private readonly PaygPricingSettingsService $settings) {}

    /** Offered to new sign-ups unless switched off (REGISTRATION_PAYG_PUBLIC_ENABLED). On by default: PAYG is what new restaurants are approved onto today. */
    public function enabled(): bool
    {
        return (bool) config('registration.payg_public_enabled', true);
    }

    /** @return array<string, mixed>|null */
    public function terms(): ?array
    {
        if (! $this->enabled()) {
            return null;
        }
        $t = $this->settings->effectiveAt();
        $core = [
            'commission_basis_points' => $t->commissionBasisPoints,
            'max_fee_minor' => $t->maxFeeMinor,
            'minimum_topup_minor' => $t->minimumTopupMinor,
            'eligible_value_components' => $t->eligibleComponents,
            'billable_channels' => $t->billableChannels,
            'discount_basis' => $t->discountBasis,
        ];

        return [
            'model' => 'payg',
            'currency' => 'PKR',
            'trial_days' => MonthlyBusinessApprovalService::TRIAL_DAYS,
            'commission_percent' => $t->toArray()['commission_percent'],
        ] + $core + ['terms_version' => $this->fingerprintOf($core)];
    }

    public function fingerprint(): string
    {
        $terms = $this->terms();

        return $terms === null ? 'off' : (string) $terms['terms_version'];
    }

    private function fingerprintOf(array $core): string
    {
        return substr(hash('sha256', json_encode($core)), 0, 16);
    }
}
