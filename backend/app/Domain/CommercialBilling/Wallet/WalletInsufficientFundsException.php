<?php

namespace App\Domain\CommercialBilling\Wallet;

use App\Domain\CommercialBilling\CommercialAccountingException;

/** The wallet cannot promise the requested funds to a new order. */
class WalletInsufficientFundsException extends CommercialAccountingException
{
    public const CODE = 'WALLET_INSUFFICIENT_FUNDS';

    public function __construct(public readonly int $requestedMinor, public readonly int $availableMinor)
    {
        parent::__construct(self::CODE.": Requested {$requestedMinor} but only {$availableMinor} is available (minor units).");
    }
}
