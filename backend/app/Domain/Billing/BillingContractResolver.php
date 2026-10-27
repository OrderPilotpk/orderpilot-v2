<?php

namespace App\Domain\Billing;

use App\Models\BusinessBillingContract;
use Carbon\CarbonInterface;

final class BillingContractResolver
{
    public function resolveForBusinessAt(string $businessId, CarbonInterface $at): ?BusinessBillingContract
    {
        return BusinessBillingContract::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('effective_from', '<=', $at)
            ->where(function ($query) use ($at): void {
                $query->whereNull('effective_until')
                    ->orWhere('effective_until', '>', $at);
            })
            ->orderByDesc('effective_from')
            ->first();
    }
}
