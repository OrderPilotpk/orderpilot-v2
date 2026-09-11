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
        return [];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        $conversationId = $context['conversation_id'] ?? null;

        if (!$businessId || !$conversationId) {
            return ['error' => 'Missing business_id or conversation_id in tool context'];
        }

        $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);
        return $this->cartService->formatForAi($cart);
    }
}
