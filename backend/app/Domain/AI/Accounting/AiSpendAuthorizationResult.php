<?php

namespace App\Domain\AI\Accounting;

final class AiSpendAuthorizationResult
{
    public function __construct(
        public readonly bool $authorized,
        public readonly ?string $reservationId,
        public readonly string $reason,
        public readonly ?string $availableBefore,
        public readonly string $reservedAmount,
    ) {}
}
