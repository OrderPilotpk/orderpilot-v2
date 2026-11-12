<?php

namespace App\Domain\Business\Services;

use App\Models\Business;

final class BusinessApprovalResult
{
    public function __construct(
        public readonly Business $business,
        public readonly string $pricing,
        public readonly int $trialDays,
        public readonly bool $payg,
        public readonly bool $trialKept,
    ) {}
}
