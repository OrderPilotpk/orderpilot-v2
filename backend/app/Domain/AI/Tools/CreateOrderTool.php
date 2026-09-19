<?php

namespace App\Domain\AI\Tools;

use App\Domain\Restaurant\Services\PaymentMethodResolver;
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
        return 'Place customer order from active cart. Every order is created in "new" status. For COD, payment_status is "pending". For manual online payments (JazzCash/EasyPaisa/Bank Transfer), payment_status is "awaiting_receipt".';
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
                    'description' => 'Payment method (REQUIRED): "cod" (Cash On Delivery), "jazzcash", "easypaisa", or "bank_transfer".',
                ],
                'notes' => [
                    'type' => 'STRING',
                    'description' => 'Optional customer delivery notes (e.g. call upon arrival, gate code).',
                ],
            ],
            'required' => ['delivery_address', 'payment_method'],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        $conversationId = $context['conversation_id'] ?? null;

        if (!$businessId || !$conversationId) {
            return ['error' => 'Missing business_id or conversation_id in tool context'];
        }

        // 0. Check for existing order with stable idempotency key before active cart check (P0-14)
        $incomingMessageId = $context['incoming_message_id'] ?? ($context['message_id'] ?? null);
        if ($incomingMessageId) {
            $idempotencyKey = 'order_' . hash('sha256', "{$businessId}_{$conversationId}_{$incomingMessageId}_confirm");
            $existingOrder = \App\Models\RestaurantOrder::where('business_id', $businessId)
                ->where('idempotency_key', $idempotencyKey)
                ->with(['items', 'customer'])
                ->first();
            if ($existingOrder) {
                return array_merge([
                    'success' => true,
                ], $this->orderService->formatForAi($existingOrder, true));
            }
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

        // 3. Validate payment method strictly
        $rawPaymentMethod = $args['payment_method'] ?? null;
        if (empty($rawPaymentMethod)) {
            return [
                'error' => 'PAYMENT_METHOD_REQUIRED',
                'message' => 'Payment method is required to place the order. Options: cod, jazzcash, easypaisa, bank_transfer.',
            ];
        }

        $canonicalPaymentMethod = PaymentMethodResolver::resolve($rawPaymentMethod);
        if (!$canonicalPaymentMethod) {
            return [
                'error' => 'INVALID_PAYMENT_METHOD',
                'message' => "Invalid payment method '{$rawPaymentMethod}'. Supported options are: " . implode(', ', PaymentMethodResolver::SUPPORTED_METHODS) . '.',
            ];
        }

        // 4. Place order via domain service with stable idempotency key (P0-14)
        $incomingMessageId = $context['incoming_message_id'] ?? ($context['message_id'] ?? null);
        if ($incomingMessageId) {
            $idempotencyKey = 'order_' . hash('sha256', "{$businessId}_{$conversationId}_{$incomingMessageId}_confirm");
        } else {
            $cartHash = $cart->id . '_v' . ($cart->version ?? 1);
            $idempotencyKey = 'order_' . hash('sha256', "{$businessId}_{$conversationId}_{$cartHash}");
        }

        $params = [
            'fulfillment_type' => 'delivery',
            'delivery_address' => $deliveryAddress,
            'payment_method' => $canonicalPaymentMethod,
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
