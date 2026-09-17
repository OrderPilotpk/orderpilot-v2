<?php

namespace App\Domain\AI\Tools;

use App\Domain\Restaurant\Services\RestaurantCartService;

class UpdateCartAddonsTool implements AiToolInterface
{
    public function __construct(
        private readonly RestaurantCartService $cartService
    ) {}

    public function getName(): string
    {
        return 'Update_Cart_Addons';
    }

    public function getDescription(): string
    {
        return 'Update or attach add-ons (with independent quantities) to an existing item in the active cart (e.g. extra naans, dip sauces, cheese, toppings).';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'cart_item_id' => [
                    'type' => 'STRING',
                    'description' => 'Optional cart_item_id UUID, menu_item_id, or item name of the existing item in cart. If omitted, targets the sole or relevant item in cart.',
                ],
                'item_id' => [
                    'type' => 'STRING',
                    'description' => 'Optional menu item ID or item name of the item already in the cart.',
                ],
                'add_ons' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'name' => [
                                'type' => 'STRING',
                                'description' => 'Add-on name or ID (e.g. "Naan", "Dip Sauce", "Extra Cheese")',
                            ],
                            'id' => [
                                'type' => 'STRING',
                                'description' => 'Optional add-on UUID',
                            ],
                            'quantity' => [
                                'type' => 'INTEGER',
                                'description' => 'Quantity of this add-on to include (e.g. 4 for 4 naans)',
                            ],
                        ],
                    ],
                    'description' => 'List of add-ons with their respective quantities (e.g. [{"name": "Naan", "quantity": 4}, {"name": "Dip Sauce", "quantity": 2}]).',
                ],
                'add_on_ids' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'STRING',
                    ],
                    'description' => 'Optional list of add-on IDs or names for backwards compatibility.',
                ],
            ],
            'required' => [],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        $conversationId = $context['conversation_id'] ?? null;

        if (!$businessId || !$conversationId) {
            return ['error' => 'Missing business_id or conversation_id in tool context'];
        }

        $target = $args['cart_item_id'] ?? $args['item_id'] ?? null;
        if (is_string($target)) {
            $target = trim($target);
        }

        $addOnsInput = [];
        if (!empty($args['add_ons']) && is_array($args['add_ons'])) {
            $addOnsInput = $args['add_ons'];
        } elseif (!empty($args['add_on_ids']) && is_array($args['add_on_ids'])) {
            $addOnsInput = $args['add_on_ids'];
        }

        if (empty($addOnsInput)) {
            return ['error' => 'add_ons parameter is required with at least one add-on specified.'];
        }

        try {
            $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);
            $cart = $this->cartService->updateItemAddOns($cart, $target ?: null, $addOnsInput);
            $formatted = $this->cartService->formatForAi($cart);

            return array_merge([
                'success' => true,
                'message' => 'Cart add-ons updated successfully.',
            ], $formatted);
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }
}
