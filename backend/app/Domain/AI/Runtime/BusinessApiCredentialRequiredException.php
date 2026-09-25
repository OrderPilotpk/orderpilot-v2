<?php

namespace App\Domain\AI\Runtime;

use RuntimeException;

class BusinessApiCredentialRequiredException extends RuntimeException
{
    public const ERROR_CODE = 'business_api_credential_required';

    public function __construct(string $message = 'Business API credential is required before AI can run.')
    {
        parent::__construct($message);
    }
}
