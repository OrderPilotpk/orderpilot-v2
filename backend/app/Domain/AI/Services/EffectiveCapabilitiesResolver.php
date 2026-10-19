<?php

namespace App\Domain\AI\Services;

use App\Domain\AI\Tools\AddDealToCartTool;
use App\Domain\AI\Tools\AddToCartTool;
use App\Domain\AI\Tools\BrowseCatalogTool;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\AI\Tools\DeclineOrderTool;
use App\Domain\AI\Tools\ResolveItemProposalTool;
use App\Domain\AI\Tools\RemoveFromCartTool;
use App\Domain\AI\Tools\SearchCatalogTool;
use App\Domain\AI\Tools\SetDeliveryAddressTool;
use App\Domain\AI\Tools\UpdateCartAddonsTool;
use App\Domain\AI\Tools\UpdateQuantityTool;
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
     * Canonical mapping between business capabilities and tool names/classes.
     */
    public const CAPABILITY_TOOL_MAPPING = [
        'order_placement' => [
            'Create_Order' => CreateOrderTool::class,
            'Decline_Order' => DeclineOrderTool::class,
            'Add_To_Cart' => AddToCartTool::class,
            'Add_Deal_To_Cart' => AddDealToCartTool::class,
            'Update_Quantity' => UpdateQuantityTool::class,
            'Update_Cart_Addons' => UpdateCartAddonsTool::class,
            'Set_Delivery_Address' => SetDeliveryAddressTool::class,
            'Remove_From_Cart' => RemoveFromCartTool::class,
            'Propose_Item' => \App\Domain\AI\Tools\ProposeItemTool::class,
            'Resolve_Item_Proposal' => ResolveItemProposalTool::class,
        ],
        'catalog_sync' => [
            'Search_Catalog' => SearchCatalogTool::class,
            'Browse_Catalog' => BrowseCatalogTool::class,
        ],
    ];

    /**
     * Filter allowed AI tool list based on physical capability resolution.
     */
    public function filterAllowedTools(Business $business, array $tools): array
    {
        $filtered = [];

        $disabledTools = [];
        foreach (self::CAPABILITY_TOOL_MAPPING as $feature => $toolMap) {
            if (! $business->hasFeature($feature)) {
                foreach (array_keys($toolMap) as $tName) {
                    $disabledTools[] = $tName;
                }
            }
        }

        foreach ($tools as $tool) {
            if (in_array($tool, $disabledTools, true)) {
                continue;
            }
            $filtered[] = $tool;
        }

        return array_values($filtered);
    }

    /**
     * Get all tool names governed by a capability.
     */
    public static function getToolsForCapability(string $capability): array
    {
        return self::CAPABILITY_TOOL_MAPPING[$capability] ?? [];
    }

    /**
     * Get the governing capability for a tool name.
     */
    public static function getCapabilityForTool(string $toolName): ?string
    {
        foreach (self::CAPABILITY_TOOL_MAPPING as $cap => $tools) {
            if (array_key_exists($toolName, $tools)) {
                return $cap;
            }
        }

        return null;
    }
}
