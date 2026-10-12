<?php

namespace App\Domain\AI\Accounting;

use RuntimeException;

class AiSpendAuthorizationDeniedException extends RuntimeException
{
    public function __construct(public readonly AiSpendAuthorizationResult $result)
    {
        parent::__construct('AI spend authorization denied: '.$result->reason);
    }
}
