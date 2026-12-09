<?php

namespace App\Domain\CommercialBilling\Subscriptions\Invoices;

use RuntimeException;

/** A refused invoice operation with a stable code and the HTTP status the API answers with. */
final class SubscriptionInvoiceException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }
}
