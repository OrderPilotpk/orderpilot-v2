<?php

namespace App\Domain\AI\Tools;

use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\CartItem;

class RemoveFromCartTool implements AiToolInterface
{
    public function __construct(
        private readonly RestaurantCartService $cartService
    ) {}

    public function getName(): string
    {
        return 'Remove_From_Cart';
    }

    public function getDescription(): string
    {
        return 'Remove an item completely from the active cart.';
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
            ],
            'required' => ['cart_item_id'],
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
            return ['error' => 'cart_item_id is required to remove an item.'];
        }

        $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);
        $cart->loadMissing('items');

        // Strictly resolve by authoritative CartItem.id
        $cartItem = $cart->items->firstWhere('id', $rawItemId);

        if (!$cartItem) {
            return [
                'error' => "Cart item '{$rawItemId}' was not found in the active cart. You must provide the actual cart_item_id (use Get_Cart first if unknown).",
            ];
        }

        try {
            $removedName = $cartItem->item_name_snapshot;
            $cart = $this->cartService->removeItem($cart, (string) $cartItem->id);
            $formatted = $this->cartService->formatForAi($cart);

            return array_merge([
                'success' => true,
                'removed_item' => [
                    'id' => (string) $cartItem->id,
                    'name' => (string) $removedName,
                ],
            ], $formatted);
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }
}
