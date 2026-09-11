<?php

namespace App\Domain\AI\Tools;

use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\CartItem;

class UpdateQuantityTool implements AiToolInterface
{
    public function __construct(
        private readonly RestaurantCartService $cartService
    ) {}

    public function getName(): string
    {
        return 'Update_Quantity';
    }

    public function getDescription(): string
    {
        return 'Update the quantity of an item in the active cart. Set quantity to 0 to remove.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'cart_item_id' => [
                    'type' => 'STRING',
                    'description' => 'The authoritative cart_item_id (CartItem UUID) from Get_Cart or Add_To_Cart. Must NOT be the menu_item_id.',
                ],
                'quantity' => [
                    'type' => 'INTEGER',
                    'description' => 'New target quantity (0 removes the item).',
                ],
            ],
            'required' => ['cart_item_id', 'quantity'],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        $conversationId = $context['conversation_id'] ?? null;

        if (!$businessId || !$conversationId) {
            return ['error' => 'Missing business_id or conversation_id in tool context'];
        }

        $rawItemId = trim((string) ($args['cart_item_id'] ?? ''));
        if (empty($rawItemId)) {
            return ['error' => 'cart_item_id is required to update quantity.'];
        }

        $quantity = (int) ($args['quantity'] ?? 1);

        $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);
        $cart->loadMissing('items');

        // Strictly resolve by authoritative CartItem.id
        $cartItem = $cart->items->firstWhere('id', $rawItemId);

        if (!$cartItem) {
            return [
                'error' => "Cart item '{$rawItemId}' is not in the active cart. You must provide the actual cart_item_id (use Get_Cart first if unknown).",
            ];
        }

        try {
            $cart = $this->cartService->updateQuantity($cart, (string) $cartItem->id, $quantity);
            $formatted = $this->cartService->formatForAi($cart);

            return array_merge([
                'success' => true,
                'updated_item' => [
                    'id' => (string) $cartItem->id,
                    'name' => (string) $cartItem->item_name_snapshot,
                    'new_quantity' => max(0, $quantity),
                ],
            ], $formatted);
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }
}
