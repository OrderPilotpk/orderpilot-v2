<?php

namespace App\Domain\AI\Tools;

use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\DeliveryAddressGrounder;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Domain\AI\Services\ServerIssuedAuthorizationContext;
use App\Domain\CommercialBilling\CommercialOrderIntakeGuard;
use App\Domain\CommercialBilling\CommercialOrderRestrictedException;
use App\Domain\Restaurant\Services\PaymentMethodResolver;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\Cart;
use App\Models\RestaurantOrder;
use App\Services\BusinessPaymentMethodService;

class CreateOrderTool implements AiToolInterface
{
    public function __construct(
        private readonly RestaurantCartService $cartService,
        private readonly RestaurantOrderService $orderService,
        private readonly CustomerChoiceGrounder $grounder = new CustomerChoiceGrounder,
        private readonly DeliveryAddressGrounder $addressGrounder = new DeliveryAddressGrounder,
        private readonly OrderConfirmationGuard $confirmationGuard = new OrderConfirmationGuard
    ) {}

    public function getName(): string
    {
        return 'Create_Order';
    }

    public function getDescription(): string
    {
        return 'Prepare the authoritative order summary or place an already prepared order. Use checkout_action=confirm only when the current customer message clearly confirms the displayed final summary. Otherwise use prepare.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'checkout_action' => [
                    'type' => 'STRING',
                    'enum' => ['prepare', 'confirm'],
                    'description' => 'Set confirm only for an explicit customer decision to place the pending order after receiving its final summary. Default to prepare.',
                ],
                'fulfillment_type' => [
                    'type' => 'STRING',
                    'description' => 'Fulfillment mode (REQUIRED): "delivery" or "pickup". Customer must explicitly choose when both are supported.',
                ],
                'delivery_address' => [
                    'type' => 'STRING',
                    'description' => 'Customer physical street address or delivery location. Required for delivery orders; ignored for pickup.',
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
            // A confirmation resumes the server snapshot and needs no reconstructed fields.
            'required' => [],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $checkoutAction = (string) ($args['checkout_action'] ?? (! empty($args['confirmed_by_message_id']) ? 'confirm' : 'prepare'));
        if (! in_array($checkoutAction, ['prepare', 'confirm'], true)) {
            return ['error' => 'INVALID_CHECKOUT_ACTION'];
        }
        $businessId = $context['business_id'] ?? null;
        $conversationId = $context['conversation_id'] ?? null;

        if (! $businessId || ! $conversationId) {
            return ['error' => 'Missing business_id or conversation_id in tool context'];
        }

        // 0. Capability Check
        $business = Business::find($businessId);
        if ($business) {
            if (! $business->hasFeature('order_placement')) {
                return [
                    'error' => 'ORDER_PLACEMENT_DISABLED',
                    'message' => 'Automated ordering is currently unavailable for this store.',
                ];
            }

            if (app(CommercialOrderIntakeGuard::class)->isRestricted($business)) {
                return [
                    'error' => CommercialOrderRestrictedException::ERROR_CODE,
                    'message' => CommercialOrderRestrictedException::SAFE_MESSAGE,
                ];
            }

            try {
                $this->cartService->assertMutationAllowed($business);
            } catch (\Throwable $e) {
                return [
                    'error' => $e->getMessage(),
                ];
            }
        }

        // Diagnostic read-only mode check
        if (! empty($context['diagnostic_read_only'])) {
            return [
                'error' => 'MUTATION_DISABLED_IN_DIAGNOSTIC_MODE',
                'message' => 'Mutations are strictly prohibited in diagnostic read-only mode.',
            ];
        }

        // Verified server-issued authorization context
        $serverAuthContext = ($context['server_auth_context'] ?? null) instanceof ServerIssuedAuthorizationContext
            ? $context['server_auth_context']
            : null;

        // 0.1 Check for existing order with stable idempotency key
        $incomingMessageId = $context['incoming_message_id'] ?? ($context['message_id'] ?? null);
        if ($incomingMessageId) {
            $idempotencyKey = 'order_'.hash('sha256', "{$businessId}_{$conversationId}_{$incomingMessageId}_confirm");
            $existingOrder = RestaurantOrder::where('business_id', $businessId)
                ->where('idempotency_key', $idempotencyKey)
                ->with(['items', 'customer'])
                ->first();
            if ($existingOrder) {
                return array_merge([
                    'success' => true,
                ], $this->orderService->formatForAi($existingOrder, true), [
                    'payment_details' => $this->paymentDetails($business, (string) $existingOrder->payment_method),
                ]);
            }
        }

        // 1. Verify active cart
        $cart = Cart::where('business_id', $businessId)
            ->where('conversation_id', $conversationId)
            ->where('status', 'active')
            ->with(['items.menuItem', 'customer', 'conversation'])
            ->first();

        if (! $cart || $cart->items->isEmpty()) {
            return [
                'error' => 'CART_IS_EMPTY',
                'message' => 'Cart is currently empty. Please add items to the cart before confirming the order.',
            ];
        }

        $customerText = $context['incoming_text'] ?? null;
        $pendingConfirmation = $this->confirmationGuard->getPending($cart->conversation);
        $isAwaitingExplicitConfirmation = $checkoutAction === 'confirm'
            && $pendingConfirmation
            && ($pendingConfirmation['state'] ?? '') === OrderConfirmationGuard::STATE_AWAITING;

        if ($checkoutAction === 'confirm' && ! $isAwaitingExplicitConfirmation) {
            return [
                'error' => 'STALE_CONFIRMATION_STATE',
                'message' => 'A current customer-facing order summary is required before the order can be placed.',
            ];
        }

        // An explicit confirmation must resume only the persisted server-side checkout snapshot.
        // Do not trust or require reconstructed tool arguments for that confirmation turn.
        $rawFulfillment = $isAwaitingExplicitConfirmation
            ? ($pendingConfirmation['fulfillment_type'] ?? null)
            : ($args['fulfillment_type'] ?? null);
        $notes = $isAwaitingExplicitConfirmation
            ? ($pendingConfirmation['notes'] ?? null)
            : ($args['notes'] ?? null);

        $groundedFulfillment = $this->grounder->resolveGroundedFulfillment($customerText, $cart->conversation, $business, $rawFulfillment);

        if (! $groundedFulfillment) {
            $enabledFulfillments = $this->grounder->getEnabledFulfillmentTypes($business);

            return [
                'error' => 'FULFILLMENT_SELECTION_REQUIRED',
                'message' => 'Customer must choose between delivery and pickup. Please ask the customer: "Delivery karwani hai ya pickup karenge?"',
                'available_fulfillment_types' => $enabledFulfillments,
            ];
        }

        $fulfillmentType = $groundedFulfillment['fulfillment_type'];

        // 2.1 Ground Delivery Address
        $deliveryAddress = null;
        $deliveryAddressSource = null;

        if ($fulfillmentType === 'delivery') {
            $proposedAddress = $isAwaitingExplicitConfirmation
                ? ($pendingConfirmation['delivery_address'] ?? null)
                : ($args['delivery_address'] ?? null);
            if (empty($proposedAddress)) {
                $proposedAddress = $cart->customer?->delivery_address
                    ?: ($cart->conversation?->metadata['delivery_address_state']['address'] ?? null)
                    ?: ($cart->conversation?->metadata['pending_order_confirmation']['delivery_address'] ?? null);
            }
            if (empty($proposedAddress)) {
                $recentInbound = $cart->conversation?->messages()
                    ->where('direction', 'inbound')
                    ->where('sender_type', 'customer')
                    ->orderByDesc('id')
                    ->take(5)
                    ->get();
                if ($recentInbound) {
                    foreach ($recentInbound as $prevMsg) {
                        $txt = (string) $prevMsg->content;
                        if (preg_match('/(?:^|[^\w])(?:address|deliver|delivery)?\s*:?\s*([A-Za-z0-9\s,\/\-\.]{10,100}?(?:Hyderabad|Latifabad|Qasimabad|Saddar|Auto Bhan|Unit \d+)[A-Za-z0-9\s,\/\-\.]*)/iu', $txt, $m)) {
                            $proposedAddress = trim($m[1] ?: $m[0]);
                            break;
                        }
                    }
                }
            }
            $grounding = $this->addressGrounder->ground(
                $cart->conversation,
                $cart->customer,
                $proposedAddress,
                $customerText,
                $serverAuthContext,
                $cart
            );

            if (! $grounding['grounded']) {
                return [
                    'error' => 'DELIVERY_ADDRESS_NOT_GROUNDED',
                    'message' => 'Delivery address is required for delivery orders and must be provided by customer text or explicitly chosen from saved address.',
                ];
            }

            $deliveryAddress = $grounding['address'];
            $deliveryAddressSource = $grounding['source'];
            $sourceMsgId = $grounding['source_message_id'] ?? $incomingMessageId;
            $origSource = $grounding['original_source'] ?? null;
            $sourceText = $grounding['source_text'] ?? $customerText;

            // Persist grounded workflow address for current conversation lifecycle
            $this->addressGrounder->persistWorkflowAddress(
                $cart->conversation,
                $deliveryAddress,
                $deliveryAddressSource,
                (string) $cart->id,
                $sourceMsgId,
                $origSource,
                $sourceText
            );
        } else {
            $deliveryAddress = 'Pickup / Counter';
            $deliveryAddressSource = null;
        }

        // 3. Validate & Ground Payment Method
        $rawPaymentMethod = $isAwaitingExplicitConfirmation
            ? ($pendingConfirmation['payment_method'] ?? null)
            : ($args['payment_method'] ?? null);
        if (empty($rawPaymentMethod)) {
            return [
                'error' => 'PAYMENT_METHOD_REQUIRED',
                'message' => 'Payment method is required to place the order. Options: cod, jazzcash, easypaisa, bank_transfer.',
            ];
        }

        $canonicalPaymentMethod = PaymentMethodResolver::resolve($rawPaymentMethod);
        if (! $canonicalPaymentMethod) {
            return [
                'error' => 'INVALID_PAYMENT_METHOD',
                'message' => "Invalid payment method '{$rawPaymentMethod}'. Supported options are: ".implode(', ', PaymentMethodResolver::SUPPORTED_METHODS).'.',
            ];
        }

        if ($business) {
            $paymentService = new BusinessPaymentMethodService;
            $enabledMethods = $paymentService->getEnabledMethods($business);

            if (count($enabledMethods) > 1) {
                $isGrounded = false;
                if ($serverAuthContext !== null) {
                    $isGrounded = true;
                } else {
                    $isGrounded = $this->grounder->isPaymentMethodGrounded($canonicalPaymentMethod, $customerText, $cart->conversation);
                }

                if (! $isGrounded && $pendingConfirmation && ($pendingConfirmation['payment_method'] ?? null) === $canonicalPaymentMethod) {
                    $isGrounded = true;
                }

                if (! $isGrounded) {
                    $methodNames = array_map(fn ($m) => $m['name'] ?? $m['code'], $enabledMethods);
                    $this->grounder->storePendingPaymentSelection($cart->conversation, $enabledMethods);

                    return [
                        'error' => 'PAYMENT_SELECTION_REQUIRED',
                        'message' => 'Customer has not selected a payment method. Available options: '.implode(', ', $methodNames).'. Please ask the customer which payment method they prefer.',
                        'available_payment_methods' => $enabledMethods,
                    ];
                }
            }
        }

        // Recalculate cart totals for delivery
        if ($fulfillmentType === 'delivery' && ! empty($deliveryAddress)) {
            if ($business) {
                $deliveryQuote = app(\App\Services\DeliveryZoneService::class)->quote($business, $deliveryAddress);
                if (! ($deliveryQuote['is_eligible'] ?? false)) {
                    $candidateZones = $deliveryQuote['candidate_zones'] ?? [];
                    if (empty($candidateZones) && ! empty($business->metadata['delivery_zones'])) {
                        $candidateZones = array_column($business->metadata['delivery_zones'], 'name');
                    }
                    $zonesMsg = ! empty($candidateZones) ? ' Hamari delivery sirf in areas mein dastiyab hai: ' . implode(', ', $candidateZones) . '.' : '';

                    return [
                        'error' => 'OUT_OF_DELIVERY_ZONE',
                        'message' => 'Delivery is not available to this address.' . $zonesMsg,
                        'delivery_quote' => $deliveryQuote,
                    ];
                }
            }

            $cart = $this->cartService->recalculateTotals($cart, $deliveryAddress);
        }

        // 4. Server-Enforced Final Order Confirmation Guard Check
        $pendingConfirmation = $this->confirmationGuard->getPending($cart->conversation);
        $customerIsConfirming = $checkoutAction === 'confirm';

        // Check if customer current message is explicit confirmation
        if ($pendingConfirmation && ($pendingConfirmation['state'] ?? '') === OrderConfirmationGuard::STATE_AWAITING && $customerIsConfirming) {
            $this->confirmationGuard->authorize(
                $cart->conversation,
                $incomingMessageId,
                $cart,
                [
                    'fulfillment_type' => $fulfillmentType,
                    'delivery_address' => $deliveryAddress,
                    'delivery_address_source' => $pendingConfirmation['delivery_address_source'] ?? $deliveryAddressSource,
                    'payment_method' => $canonicalPaymentMethod,
                    'notes' => $notes,
                ],
                true
            );
            $pendingConfirmation = $this->confirmationGuard->getPending($cart->conversation);
        }

        $isAuthorized = $pendingConfirmation
            && ($pendingConfirmation['state'] ?? '') === OrderConfirmationGuard::STATE_AUTHORIZED
            && ! empty($pendingConfirmation['authorized']);

        // If not authorized yet:
        if (! $isAuthorized) {
            // An explicit confirmation on an existing stale/invalid state must return actionable error, not an endless summary loop
            if ($customerIsConfirming && $pendingConfirmation !== null) {
                return [
                    'error' => 'STALE_CONFIRMATION_STATE',
                    'message' => 'The order confirmation state is invalid or has expired. Please review your cart before confirming.',
                ];
            }

            $snapshot = $this->confirmationGuard->prepare($cart->conversation, $cart, [
                'subtotal' => $cart->subtotal,
                'delivery_fee' => $fulfillmentType === 'pickup' ? 0.00 : $cart->delivery_fee,
                'discount' => $cart->discount,
                'total' => $fulfillmentType === 'pickup' ? max(0.00, round((float) $cart->subtotal - (float) $cart->discount, 2)) : $cart->total,
                'fulfillment_type' => $fulfillmentType,
                'delivery_address' => $deliveryAddress,
                'delivery_address_source' => $deliveryAddressSource,
                'payment_method' => $canonicalPaymentMethod,
                'notes' => $notes,
            ], $incomingMessageId);

            return $this->confirmationGuard->formatConfirmationRequiredResponse($snapshot);
        }

        // 5. Place order via domain service with stable idempotency key
        if ($incomingMessageId) {
            $idempotencyKey = 'order_'.hash('sha256', "{$businessId}_{$conversationId}_{$incomingMessageId}_confirm");
        } else {
            $cartHash = $cart->id.'_v'.($cart->version ?? 1);
            $idempotencyKey = 'order_'.hash('sha256', "{$businessId}_{$conversationId}_{$cartHash}");
        }

        $params = [
            'fulfillment_type' => $fulfillmentType,
            'delivery_address' => $deliveryAddress,
            'delivery_address_source' => $pendingConfirmation['delivery_address_source'] ?? $deliveryAddressSource,
            'payment_method' => $canonicalPaymentMethod,
            'notes' => $notes,
        ];

        try {
            $orderData = $this->orderService->createFromCart(
                $businessId,
                $conversationId,
                $params,
                $idempotencyKey,
                $serverAuthContext
            );

            // Clear pending clarification, fulfillment selection, and confirmation guard state upon success
            if ($cart->conversation) {
                $conversation = $cart->conversation->fresh() ?? $cart->conversation;
                $this->grounder->clearPendingClarification($conversation);
                $this->grounder->clearFulfillmentChoice($conversation);
                $this->confirmationGuard->clear($conversation);
            }

            return array_merge([
                'success' => true,
            ], $orderData, [
                'payment_details' => $this->paymentDetails($business, $canonicalPaymentMethod),
            ]);
        } catch (CommercialOrderRestrictedException $e) {
            return [
                'error' => CommercialOrderRestrictedException::ERROR_CODE,
                'message' => CommercialOrderRestrictedException::SAFE_MESSAGE,
            ];
        } catch (\Throwable $e) {
            return [
                'error' => $e->getMessage(),
            ];
        }
    }

    private function paymentDetails(?Business $business, string $method): ?array
    {
        if (! $business || $method === 'cod') {
            return null;
        }

        $enabled = (new BusinessPaymentMethodService)->getEnabledMethods($business);

        return collect($enabled)->firstWhere('code', $method);
    }
}
