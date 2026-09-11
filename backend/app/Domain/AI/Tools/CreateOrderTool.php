<?php

namespace App\Domain\AI\Tools;

use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Cart;
use Illuminate\Support\Str;

class CreateOrderTool implements AiToolInterface
{
    public function __construct(
        private readonly RestaurantCartService $cartService,
        private readonly RestaurantOrderService $orderService
    ) {}

    public function getName(): string
    {
        return 'Create_Order';
    }

    public function getDescription(): string
    {
        return 'Confirm and place the customer order from the active cart. Delivery address is required.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'delivery_address' => [
                    'type' => 'STRING',
                    'description' => 'Customer physical street address or delivery location. Required for delivery orders.',
                ],
                'payment_method' => [
                    'type' => 'STRING',
                    'description' => 'Payment method: "cod" (Cash On Delivery). Defaults to "cod".',
                ],
                'notes' => [
                    'type' => 'STRING',
                    'description' => 'Optional customer delivery notes (e.g. call upon arrival, gate code).',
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

        // 1. Verify active cart
        $cart = Cart::where('business_id', $businessId)
            ->where('conversation_id', $conversationId)
            ->where('status', 'active')
            ->with(['items.menuItem', 'customer'])
            ->first();

        if (!$cart || $cart->items->isEmpty()) {
            return [
                'error' => 'CART_IS_EMPTY',
                'message' => 'Cart is currently empty. Please add items to the cart before confirming the order.',
            ];
        }

        // 2. Validate delivery address
        $deliveryAddress = trim((string) ($args['delivery_address'] ?? ''));
        if (empty($deliveryAddress)) {
            $customerAddress = $cart->customer?->address ?? null;
            if (!empty($customerAddress)) {
                $deliveryAddress = $customerAddress;
            }
        }

        if (empty($deliveryAddress)) {
            return [
                'error' => 'MISSING_DELIVERY_ADDRESS',
                'message' => 'Delivery address is required to place the order. Please ask the customer: "Apna delivery address bata dein taake order place kiya ja sake."',
            ];
        }

        // 3. Place order via domain service
        $idempotencyKey = (string) Str::uuid();
        $params = [
            'fulfillment_type' => 'delivery',
            'delivery_address' => $deliveryAddress,
            'payment_method' => $args['payment_method'] ?? 'cod',
            'notes' => $args['notes'] ?? null,
        ];

        try {
            $orderData = $this->orderService->createFromCart(
                $businessId,
                $conversationId,
                $params,
                $idempotencyKey
            );

            return array_merge([
                'success' => true,
            ], $orderData);
        } catch (\Throwable $e) {
            return [
                'error' => $e->getMessage(),
            ];
        }
    }
}
