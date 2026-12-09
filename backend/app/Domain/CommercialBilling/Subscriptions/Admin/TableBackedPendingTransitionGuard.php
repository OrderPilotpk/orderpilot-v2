<?php

namespace App\Domain\CommercialBilling\Subscriptions\Admin;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Default guard: reads `business_commercial_model_transitions` (spec §5.3) when the table exists; before it exists nothing can be pending. */
final class TableBackedPendingTransitionGuard implements PendingTransitionGuard
{
    private const TABLE = 'business_commercial_model_transitions';

    /** A scheduled row waits for its effective time; a blocked row waits for an explicit recovery. Both hold the restaurant. */
    private const HOLDING = ['scheduled', 'blocked'];

    public function hasPending(string $businessId): bool
    {
        if (! Schema::hasTable(self::TABLE)) {
            return false;
        }

        return DB::table(self::TABLE)->where('business_id', $businessId)->whereIn('status', self::HOLDING)->exists();
    }
}
