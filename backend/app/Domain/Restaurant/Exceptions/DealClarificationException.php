<?php

namespace App\Domain\Restaurant\Exceptions;

use Exception;

class DealClarificationException extends Exception
{
    public function __construct(
        string $message,
        private readonly array $clarificationData = [],
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function getClarificationData(): array
    {
        return $this->clarificationData;
    }
}
