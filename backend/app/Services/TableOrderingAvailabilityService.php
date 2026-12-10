<?php

namespace App\Services;

use App\Domain\CommercialBilling\Entitlements\FeatureRefusal;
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

    /** Which layer refuses table ordering (entitlement first, then the owner's own setting), or null while it is available. */
    public function refusalCode(Business $business, array $settings): ?string
    {
        return FeatureRefusal::forBusiness($business, 'table_ordering')
            ?? ((bool) ($settings['enabled'] ?? false) ? null : FeatureRefusal::OWNER_SETTING_OFF);
    }
}
