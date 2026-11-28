<?php

namespace Tests\Support;

use App\Models\CommercialBillingPlatformSetting;

/**
 * A configured weekly pricing template, so a legacy (non-PAYG) approval can price the restaurant. Since Phase 2 an approval
 * that cannot price the restaurant is refused (billing contract §4, T03), so tests that approve weekly restaurants need it.
 */
trait ConfiguresCommercialPricingTemplate
{
    protected function configureWeeklyPricingTemplate(int $basisPoints = 200): void
    {
        CommercialBillingPlatformSetting::updateOrCreate(['id' => CommercialBillingPlatformSetting::SINGLETON_ID], [
            'default_rate_basis_points' => $basisPoints,
            'default_billable_sources' => ['whatsapp_ai', 'table_qr', 'web'],
            'default_eligible_components' => ['items', 'delivery'],
            'default_discount_treatment' => 'after_discount',
            'pdf_generation_enabled' => false,
            'reminders_enabled' => true,
        ]);
    }
}
