<?php

namespace App\Domain\Agent\Capabilities;

use App\Domain\Agent\Tools\Restaurant\BrowseMenuTool;
use App\Domain\Agent\Tools\Restaurant\GetDeliveryInfoTool;
use App\Domain\Agent\Tools\Restaurant\SearchMenuTool;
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
        return [$this->search, $this->browse, $this->delivery];
    }

    public function guidance(Business $business): string
    {
        return implode("\n", [
            'Menu: use search_menu for specific dishes and browse_menu for the full menu or deals. Quote prices, sizes and add-ons exactly as returned; never combine or calculate totals.',
            'If an item has several sizes or variants, mention the options rather than choosing one.',
            'Dietary, allergen and preparation questions: check search_knowledge as well as the menu; the business may have answered them there. Never guarantee a dish is free of an allergen unless that is stated.',
            'Delivery: use get_delivery_info for delivery areas, fees and pickup. Delivery time is not configured; do not estimate it.',
        ]);
    }
}
