<?php

namespace App\Domain\AI\Tools;

use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\MenuItem;

class AddToCartTool implements AiToolInterface
{
    public function __construct(
        private readonly RestaurantCartService $cartService
    ) {}

    public function getName(): string
    {
        return 'Add_To_Cart';
    }

    public function getDescription(): string
    {
        return 'Add an item from the menu to the active cart with quantity. Always provide the canonical item_id from Search_Catalog.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'item_id' => [
                    'type' => 'STRING',
                    'description' => 'The canonical menu item ID obtained from Search_Catalog, or item name.',
                ],
                'quantity' => [
                    'type' => 'INTEGER',
                    'description' => 'Quantity of the item to add (minimum 1). Defaults to 1.',
                ],
                'special_instructions' => [
                    'type' => 'STRING',
                    'description' => 'Optional customer notes or special preparation instructions.',
                ],
            ],
            'required' => ['item_id'],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        $conversationId = $context['conversation_id'] ?? null;

        if (!$businessId || !$conversationId) {
            return ['error' => 'Missing business_id or conversation_id in tool context'];
        }

        $rawItemId = trim((string) ($args['item_id'] ?? ''));
        if (empty($rawItemId)) {
            return ['error' => 'item_id is required to add an item to cart.'];
        }

        $quantity = max((int) ($args['quantity'] ?? 1), 1);
        $instructions = isset($args['special_instructions']) ? trim((string) $args['special_instructions']) : null;

        // Resolve MenuItem authoritatively
        $menuItem = MenuItem::where('business_id', $businessId)->find($rawItemId);
        if (!$menuItem) {
            $menuItem = MenuItem::where('business_id', $businessId)
                ->where(function ($q) use ($rawItemId) {
                    $q->where('name', 'like', "%{$rawItemId}%")
                      ->orWhere('description', 'like', "%{$rawItemId}%");
                })
                ->first();
        }

        if (!$menuItem) {
            return [
                'error' => "Menu item '{$rawItemId}' does not exist on the menu. Please verify with Search_Catalog first.",
            ];
        }

        if (!$menuItem->is_available) {
            return [
                'error' => "Menu item '{$menuItem->name}' is currently sold out.",
            ];
        }

        try {
            $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);
            $cart = $this->cartService->addItem($cart, (string) $menuItem->id, $quantity, null, [], $instructions);
            $formatted = $this->cartService->formatForAi($cart);
            $newCartItem = $cart->items->firstWhere('menu_item_id', $menuItem->id);

            return array_merge([
                'success' => true,
                'added_item' => [
                    'cart_item_id' => (string) ($newCartItem?->id ?? ''),
                    'menu_item_id' => (string) $menuItem->id,
                    'name' => (string) $menuItem->name,
                    'quantity' => $quantity,
                    'unit_price' => (float) $menuItem->price,
                ],
            ], $formatted);
        } catch (\Throwable $e) {
            return [
                'error' => $e->getMessage(),
            ];
        }
    }
}
