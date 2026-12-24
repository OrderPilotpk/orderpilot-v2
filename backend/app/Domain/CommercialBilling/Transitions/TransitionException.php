<?php

namespace App\Domain\CommercialBilling\Transitions;

/** A billing-model transition rule was broken. Carries a stable code, an HTTP status and structured details (e.g. every readiness blocker). */
final class TransitionException extends \DomainException
{
    /** @param array<string, mixed>|null $details */
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 409, public readonly ?array $details = null)
    {
        parent::__construct($message);
    }
}
