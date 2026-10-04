<?php

namespace App\Domain\CommercialBilling;

use RuntimeException;

class CommercialOrderRestrictedException extends RuntimeException
{
    public const ERROR_CODE = 'ORDERING_TEMPORARILY_UNAVAILABLE';

    public const SAFE_MESSAGE = 'New online orders are temporarily unavailable for this restaurant. Please contact the restaurant directly.';

    public function __construct(
        string $message = self::SAFE_MESSAGE,
        int $code = 403,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }
}
