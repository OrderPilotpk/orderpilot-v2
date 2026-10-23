<?php

namespace App\Domain\Agent\Tools\Restaurant;

use App\Domain\Agent\Restaurant\OrderDraftService;
use App\Domain\Agent\Tools\AgentTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\Agent\Tools\ToolResult;
use App\Domain\Agent\Tools\ToolTier;
use App\Services\DeliveryZoneService;

/**
 * Delivery coverage and fees from the canonical DeliveryZoneService. Delivery
 * duration is not configured anywhere in the platform and is never returned.
 */
class GetDeliveryInfoTool implements AgentTool
{
    public function __construct(
        private readonly DeliveryZoneService $zones,
        private readonly OrderDraftService $drafts,
    ) {}

    public function name(): string
    {
        return 'get_delivery_info';
    }

    public function description(): string
    {
        return 'Check whether delivery and pickup are offered, the configured delivery areas, and the delivery fee and minimum order for a customer\'s area.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'area' => ['type' => 'STRING', 'description' => 'Optional customer area or address to quote.', 'maxLength' => 160],
            ],
        ];
    }

    public function tier(): ToolTier
    {
        return ToolTier::Read;
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        $business = $context->business;
        $metadata = $business->metadata ?? [];
        $area = isset($arguments['area']) && trim((string) $arguments['area']) !== '' ? trim((string) $arguments['area']) : null;

        // Same resolution checkout applies (takeaway_enabled, then legacy pickup_enabled; enabled by default).
        $fulfillment = $this->drafts->enabledFulfillmentTypes($business);

        $data = [
            'delivery_offered' => in_array('delivery', $fulfillment, true),
            'pickup_offered' => in_array('pickup', $fulfillment, true),
            'delivery_areas' => array_values(array_map(fn (array $z) => array_filter([
                'name' => $z['name'] ?? null,
                'fee' => isset($z['fee']) && $z['fee'] !== '' ? (float) $z['fee'] : null,
                'min_order' => isset($z['min_order']) && $z['min_order'] !== '' ? (float) $z['min_order'] : null,
            ], fn ($v) => $v !== null), (array) ($metadata['delivery_zones'] ?? []))),
            'delivery_time' => 'not_configured',
        ];

        if ($area !== null) {
            $quote = $this->zones->quote($business, $area);
            $data['quote'] = array_filter([
                'area' => $area,
                'status' => $quote['status'] ?? null,
                'eligible' => $quote['is_eligible'] ?? null,
                'matched_area' => $quote['matched_zone_name'] ?? null,
                'fee' => $quote['fee'] ?? null,
                'min_order' => $quote['min_order'] ?? null,
                'needs_clarification' => $quote['requires_clarification'] ?? null,
            ], fn ($v) => $v !== null);
        }

        return ToolResult::ok($data);
    }
}
