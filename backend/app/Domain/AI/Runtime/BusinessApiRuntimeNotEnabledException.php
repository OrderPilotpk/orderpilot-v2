<?php

namespace App\Domain\AI\Runtime;

use RuntimeException;

class BusinessApiRuntimeNotEnabledException extends RuntimeException
{
    public const ERROR_CODE = 'business_api_runtime_not_enabled';

    public function __construct()
    {
        parent::__construct('Business API runtime is not enabled yet.');
    }
}
