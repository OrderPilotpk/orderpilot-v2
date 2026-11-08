<?php

namespace App\Domain\CommercialBilling\Wallet;

use App\Domain\CommercialBilling\CommercialAccountingException;

/**
 * The fee to charge is larger than the funds held for the order. It is never charged silently: that would spend money
 * promised to other orders. The hold must first be resized (which needs available funds) or the order reviewed.
 */
class WalletFeeExceedsReservationException extends CommercialAccountingException
{
    public const CODE = 'WALLET_FEE_EXCEEDS_RESERVATION';

    public function __construct(public readonly int $feeMinor, public readonly int $heldMinor)
    {
        parent::__construct(self::CODE.": The fee {$feeMinor} is larger than the {$heldMinor} held for this order (minor units). Resize the hold first.");
    }
}
