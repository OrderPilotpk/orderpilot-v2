<?php

namespace App\Domain\CommercialBilling\Wallet;

use Carbon\CarbonInterface;

/**
 * The rules a top-up must satisfy. Today they come from config/wallet.php. Everything that validates a top-up asks this
 * class, so moving the minimum to a versioned, effective-dated SuperAdmin setting later changes this one class and
 * nothing else. Each top-up stores the minimum that applied to it, so old top-ups stay explainable after a change.
 */
final class WalletTopUpPolicy
{
    /** The smallest top-up (minor units) for this restaurant at the given moment (default: now). */
    public function minimumMinor(string $businessId, ?CarbonInterface $at = null): int
    {
        return max(1, (int) config('wallet.minimum_topup_minor', 50000));
    }

    /** @return array<int, string> */
    public function allowedMethods(): array
    {
        return array_values((array) config('wallet.topup_methods', ['bank_transfer', 'jazzcash', 'easypaisa']));
    }
}
