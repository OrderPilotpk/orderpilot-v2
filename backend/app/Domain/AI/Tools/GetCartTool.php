<?php

namespace App\Domain\AI\Tools;

use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;
use App\Models\Cart;

class GetCartTool implements AiToolInterface
{
    public function __construct(
        private readonly RestaurantCartService $cartService
    ) {}

    public function getName(): string
    {
        return 'Get_Cart';
    }

    public function getDescription(): string
    {
        return 'Inspect active cart to view current items, quantities, unit prices, subtotal, delivery fee, and grand total.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            // Gemini's Schema.properties field is a JSON map. An empty PHP
            // array serializes as [], which the API rejects; force an empty
            // JSON object for this parameterless tool instead.
            'properties' => (object) [],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        $conversationId = $context['conversation_id'] ?? null;

        if (! $businessId || ! $conversationId) {
            return ['error' => 'Missing business_id or conversation_id in tool context'];
        }

        $cart = Cart::where('business_id', $businessId)
            ->where('conversation_id', $conversationId)
            ->where('status', 'active')
            ->with(['items.menuItem', 'items.variant', 'business', 'customer'])
            ->first();

        if (! $cart) {
            $cart = new Cart([
                'business_id' => $businessId,
                'conversation_id' => $conversationId,
                'status' => 'active',
                'subtotal' => 0,
                'delivery_fee' => 0,
                'discount' => 0,
                'total' => 0,
                'version' => 0,
            ]);
            $cart->setRelation('business', Business::find($businessId));
            $cart->setRelation('items', collect());
        }

        return $this->cartService->formatForAi($cart);
    }
}
