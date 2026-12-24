<?php

namespace App\Domain\Agent\Capabilities;

use App\Domain\Agent\Tools\Restaurant\BrowseMenuTool;
use App\Domain\Agent\Tools\Restaurant\GetDeliveryInfoTool;
use App\Domain\Agent\Tools\Restaurant\SearchMenuTool;
use App\Domain\Agent\Tools\Restaurant\SendMenuTool;
use App\Enums\BusinessType;
use App\Models\Business;

/**
 * Read-only restaurant menu and delivery information. Ordering is a separate,
 * transactional pack and is not part of this capability.
 */
class RestaurantMenuCapability implements Capability
{
    public function __construct(
        private readonly SearchMenuTool $search,
        private readonly BrowseMenuTool $browse,
        private readonly GetDeliveryInfoTool $delivery,
        private readonly SendMenuTool $sendMenu,
    ) {}

    public function key(): string
    {
        return 'restaurant_menu';
    }

    public function appliesTo(Business $business): bool
    {
        $type = $business->type instanceof BusinessType ? $business->type : BusinessType::tryFrom((string) $business->type);

        return $type === BusinessType::RESTAURANT
            && $business->hasCapability('menu')
            && $business->hasFeature('catalog_sync');
    }

    public function tools(Business $business): array
    {
        return [$this->search, $this->browse, $this->delivery, $this->sendMenu];
    }

    public function guidance(Business $business): string
    {
        return implode("\n", [
            'Menu: use search_menu for specific dishes and browse_menu for the full menu or deals. Quote prices, sizes and add-ons exactly as returned; never combine or calculate totals.',
            'If search_menu finds nothing, never say the item or category is not on the menu: offer the menu_categories it returns, or check with browse_menu.',
            'When the customer asks to see or receive the whole menu (menu card, full menu), call send_menu; the menu is delivered for you, so do not write it out. Questions about particular dishes, prices, sizes or add-ons are answered with search_menu or browse_menu, not send_menu.',
            'If an item has several sizes or variants, mention the options rather than choosing one.',
            'Answer about the items the customer asked about. Mention deals, other dishes or add-ons only when they ask for recommendations, deals or what else is available.',
            'Dietary, allergen and preparation questions: check search_knowledge as well as the menu; the business may have answered them there. Never guarantee a dish is free of an allergen unless that is stated.',
            'Delivery: use get_delivery_info for delivery areas, fees and pickup. Delivery time is not configured; do not estimate it.',
        ]);
    }
}
