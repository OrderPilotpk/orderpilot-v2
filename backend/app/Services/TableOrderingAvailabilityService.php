<?php

namespace App\Services;

use App\Models\Business;

class TableOrderingAvailabilityService
{
    /**
     * Business::hasFeature() owns plan and SuperAdmin override semantics.
     */
    public function isAvailable(Business $business, array $settings): bool
    {
        return $this->isEntitled($business)
            && (bool) ($settings['enabled'] ?? false);
    }

    public function isEntitled(Business $business): bool
    {
        return $business->hasFeature('table_ordering');
    }
}
