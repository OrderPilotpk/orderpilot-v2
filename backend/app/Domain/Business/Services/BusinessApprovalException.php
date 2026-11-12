<?php

namespace App\Domain\Business\Services;

use RuntimeException;

/** An approval that must not happen (409). Thrown inside the approval transaction, so nothing is saved. */
final class BusinessApprovalException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
