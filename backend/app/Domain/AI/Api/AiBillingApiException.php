<?php

namespace App\Domain\AI\Api;

use RuntimeException;

class AiBillingApiException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
