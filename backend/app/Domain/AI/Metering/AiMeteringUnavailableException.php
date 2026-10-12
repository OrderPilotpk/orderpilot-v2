<?php

namespace App\Domain\AI\Metering;

use RuntimeException;

class AiMeteringUnavailableException extends RuntimeException
{
    public const ERROR_CODE = 'ai_metering_unavailable';

    public function __construct()
    {
        parent::__construct('AI metering is temporarily unavailable.');
    }
}
