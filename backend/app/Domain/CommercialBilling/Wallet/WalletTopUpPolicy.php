<?php

namespace App\Domain\CommercialBilling\Wallet;

use App\Domain\CommercialBilling\CommercialReceivingAccountService;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use Carbon\CarbonInterface;

/**
 * The rules a top-up must satisfy. The minimum is the SuperAdmin's versioned PAYG setting in force when the claim is
 * submitted. Each claim stores the minimum that applied to it, and a later change never touches a claim already submitted
 * (a pending claim keeps its amount and is verified for exactly that amount).
 */
final class WalletTopUpPolicy
{
    public function __construct(
        private readonly PaygPricingSettingsService $settings,
        private readonly CommercialReceivingAccountService $receivingAccounts,
    ) {}

    /** The smallest top-up (minor units) for this restaurant at the given moment (default: now). */
    public function minimumMinor(string $businessId, ?CarbonInterface $at = null): int
    {
        return max(1, $this->settings->effectiveAt($at)->minimumTopupMinor);
    }

    /** The largest single top-up (minor units). */
    public function maximumMinor(): int
    {
        return max(1, (int) config('wallet.max_topup_minor', 100_000_000));
    }

    /**
     * Every method the wallet supports in principle (configuration). Says nothing about whether SuperAdmin has set up a place to
     * receive that kind of payment: use availableMethods() for what a restaurant may actually be offered.
     *
     * @return array<int, string>
     */
    public function allowedMethods(): array
    {
        return array_values((array) config('wallet.topup_methods', ['bank_transfer', 'jazzcash', 'easypaisa']));
    }

    /**
     * The methods a restaurant may use for a NEW top-up right now: supported by the wallet AND backed by at least one active,
     * complete SuperAdmin receiving account. Empty when nothing is configured.
     *
     * @return array<int, string>
     */
    public function availableMethods(): array
    {
        return array_values(array_intersect($this->allowedMethods(), $this->receivingAccounts->activeMethods()));
    }
}
