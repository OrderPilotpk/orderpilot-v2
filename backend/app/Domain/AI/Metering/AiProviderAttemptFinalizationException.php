<?php

namespace App\Domain\AI\Metering;

use RuntimeException;

class AiProviderAttemptFinalizationException extends RuntimeException
{
    public const ERROR_CODE = 'ai_provider_attempt_finalization_failed';

    public function __construct(public readonly string $attemptId, \Throwable $previous)
    {
        parent::__construct('AI provider attempt finalization failed.', 0, $previous);
    }
}
