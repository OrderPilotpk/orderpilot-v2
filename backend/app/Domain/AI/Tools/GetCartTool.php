<?php

namespace App\Domain\AI\Tools;

use App\Domain\Restaurant\Services\RestaurantCartService;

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
            'properties' => [
                'delivery_address' => [
                    'type' => 'STRING',
                    'description' => 'Optional customer delivery address or area (e.g. "Latifabad", "house 35 block A latifabad") to calculate exact delivery fee.',
                ],
            ],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        $conversationId = $context['conversation_id'] ?? null;

        if (!$businessId || !$conversationId) {
            return ['error' => 'Missing business_id or conversation_id in tool context'];
        }

        $deliveryAddress = isset($args['delivery_address']) && trim((string) $args['delivery_address']) !== ''
            ? trim((string) $args['delivery_address'])
            : null;

        $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);

        if ($deliveryAddress) {
            if ($cart->customer) {
                $cart->customer->update(['delivery_address' => $deliveryAddress]);
            }
            if ($cart->conversation) {
                $meta = $cart->conversation->metadata ?? [];
                $meta['delivery_address'] = $deliveryAddress;
                $cart->conversation->update(['metadata' => $meta]);
            }
            $cart = $this->cartService->recalculateTotals($cart, $deliveryAddress);
        }

        return $this->cartService->formatForAi($cart);
    }
}
