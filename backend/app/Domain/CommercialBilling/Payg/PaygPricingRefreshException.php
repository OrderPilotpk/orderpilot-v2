<?php

namespace App\Domain\CommercialBilling\Payg;

use App\Domain\CommercialBilling\CommercialAccountingException;

/**
 * A restaurant's pricing could not be brought up to the current PAYG terms (for example a price scheduled by hand leaves no
 * room). The order is not priced at all rather than priced at a stale rate, and the cause is logged for the SuperAdmin.
 */
class PaygPricingRefreshException extends CommercialAccountingException
{
    public const CODE = 'PAYG_PRICING_REFRESH_FAILED';

    public function __construct(public readonly string $businessId, string $cause)
    {
        parent::__construct(self::CODE.": The PAYG pricing of this restaurant could not be brought up to date ({$cause}). No order was priced at an out-of-date rate.");
    }
}
