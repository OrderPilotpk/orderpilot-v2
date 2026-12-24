<?php

namespace App\Domain\CommercialBilling\Onboarding;

/** A monthly sign-up or approval rule was broken. A stable code, an HTTP status and structured details; thrown before anything is saved. */
final class OnboardingException extends \DomainException
{
    /** @param array<string, mixed>|null $details */
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422, public readonly ?array $details = null)
    {
        parent::__construct($message);
    }
}
