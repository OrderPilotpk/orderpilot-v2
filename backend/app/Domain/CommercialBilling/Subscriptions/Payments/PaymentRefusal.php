<?php

namespace App\Domain\CommercialBilling\Subscriptions\Payments;

use RuntimeException;

/** A stable, plain refusal of a subscription payment operation. The controllers turn it into the standard error envelope. */
final class PaymentRefusal extends RuntimeException
{
    /** @param array<string, mixed>|null $details */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        public readonly ?array $details = null,
    ) {
        parent::__construct($message);
    }
}
