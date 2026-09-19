<?php

namespace App\Domain\AI\Services;

use App\Models\Business;

class EffectiveCapabilitiesResolver
{
    /**
     * Resolve effective capabilities taking into account vertical, subscription, features, and admin overrides.
     */
    public function resolve(Business $business): array
    {
        $features = [
            'broadcast' => $business->hasFeature('broadcast'),
            'analytics' => $business->hasFeature('analytics'),
            'ai_bot' => $business->hasFeature('ai_bot'),
            'whatsapp_gateway' => $business->hasFeature('whatsapp_gateway'),
            'order_placement' => $business->hasFeature('order_placement'),
            'catalog_sync' => $business->hasFeature('catalog_sync'),
            'voice_ordering' => $business->hasFeature('voice_ordering'),
        ];

        return [
            'vertical' => $business->type?->value ?? (is_string($business->type) ? $business->type : 'restaurant'),
            'features' => $features,
            'whatsapp_connected' => $business->whatsappConnection?->status === 'connected',
            'ai_active' => $business->isAiEnabled(),
        ];
    }

    /**
     * Filter allowed AI tool list based on physical capability resolution.
     */
    public function filterAllowedTools(Business $business, array $tools): array
    {
        $filtered = [];

        $canOrder = $business->hasFeature('order_placement');
        $canCatalog = $business->hasFeature('catalog_sync');

        $orderTools = [
            'Create_Order',
            'Add_To_Cart',
            'Add_Deal_To_Cart',
            'Update_Quantity',
            'Update_Cart_Addons',
            'Remove_From_Cart',
        ];

        $catalogTools = [
            'Search_Catalog',
            'Browse_Catalog',
        ];

        foreach ($tools as $tool) {
            if (in_array($tool, $orderTools, true) && !$canOrder) {
                continue;
            }
            if (in_array($tool, $catalogTools, true) && !$canCatalog) {
                continue;
            }
            $filtered[] = $tool;
        }

        return $filtered;
    }
}
