<?php

namespace App\Domain\CommercialBilling\Wallet;

use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use Carbon\CarbonInterface;

/**
 * The rules a top-up must satisfy. The minimum is the SuperAdmin's versioned PAYG setting in force when the claim is
 * submitted. Each claim stores the minimum that applied to it, and a later change never touches a claim already submitted
 * (a pending claim keeps its amount and is verified for exactly that amount).
 */
final class WalletTopUpPolicy
{
    public function __construct(private readonly PaygPricingSettingsService $settings) {}

    /** The smallest top-up (minor units) for this restaurant at the given moment (default: now). */
    public function minimumMinor(string $businessId, ?CarbonInterface $at = null): int
    {
        return max(1, $this->settings->effectiveAt($at)->minimumTopupMinor);
    }

    /** @return array<int, string> */
    public function allowedMethods(): array
    {
        return array_values((array) config('wallet.topup_methods', ['bank_transfer', 'jazzcash', 'easypaisa']));
    }
}
