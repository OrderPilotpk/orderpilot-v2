<?php

namespace App\Domain\CommercialBilling\Plans;

/** A plan rule was broken. Carries a stable code, an HTTP status and structured details for the Plan Builder API. */
final class PlanException extends \DomainException
{
    /** @param array<string, mixed>|null $details */
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422, public readonly ?array $details = null)
    {
        parent::__construct($message);
    }
}
