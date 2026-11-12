<?php

namespace App\Domain\CommercialBilling\Wallet;

use RuntimeException;

/** A commission refund that must not happen. Thrown inside the refund transaction, so nothing is saved. */
final class CommissionRefundException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
