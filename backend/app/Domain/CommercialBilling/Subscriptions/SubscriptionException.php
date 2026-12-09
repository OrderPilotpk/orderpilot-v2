<?php

namespace App\Domain\CommercialBilling\Subscriptions;

/** A subscription rule was broken. Carries a stable code, an HTTP status and structured details. */
final class SubscriptionException extends \DomainException
{
    /** @param array<string, mixed>|null $details */
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 409, public readonly ?array $details = null)
    {
        parent::__construct($message);
    }
}
