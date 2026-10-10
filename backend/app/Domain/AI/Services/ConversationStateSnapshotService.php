<?php

namespace App\Domain\AI\Services;

use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\RestaurantOrder;
use App\Services\BusinessOperatingHoursService;
use Illuminate\Support\Carbon;

class ConversationStateSnapshotService
{
    public function __construct(
        private readonly BusinessOperatingHoursService $operatingHoursService = new BusinessOperatingHoursService,
        private readonly EffectiveCapabilitiesResolver $capabilitiesResolver = new EffectiveCapabilitiesResolver,
        private readonly RestaurantCartService $cartService = new RestaurantCartService,
        private readonly CustomerChoiceGrounder $grounder = new CustomerChoiceGrounder
    ) {}

    /**
     * Build an authoritative real-time snapshot of conversation and domain state.
     */
    public function capture(Business $business, Conversation $conversation, array $options = []): array
    {
        return $this->buildSnapshot($business, $conversation, $options);
    }

    /**
     * Build an authoritative real-time snapshot of conversation and domain state.
     */
    public function buildSnapshot(Business $business, Conversation $conversation, array $options = []): array
    {
        $conversation->loadMissing('customer');
        $customer = $conversation->customer;

        // 1. Delivery location state: persistent saved address vs active grounded workflow address
        $persistentSavedAddress = $customer?->delivery_address ?? $customer?->address;
        $workflowAddressState = $conversation->metadata['delivery_address_state'] ?? null;
        $groundedActiveAddress = is_array($workflowAddressState) ? ($workflowAddressState['address'] ?? null) : null;
        $groundedActiveSource = is_array($workflowAddressState) ? ($workflowAddressState['source'] ?? null) : null;

        $savedArea = $customer?->delivery_area
            ?? $customer?->area
            ?? ($conversation->metadata['area'] ?? null);

        $hasSavedAddress = ! empty($persistentSavedAddress);

        // 2. Active Cart State
        $cart = Cart::where('business_id', $business->id)
            ->where('conversation_id', $conversation->id)
            ->where('status', 'active')
            ->with(['items.menuItem', 'items.deal'])
            ->first();

        $cartState = null;
        if ($cart && $cart->items->isNotEmpty()) {
            $formattedCart = $this->cartService->formatForAi($cart);
            $cartState = [
                'cart_id' => (string) $cart->id,
                'status' => $cart->status,
                'version' => (int) $cart->version,
                'items_count' => count($formattedCart['items'] ?? []),
                'items' => $formattedCart['items'] ?? [],
                'subtotal' => (float) $cart->subtotal,
                'delivery_fee' => $formattedCart['delivery_fee'],
                'delivery_fee_status' => $formattedCart['delivery_fee_status'] ?? null,
                'is_delivery_fee_configured' => $formattedCart['is_delivery_fee_configured'] ?? false,
                'discount' => (float) $cart->discount,
                'total' => (float) $cart->total,
            ];
        }

        // 3. Current Active / Latest Order in Current Session
        $latestOrder = RestaurantOrder::where('business_id', $business->id)
            ->where(function ($q) use ($conversation, $customer) {
                $q->where('conversation_id', $conversation->id);
                if ($customer) {
                    $q->orWhere('customer_id', $customer->id);
                }
            })
            ->latest('placed_at')
            ->latest('created_at')
            ->first();

        $orderState = null;
        if ($latestOrder) {
            $sessionStart = $conversation->metadata['ai_session_started_at'] ?? null;
            $idleHours = (int) config('ai.conversation_idle_hours', 24);
            $isRecentSession = $sessionStart
                ? $latestOrder->created_at->gte(Carbon::parse($sessionStart))
                : $latestOrder->created_at->gte(now()->subHours($idleHours));

            if ($isRecentSession) {
                $orderState = [
                    'order_id' => (string) $latestOrder->id,
                    'order_number' => $latestOrder->order_number,
                    'status' => $latestOrder->status,
                    'payment_method' => $latestOrder->payment_method,
                    'payment_status' => $latestOrder->payment_status,
                    'total' => (float) $latestOrder->total,
                    'delivery_address' => $latestOrder->delivery_address,
                    'has_payment_receipt' => ! empty($latestOrder->payment_receipt_path),
                    'placed_at' => $latestOrder->placed_at?->toIso8601String(),
                ];
            }
        }

        // 4. Operating Status
        $operatingStatus = $this->operatingHoursService->resolve($business);

        // 5. Capabilities
        $capabilities = $this->capabilitiesResolver->resolve($business);

        // 6. Greeting State, Pending Clarification & Fulfillment State
        $alreadyGreeted = $this->grounder->isAlreadyGreeted($conversation);
        $isDiagnostic = ! empty($options['diagnostic_read_only']);
        if ($isDiagnostic) {
            $peek = $this->grounder->peekPendingClarification($conversation);
            $pendingClarification = ($peek && ($peek['_validity'] ?? '') === 'active') ? $peek : null;
            if ($pendingClarification) {
                unset($pendingClarification['_validity'], $pendingClarification['is_valid']);
            }
        } else {
            $pendingClarification = $this->grounder->getPendingClarification($conversation);
        }
        $enabledFulfillmentTypes = $this->grounder->getEnabledFulfillmentTypes($business);
        $savedFulfillment = $conversation->metadata['fulfillment_type'] ?? null;

        // 7. Safe Checkout Confirmation State (WITHOUT secret token)
        $pendingConfirmation = $conversation->metadata['pending_order_confirmation'] ?? null;
        $checkoutConfirmation = null;
        if (is_array($pendingConfirmation) && ! empty($pendingConfirmation['state'])) {
            $checkoutConfirmation = [
                'state' => (string) $pendingConfirmation['state'],
                'confirmation_required' => $pendingConfirmation['state'] === OrderConfirmationGuard::STATE_AWAITING,
                'cart_id' => $pendingConfirmation['cart_id'] ?? null,
                'cart_version' => $pendingConfirmation['cart_version'] ?? null,
                'subtotal' => (float) ($pendingConfirmation['subtotal'] ?? 0),
                'delivery_fee' => (float) ($pendingConfirmation['delivery_fee'] ?? 0),
                'discount' => (float) ($pendingConfirmation['discount'] ?? 0),
                'total' => (float) ($pendingConfirmation['total'] ?? 0),
                'fulfillment_type' => $pendingConfirmation['fulfillment_type'] ?? null,
                'payment_method' => $pendingConfirmation['payment_method'] ?? null,
                'delivery_address_source' => $pendingConfirmation['delivery_address_source'] ?? null,
            ];
        } else {
            $checkoutConfirmation = [
                'state' => 'none',
                'confirmation_required' => false,
            ];
        }

        return [
            'conversation_id' => (string) $conversation->id,
            'customer_id' => $customer ? (string) $customer->id : null,
            'customer_name' => $customer?->name ?? 'Customer',
            'customer_phone' => $customer?->phone ?? null,
            'persistent_saved_address' => $persistentSavedAddress,
            'grounded_active_address' => $groundedActiveAddress,
            'grounded_active_address_source' => $groundedActiveSource,
            'saved_delivery_address' => $persistentSavedAddress ?: $groundedActiveAddress,
            'saved_delivery_area' => $savedArea,
            'has_saved_delivery_address' => $hasSavedAddress,
            'active_cart' => $cartState,
            'cart' => $cartState,
            'latest_placed_order' => $orderState,
            'operating_status' => $operatingStatus,
            'capabilities' => $capabilities,
            'greeting_state' => [
                'already_greeted' => $alreadyGreeted,
            ],
            'pending_clarification' => $pendingClarification,
            'checkout_confirmation' => $checkoutConfirmation,
            'fulfillment_state' => [
                'enabled_types' => $enabledFulfillmentTypes,
                'saved_fulfillment' => $savedFulfillment,
            ],
        ];
    }
}
