<?php

namespace App\Domain\CommercialBilling;

use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\OrderBillingEntry;

/**
 * The one answer to "how does this restaurant pay OrderPilot?": every restaurant pays from its prepaid pay-as-you-go wallet.
 *
 * Weekly billing has been retired (nothing was launched on it), so there is no per-restaurant mode to look up any more: the
 * answer is the same for every business and no `business_billing_modes` row is read or written. The service stays because
 * dozens of wallet, notification and read paths ask it, and so that a second model could be introduced later in one place.
 */
final class BillingModeService
{
    /** The billing mode every restaurant is on (kept as a value because the SuperAdmin wallet read reports it). */
    public const MODE_PREPAID = 'prepaid_payg';

    public function isPrepaid(string $businessId): bool
    {
        return true;
    }

    public function modeFor(string $businessId): string
    {
        return self::MODE_PREPAID;
    }

    /** Throws unless the restaurant is prepaid: used by every wallet path. Always satisfied now; kept as the single guard point. */
    public function assertPrepaid(string $businessId, string $code, string $message): void
    {
        if (! $this->isPrepaid($businessId)) {
            throw new CommercialAccountingException($code.': '.$message);
        }
    }

    /**
     * Whether a restaurant being approved is a genuinely new account: it has no billing history yet (a price or a fee
     * record). A restored restaurant that already had pricing is not new and keeps what it had. Ask this BEFORE its
     * pricing is created, because the new pricing itself counts as history.
     */
    public function isEligibleAsNewBusiness(Business $business): bool
    {
        return ! $this->hasBillingHistory((string) $business->id);
    }

    public function hasBillingHistory(string $businessId): bool
    {
        return BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $businessId)->exists()
            || OrderBillingEntry::withoutGlobalScopes()->where('business_id', $businessId)->exists();
    }
}
