<?php

namespace App\Domain\Restaurant\Services;

use App\Domain\AI\Services\DeliveryAddressGrounder;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Domain\AI\Services\ServerIssuedAuthorizationContext;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialOrderIntakeGuard;
use App\Domain\CommercialBilling\CommercialOrderRestrictedException;
use App\Domain\CommercialBilling\CommercialSourceNormalizer;
use App\Domain\CommercialBilling\Access\CommercialAccessPausedException;
use App\Domain\CommercialBilling\Payg\PaygChannelPolicy;
use App\Domain\CommercialBilling\Payg\PaygChannels;
use App\Domain\CommercialBilling\Payg\PaygPricingRefreshException;
use App\Domain\CommercialBilling\Wallet\WalletInsufficientFundsException;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\RestaurantOrderSequence;
use App\Services\BusinessOperatingHoursService;
use App\Services\BusinessPaymentMethodService;
use App\Services\BusinessProfileService;
use App\Services\DeliveryZoneService;
use App\Support\PhoneNormalizer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class RestaurantOrderService
{
    public function __construct(
        private readonly RestaurantCartService $cartService = new RestaurantCartService,
        private readonly BusinessPaymentMethodService $paymentMethodService = new BusinessPaymentMethodService,
        private readonly BusinessOperatingHoursService $operatingHoursService = new BusinessOperatingHoursService,
        private readonly BusinessProfileService $profileService = new BusinessProfileService,
        private readonly CommercialOrderIntakeGuard $intakeGuard = new CommercialOrderIntakeGuard,
        private readonly OrderConfirmationGuard $confirmationGuard = new OrderConfirmationGuard,
        private readonly DeliveryAddressGrounder $addressGrounder = new DeliveryAddressGrounder
    ) {}

    /**
     * Create an order atomically from the customer's canonical active cart.
     */
    public function createFromCart(
        string $businessId,
        string $conversationId,
        array $params = [],
        ?string $idempotencyKey = null,
        ?ServerIssuedAuthorizationContext $serverAuthContext = null
    ): array {
        // Remove caller-controlled trust authorization derived directly from order parameter arrays
        unset($params['trusted_programmatic_context'], $params['is_trusted'], $params['server_auth_context']);

        // Verify server authorization boundary
        $hasVerifiedSystemAuth = ($serverAuthContext !== null)
            && $serverAuthContext->verify($businessId, $conversationId, ServerIssuedAuthorizationContext::OP_SYSTEM_ORDER);
        $hasVerifiedAddressAuth = ($serverAuthContext !== null)
            && ($serverAuthContext->verify($businessId, $conversationId, ServerIssuedAuthorizationContext::OP_DELIVERY_PROVENANCE)
                || $serverAuthContext->verify($businessId, $conversationId, ServerIssuedAuthorizationContext::OP_SYSTEM_ORDER));

        // 1. Check Idempotency Key first
        if (! empty($idempotencyKey)) {
            $existingOrder = RestaurantOrder::where('business_id', $businessId)
                ->where('idempotency_key', $idempotencyKey)
                ->with(['items'])
                ->first();

            if ($existingOrder) {
                return $this->formatForAi($existingOrder, true);
            }
        }

        return DB::transaction(function () use ($businessId, $conversationId, $params, $idempotencyKey, $serverAuthContext, $hasVerifiedSystemAuth, $hasVerifiedAddressAuth) {
            $business = Business::with('hours')->lockForUpdate()->findOrFail($businessId);

            // Re-check idempotency key under locked transaction to avoid race conditions
            if (! empty($idempotencyKey)) {
                $existingOrder = RestaurantOrder::where('business_id', $businessId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->with(['items'])
                    ->first();

                if ($existingOrder) {
                    return $this->formatForAi($existingOrder, true);
                }
            }

            // Genuinely NEW order: assert commercial intake allowed
            $this->intakeGuard->assertIntakeAllowed($business, CommercialSourceNormalizer::WHATSAPP_AI);

            // 1. Operating Hours validation
            if (! $this->acceptsOrdersNow($business)) {
                throw new InvalidArgumentException('BUSINESS_CLOSED: The restaurant is currently closed and not accepting orders.');
            }

            // 2. Lock active cart for update
            $cart = Cart::where('business_id', $businessId)
                ->where('conversation_id', $conversationId)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if (! $cart) {
                throw new InvalidArgumentException('No active cart found for this conversation.');
            }

            $cart->loadMissing(['customer', 'business', 'conversation']);
            $conversation = $cart->conversation?->fresh() ?? $cart->conversation;

            // Determine if this is a WhatsApp AI order subject to Phase 1 Order Confirmation Guard
            $isWhatsAppAiOrder = ($conversation !== null) && ! $hasVerifiedSystemAuth;

            // Server-enforced Order Confirmation Guard Check for ALL WhatsApp AI orders
            if ($isWhatsAppAiOrder) {
                $this->confirmationGuard->assertAuthorizedForOrder($conversation, $cart, $params);
            }

            // 3. Resolve Fulfillment & Grounded Delivery Address
            $fulfillmentType = $params['fulfillment_type'] ?? 'delivery';
            if (! in_array($fulfillmentType, ['delivery', 'pickup', 'dine_in'], true)) {
                throw new InvalidArgumentException("INVALID_FULFILLMENT_TYPE: Fulfillment type must be one of 'delivery', 'pickup', 'dine_in'.");
            }

            $this->assertFulfillmentChannelEnabled($business, $fulfillmentType);

            $deliveryAddress = null;
            $deliveryArea = null;

            if ($fulfillmentType === 'delivery') {
                $deliveryAddress = $params['delivery_address'] ?? null;
                $addressSource = $params['delivery_address_source'] ?? null;

                if (empty($deliveryAddress)) {
                    throw new InvalidArgumentException('DELIVERY_ADDRESS_REQUIRED: A valid delivery address is required for delivery orders.');
                }

                if (empty($addressSource)) {
                    $pending = $conversation?->metadata['pending_order_confirmation'] ?? null;
                    if ($hasVerifiedAddressAuth) {
                        $addressSource = DeliveryAddressGrounder::SOURCE_TRUSTED_PROGRAMMATIC;
                    } elseif (is_array($pending) && ! empty($pending['delivery_address_source'])) {
                        $addressSource = $pending['delivery_address_source'];
                    } elseif (is_array($conversation?->metadata['delivery_address_state'] ?? null) && ! empty($conversation->metadata['delivery_address_state']['source'])) {
                        $addressSource = $conversation->metadata['delivery_address_state']['source'];
                    } elseif (! empty($params['incoming_text']) && $conversation) {
                        $grounding = app(DeliveryAddressGrounder::class)->ground($conversation, $cart->customer, $deliveryAddress, $params['incoming_text'], null, $cart);
                        if ($grounding['grounded']) {
                            $addressSource = $grounding['source'];
                        }
                    }
                }

                $allowedSources = [
                    DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                    DeliveryAddressGrounder::SOURCE_WORKFLOW_PRESERVED,
                    DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED,
                ];

                if ($hasVerifiedAddressAuth) {
                    $allowedSources[] = DeliveryAddressGrounder::SOURCE_TRUSTED_PROGRAMMATIC;
                }

                if (empty($addressSource) || ! in_array($addressSource, $allowedSources, true)) {
                    throw new InvalidArgumentException('DELIVERY_ADDRESS_PROVENANCE_REQUIRED: A valid non-null delivery address source is required for WhatsApp AI delivery orders.');
                }

                if ($isWhatsAppAiOrder) {
                    $workflowAddressState = $conversation->metadata['delivery_address_state'] ?? null;
                    $storedAddress = is_array($workflowAddressState) ? ($workflowAddressState['address'] ?? null) : null;
                    $sourceMessageId = is_array($workflowAddressState) ? ($workflowAddressState['source_message_id'] ?? null) : null;

                    if ($addressSource === DeliveryAddressGrounder::SOURCE_WORKFLOW_PRESERVED && (empty($storedAddress) || $storedAddress !== $deliveryAddress)) {
                        throw new InvalidArgumentException('DELIVERY_ADDRESS_PROVENANCE_MISMATCH: Delivery address does not match stored grounded evidence.');
                    }

                    // Require authoritative stored evidence for all delivery provenance types
                    $isProven = $this->addressGrounder->verifyProvenanceEvidence(
                        $conversation,
                        $cart,
                        $cart->customer,
                        $deliveryAddress,
                        $addressSource,
                        $sourceMessageId,
                        $serverAuthContext,
                        $params['incoming_text'] ?? null
                    );

                    if (! $isProven) {
                        throw new InvalidArgumentException('DELIVERY_ADDRESS_PROVENANCE_REQUIRED: Delivery address evidence could not be verified for WhatsApp AI delivery order.');
                    }
                }

                $deliveryArea = $params['area']
                    ?? ($conversation?->metadata['area'] ?? null)
                    ?? $cart->customer?->delivery_area;
            } else {
                $deliveryAddress = 'Pickup / Counter';
                $deliveryArea = 'Pickup / Counter';
            }

            if (! empty($params['delivery_address']) && $cart->customer && $fulfillmentType === 'delivery') {
                $cart->customer->update([
                    'delivery_address' => $params['delivery_address'],
                    'delivery_area' => $params['area'] ?? $cart->customer->delivery_area,
                ]);
            }

            if ($fulfillmentType === 'delivery') {
                $this->cartService->recalculateTotals($cart, $deliveryAddress ?: $deliveryArea);
                $cart->refresh();
            }
            $cart->loadMissing(['items.menuItem', 'items.deal']);

            if ($cart->items->isEmpty()) {
                throw new InvalidArgumentException('Cannot create an order with an empty cart.');
            }

            // 4. Validate Minimum Order Amount & Delivery Pricing under lock
            $deliveryQuote = (new DeliveryZoneService)->quote($business, $deliveryAddress ?: $deliveryArea);
            if ($fulfillmentType === 'delivery') {
                if ($deliveryQuote['fee'] === null && ($deliveryQuote['status'] ?? '') === 'not_configured') {
                    throw new InvalidArgumentException('DELIVERY_NOT_CONFIGURED: Delivery pricing is not configured for this business.');
                }
                if (isset($deliveryQuote['is_eligible']) && $deliveryQuote['is_eligible'] === false) {
                    $reason = $deliveryQuote['reason'] ?? 'Delivery is not supported in the requested area.';
                    throw new InvalidArgumentException("DELIVERY_AREA_UNSUPPORTED: {$reason}");
                }
                if ($deliveryQuote['fee'] === null) {
                    throw new InvalidArgumentException('DELIVERY_NOT_CONFIGURED: Delivery pricing is not configured for this business.');
                }
                if (! empty($deliveryQuote['matched_zone_name'])) {
                    $deliveryArea = $deliveryQuote['matched_zone_name'];
                }
                if ($cart->customer && $deliveryArea) {
                    $cart->customer->update([
                        'delivery_area' => $deliveryArea,
                    ]);
                }
                if ($deliveryQuote['min_order'] !== null && (float) $cart->subtotal < (float) $deliveryQuote['min_order']) {
                    $required = (float) $deliveryQuote['min_order'];
                    $current = (float) $cart->subtotal;
                    $diff = $required - $current;
                    $zoneName = $deliveryQuote['matched_zone_name'] ?? 'delivery zone';
                    throw new InvalidArgumentException("ZONE_MINIMUM_ORDER_NOT_MET: Minimum order amount of PKR {$required} required for {$zoneName}. Current subtotal is PKR {$current} (PKR {$diff} short).");
                }
            } else {
                $deliveryArea = 'Pickup / Counter';
            }

            // Server-enforced Order Confirmation Guard Check under lock (after canonical monetary recalculation)
            if ($isWhatsAppAiOrder) {
                $conversation = $cart->conversation->fresh() ?? $cart->conversation;
                $this->confirmationGuard->assertAuthorizedForOrder($conversation, $cart, $params);
            }

            $profile = $this->profileService->resolve($business);
            if ($profile['min_order'] !== null && (float) $cart->subtotal < (float) $profile['min_order']) {
                $required = (float) $profile['min_order'];
                $current = (float) $cart->subtotal;
                $diff = $required - $current;
                throw new InvalidArgumentException("MINIMUM_ORDER_NOT_MET: Minimum order amount of PKR {$required} not met. Current subtotal is PKR {$current} (PKR {$diff} short).");
            }

            // 5. Validate item availability
            foreach ($cart->items as $cartItem) {
                if ($cartItem->menu_deal_id) {
                    if (! $cartItem->deal || ! $cartItem->deal->is_available) {
                        throw new InvalidArgumentException("Deal '{$cartItem->item_name_snapshot}' is no longer available.");
                    }
                } else {
                    if (! $cartItem->menuItem || ! $cartItem->menuItem->is_available) {
                        throw new InvalidArgumentException("Item '{$cartItem->item_name_snapshot}' is no longer available.");
                    }
                }
            }

            // 6. Generate Order Number
            $orderNumber = $this->generateOrderNumber($businessId);

            // 7. Validate payment method
            $rawMethod = $params['payment_method'] ?? null;
            $paymentValidation = $this->paymentMethodService->validateForOrder($business, $rawMethod);
            $paymentMethod = $paymentValidation['method'];
            $receiptRequired = $paymentValidation['requires_receipt'];

            $isManualOnline = in_array($paymentMethod, ['jazzcash', 'easypaisa', 'bank_transfer'], true);
            $isAwaitingReceipt = $isManualOnline && $receiptRequired;

            $orderStatus = 'new';
            $paymentStatus = $isAwaitingReceipt ? 'awaiting_receipt' : 'pending';

            $deliveryFee = $fulfillmentType === 'pickup' ? 0.00 : (float) $cart->delivery_fee;
            $orderTotal = $fulfillmentType === 'pickup'
                ? max(0.00, round((float) $cart->subtotal - (float) $cart->discount, 2))
                : (float) $cart->total;

            $isTestOrder = ! empty($cart->conversation?->isTest()) || ! empty($cart->customer?->is_test);

            try {
                // Create Restaurant Order
                $order = RestaurantOrder::create([
                    'business_id' => $businessId,
                    // The commercial model in force now, pinned for the life of the order (read under the business lock held here).
                    'commercial_model' => app(\App\Domain\CommercialBilling\BillingModeService::class)->modelOrNull((string) $businessId),
                    'order_number' => $orderNumber,
                    'customer_id' => $cart->customer_id,
                    'conversation_id' => $conversationId,
                    'status' => $orderStatus,
                    'fulfillment_type' => $fulfillmentType,
                    'delivery_address' => $deliveryAddress,
                    'area' => $deliveryArea,
                    'subtotal' => $cart->subtotal,
                    'delivery_fee' => $deliveryFee,
                    'discount' => $cart->discount,
                    'total' => $orderTotal,
                    'payment_method' => $paymentMethod,
                    'payment_status' => $paymentStatus,
                    'source' => 'whatsapp_ai',
                    'is_test' => $isTestOrder,
                    'idempotency_key' => $idempotencyKey,
                    'notes' => $params['notes'] ?? null,
                    'placed_at' => now(),
                ]);
            } catch (QueryException $e) {
                if (! empty($idempotencyKey)) {
                    $existingOrder = RestaurantOrder::where('business_id', $businessId)
                        ->where('idempotency_key', $idempotencyKey)
                        ->with(['items'])
                        ->first();
                    if ($existingOrder) {
                        return $this->formatForAi($existingOrder, true);
                    }
                }
                throw $e;
            }

            // 8. Snapshot Cart Items
            foreach ($cart->items as $cartItem) {
                $order->items()->create([
                    'menu_item_id' => $cartItem->menu_item_id,
                    'menu_deal_id' => $cartItem->menu_deal_id,
                    'item_name_snapshot' => $cartItem->item_name_snapshot,
                    'unit_price' => $cartItem->unit_price,
                    'list_price' => $cartItem->menu_deal_id ? DealListPrice::unit($cartItem->deal, (float) $cartItem->unit_price) : null,
                    'quantity' => $cartItem->quantity,
                    'variant_name_snapshot' => $cartItem->variant_name_snapshot,
                    'variant_price_adjustment' => $cartItem->variant_price_adjustment,
                    'add_ons_snapshot' => $cartItem->add_ons_snapshot,
                    'deal_snapshot' => $cartItem->deal_snapshot,
                    'special_instructions' => $cartItem->special_instructions,
                    'line_total' => $cartItem->line_total,
                ]);
            }

            // 8b. A prepaid restaurant's commission is held now, in this same transaction: if the wallet cannot hold it, the
            // order, its items and the cart change are all undone and the customer is told ordering is unavailable.
            $this->holdWalletCommission($order, $isTestOrder);

            // 9. Convert active Cart & Consume Confirmation Guard State
            $cart->update(['status' => 'converted']);
            if ($cart->conversation) {
                $this->confirmationGuard->clear($cart->conversation);
            }

            // 10. Recalculate Customer Metrics
            if ($order->customer_id) {
                CustomerMetricsService::recalculate($order->customer_id);
            }

            return $this->formatForAi($order->fresh(['items', 'customer']), false);
        });
    }

    /**
     * Holds the order's commission for a prepaid restaurant (genuine, non-test WhatsApp AI orders only; weekly restaurants and
     * every other order are untouched). The hold is a real atomic reservation, never a balance check. A shortfall or a pricing
     * problem becomes the existing, customer-safe "ordering temporarily unavailable" error with no financial detail.
     */
    private function holdWalletCommission(RestaurantOrder $order, bool $isTestOrder): void
    {
        if ($isTestOrder || ! app(BillingModeService::class)->isPrepaid((string) $order->business_id)) {
            return;
        }

        try {
            app(WalletOrderLifecycle::class)->reserveForOrder($order->load('items'));
        } catch (WalletInsufficientFundsException|PaygPricingRefreshException $exception) {
            Log::warning('Prepaid order refused: its commission could not be held.', [
                'business_id' => $order->business_id, 'reason' => $exception instanceof WalletInsufficientFundsException ? 'wallet_insufficient_funds' : 'pricing_refresh_failed',
            ]);

            throw new CommercialOrderRestrictedException;
        }
    }

    /**
     * Holds the commission of a public web or dine-in order, in the order's own transaction, when the SuperAdmin charges that
     * channel for this restaurant (PaygChannelPolicy). A free channel, a weekly restaurant and a manual order are untouched: they
     * are never gated by the wallet. When the wallet cannot cover the order (or the pricing cannot be read) the order is refused
     * with the existing "online ordering is paused" error, which says nothing about money, and the caller's transaction undoes the
     * order, its items and everything created with them, so no hold is left behind.
     *
     * @throws CommercialAccessPausedException
     */
    public function holdCommissionForPublicOrder(RestaurantOrder $order): void
    {
        $channel = PaygChannels::forOrder($order);
        if ($channel === null || ! app(BillingModeService::class)->isPrepaid((string) $order->business_id)
            || ! app(PaygChannelPolicy::class)->isCharged((string) $order->business_id, $channel)) {
            return;
        }

        try {
            app(WalletOrderLifecycle::class)->reserveForOrder($order->load('items'));
        } catch (WalletInsufficientFundsException|PaygPricingRefreshException $exception) {
            Log::warning('Public order refused: its commission could not be held.', [
                'business_id' => $order->business_id, 'channel' => $channel, 'reason' => $exception instanceof WalletInsufficientFundsException ? 'wallet_insufficient_funds' : 'pricing_refresh_failed',
            ]);

            throw new CommercialAccessPausedException($channel);
        }
    }

    /**
     * Create an order directly from the Dashboard (Manual Order).
     */
    public function createManualOrder(string $businessId, array $data, ?OrderAuthorizationContext $authContext = null): RestaurantOrder
    {
        $idempotencyKey = $data['idempotency_key'] ?? null;

        return DB::transaction(function () use ($businessId, $data, $idempotencyKey, $authContext) {
            $business = Business::where('id', $businessId)->lockForUpdate()->firstOrFail();

            if (! empty($idempotencyKey)) {
                $existingOrder = RestaurantOrder::where('business_id', $businessId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->with(['items'])
                    ->first();

                if ($existingOrder) {
                    return $existingOrder;
                }
            }

            // A monthly subscription that is expired or cancelled takes no NEW manual orders (spec §10.3); accepted orders are untouched.
            if (app(\App\Domain\CommercialBilling\Access\BusinessAccessPolicy::class)->monthlyNewOrdersStopped($business)) {
                throw new \App\Domain\CommercialBilling\Subscriptions\SubscriptionException('SUBSCRIPTION_INACTIVE', 'The subscription is not active, so new orders cannot be created. Existing orders can still be completed.', 403);
            }

            $context = $authContext ?? OrderAuthorizationContext::unauthorized();

            // 1. Operating Hours Check
            $hours = $this->operatingHoursService->resolve($business);
            $acceptsWhenClosed = ! empty($business->metadata['accept_orders_when_closed']);
            $overrideRequested = ! empty($data['override_operating_hours']);

            if (! $hours['is_open'] && ! $acceptsWhenClosed) {
                if (! $overrideRequested) {
                    throw new InvalidArgumentException('BUSINESS_CLOSED: The restaurant is currently closed. Privileged operator authorization required to override.');
                }
                if (! $context->canOverrideOperatingHours) {
                    throw new InvalidArgumentException('UNAUTHORIZED_OVERRIDE: You are not authorized to override operating hours.');
                }
            }

            // 2. Validate Customer
            $customerId = $data['customer_id'] ?? null;
            $customerPhone = $data['customer_phone'] ?? null;

            if (empty($customerId) && empty($customerPhone)) {
                throw new InvalidArgumentException('CUSTOMER_REQUIRED: A valid customer_id or customer_phone is required.');
            }

            if ($customerId) {
                $customer = Customer::where('business_id', $businessId)->find($customerId);
                if (! $customer) {
                    throw new InvalidArgumentException('INVALID_CUSTOMER: The specified customer does not belong to this business.');
                }
            } elseif ($customerPhone) {
                $normalizedPhone = PhoneNormalizer::normalize($customerPhone) ?? $customerPhone;
                $customer = Customer::firstOrCreate(
                    [
                        'business_id' => $businessId,
                        'phone' => $normalizedPhone,
                    ],
                    [
                        'name' => $data['customer_name'] ?? 'Manual Order Customer',
                        'delivery_address' => $data['delivery_address'] ?? null,
                        'delivery_area' => $data['area'] ?? null,
                    ]
                );
                $customerId = $customer->id;
            }

            // 3. Resolve Items
            $itemsInput = $data['items'] ?? [];
            if (empty($itemsInput) || ! is_array($itemsInput)) {
                throw new InvalidArgumentException('Order must contain at least one item.');
            }

            $orderItemsData = [];
            $subtotal = 0.00;

            foreach ($itemsInput as $itemInput) {
                $menuItemId = $itemInput['menu_item_id'] ?? null;
                $dealId = $itemInput['menu_deal_id'] ?? null;
                $quantity = max(1, (int) ($itemInput['quantity'] ?? 1));

                if ($menuItemId) {
                    $menuItem = MenuItem::where('business_id', $businessId)->with(['variants', 'addOns'])->findOrFail($menuItemId);

                    $variantName = null;
                    $variantAdjustment = 0.00;
                    $unitPrice = (float) $menuItem->price;

                    if (! empty($itemInput['variant_id'])) {
                        $variant = $menuItem->variants->firstWhere('id', $itemInput['variant_id']);
                        if ($variant) {
                            $variantName = $variant->name;
                            $variantAdjustment = (float) ($variant->price_override ?? 0);
                            $unitPrice = (float) ($variant->price_override ?? $menuItem->price);
                        }
                    }

                    $addOnsSnapshot = [];
                    $addOnsTotal = 0.00;
                    if (! empty($itemInput['add_on_ids']) && is_array($itemInput['add_on_ids'])) {
                        foreach ($itemInput['add_on_ids'] as $addOnId) {
                            $addOn = $menuItem->addOns->firstWhere('id', $addOnId);
                            if ($addOn) {
                                $addOnsSnapshot[] = [
                                    'id' => $addOn->id,
                                    'name' => $addOn->name,
                                    'price' => (float) $addOn->price,
                                ];
                                $addOnsTotal += (float) $addOn->price;
                            }
                        }
                    }

                    $lineTotal = ($unitPrice + $addOnsTotal) * $quantity;
                    $subtotal += $lineTotal;

                    $orderItemsData[] = [
                        'menu_item_id' => $menuItem->id,
                        'menu_deal_id' => null,
                        'item_name_snapshot' => $menuItem->name,
                        'unit_price' => $unitPrice,
                        'quantity' => $quantity,
                        'variant_name_snapshot' => $variantName,
                        'variant_price_adjustment' => $variantAdjustment,
                        'add_ons_snapshot' => ! empty($addOnsSnapshot) ? $addOnsSnapshot : null,
                        'special_instructions' => $itemInput['special_instructions'] ?? null,
                        'line_total' => $lineTotal,
                    ];
                } elseif ($dealId) {
                    $deal = MenuDeal::where('business_id', $businessId)->findOrFail($dealId);
                    $unitPrice = (float) $deal->price;
                    $lineTotal = $unitPrice * $quantity;
                    $subtotal += $lineTotal;

                    $orderItemsData[] = [
                        'menu_item_id' => null,
                        'menu_deal_id' => $deal->id,
                        'item_name_snapshot' => $deal->name,
                        'unit_price' => $unitPrice,
                        'list_price' => DealListPrice::unit($deal, $unitPrice),
                        'quantity' => $quantity,
                        'variant_name_snapshot' => null,
                        'variant_price_adjustment' => 0.00,
                        'add_ons_snapshot' => null,
                        'special_instructions' => $itemInput['special_instructions'] ?? null,
                        'line_total' => $lineTotal,
                    ];
                }
            }

            if (empty($orderItemsData)) {
                throw new InvalidArgumentException('Order must contain at least one item.');
            }

            // 4. Resolve Delivery Location
            $fulfillmentType = $data['fulfillment_type'] ?? 'delivery';
            if (! in_array($fulfillmentType, ['delivery', 'pickup', 'dine_in'], true)) {
                throw new InvalidArgumentException("INVALID_FULFILLMENT_TYPE: Fulfillment type must be one of 'delivery', 'pickup', 'dine_in'.");
            }
            $this->assertFulfillmentChannelEnabled($business, $fulfillmentType);
            $deliveryAddress = $data['delivery_address'] ?? null;
            $deliveryArea = $data['area'] ?? null;

            if ($fulfillmentType === 'delivery' && empty($deliveryAddress) && empty($deliveryArea)) {
                throw new InvalidArgumentException('DELIVERY_ADDRESS_REQUIRED: A valid delivery address or area is required for delivery orders.');
            }

            $deliveryFee = 0.00;
            if ($fulfillmentType === 'delivery') {
                $deliveryQuote = (new DeliveryZoneService)->quote($business, $deliveryAddress ?: $deliveryArea);
                if ($deliveryQuote['fee'] === null && ($deliveryQuote['status'] ?? '') === 'not_configured') {
                    throw new InvalidArgumentException('DELIVERY_NOT_CONFIGURED: Delivery pricing is not configured for this business.');
                }
                if (isset($deliveryQuote['is_eligible']) && $deliveryQuote['is_eligible'] === false) {
                    $reason = $deliveryQuote['reason'] ?? 'Delivery is not supported in the requested area.';
                    throw new InvalidArgumentException("DELIVERY_AREA_UNSUPPORTED: {$reason}");
                }
                if ($deliveryQuote['fee'] === null) {
                    throw new InvalidArgumentException('DELIVERY_NOT_CONFIGURED: Delivery pricing is not configured for this business.');
                }
                $deliveryFee = (float) $deliveryQuote['fee'];
                if (! empty($deliveryQuote['matched_zone_name'])) {
                    $deliveryArea = $deliveryQuote['matched_zone_name'];
                }

                if ($deliveryQuote['min_order'] !== null && $subtotal < (float) $deliveryQuote['min_order']) {
                    $required = (float) $deliveryQuote['min_order'];
                    $diff = $required - $subtotal;
                    $zoneName = $deliveryQuote['matched_zone_name'] ?? 'delivery zone';
                    throw new InvalidArgumentException("ZONE_MINIMUM_ORDER_NOT_MET: Minimum order amount of PKR {$required} required for {$zoneName}. Current subtotal is PKR {$subtotal} (PKR {$diff} short).");
                }
            } else {
                $deliveryArea = 'Pickup / Counter';
            }

            // 5. Authorized Discount Check
            $discount = 0.00;
            $discountAuditNote = null;
            $authorizedDiscount = $data['authorized_discount'] ?? null;
            if (! empty($authorizedDiscount) && is_array($authorizedDiscount)) {
                $discountAmount = isset($authorizedDiscount['amount']) ? (float) $authorizedDiscount['amount'] : 0.00;
                $discountReason = trim((string) ($authorizedDiscount['reason'] ?? ''));

                if ($discountAmount > 0) {
                    if (! $context->canApplyManualDiscount) {
                        throw new InvalidArgumentException('UNAUTHORIZED_DISCOUNT: You are not authorized to apply manual discounts.');
                    }
                    if (empty($discountReason)) {
                        throw new InvalidArgumentException('DISCOUNT_REASON_REQUIRED: A valid reason is required when applying an authorized discount.');
                    }

                    $discount = min($discountAmount, $subtotal + $deliveryFee);
                    $timestamp = now()->toISOString();
                    $actorLabel = $context->actorEmail ?? $context->actorId ?? 'unknown';
                    $roleLabel = $context->actorRole ?? 'unknown';
                    $discountAuditNote = "Authorized discount of PKR {$discount} applied by [{$roleLabel}] {$actorLabel} at {$timestamp}. Reason: {$discountReason}";
                }
            }

            $total = max(0.00, $subtotal + $deliveryFee - $discount);

            // 6. Validate payment method
            $rawMethod = $data['payment_method'] ?? null;
            $paymentValidation = $this->paymentMethodService->validateForOrder($business, $rawMethod);
            $paymentMethod = $paymentValidation['method'];
            $receiptRequired = $paymentValidation['requires_receipt'];

            $orderNumber = $this->generateOrderNumber($businessId);

            $notes = $data['notes'] ?? null;
            if ($overrideRequested && $context->canOverrideOperatingHours) {
                $timestamp = now()->toISOString();
                $actorLabel = $context->actorEmail ?? $context->actorId ?? 'unknown';
                $roleLabel = $context->actorRole ?? 'unknown';
                $overrideNote = "Operating hours overridden by [{$roleLabel}] {$actorLabel} at {$timestamp}.";
                $notes = trim(($notes ? $notes."\n" : '').$overrideNote);
            }
            if ($discountAuditNote) {
                $notes = trim(($notes ? $notes."\n" : '').$discountAuditNote);
            }

            $isTestOrder = ! empty($customer?->is_test);

            try {
                $order = RestaurantOrder::create([
                    'business_id' => $businessId,
                    // The commercial model in force now, pinned for the life of the order (read under the business lock held here).
                    'commercial_model' => app(\App\Domain\CommercialBilling\BillingModeService::class)->modelOrNull((string) $businessId),
                    'order_number' => $orderNumber,
                    'idempotency_key' => $idempotencyKey,
                    'customer_id' => $customerId,
                    'status' => 'new',
                    'fulfillment_type' => $fulfillmentType,
                    'delivery_address' => $deliveryAddress,
                    'area' => $deliveryArea,
                    'subtotal' => $subtotal,
                    'delivery_fee' => $deliveryFee,
                    'discount' => $discount,
                    'total' => $total,
                    'payment_method' => $paymentMethod,
                    'payment_status' => $receiptRequired ? 'awaiting_receipt' : 'pending',
                    'source' => 'dashboard',
                    'is_test' => $isTestOrder,
                    'notes' => $notes,
                    'placed_at' => now(),
                ]);
            } catch (QueryException $e) {
                if (! empty($idempotencyKey) && (str_contains($e->getMessage(), 'UNIQUE') || str_contains($e->getMessage(), 'Duplicate') || $e->getCode() == 23000)) {
                    $existing = RestaurantOrder::where('business_id', $businessId)
                        ->where('idempotency_key', $idempotencyKey)
                        ->with(['items'])
                        ->first();
                    if ($existing) {
                        return $existing;
                    }
                }
                throw $e;
            }

            foreach ($orderItemsData as $itemData) {
                $order->items()->create($itemData);
            }

            if ($order->customer_id) {
                CustomerMetricsService::recalculate($order->customer_id);
            }

            return $order;
        });
    }

    /**
     * Generate an atomic human-readable Order Number (e.g. OP-0019).
     */
    public function generateOrderNumber(string $businessId): string
    {
        Business::whereKey($businessId)->lockForUpdate()->firstOrFail();

        $sequence = RestaurantOrderSequence::where('business_id', $businessId)
            ->lockForUpdate()
            ->first();

        if (! $sequence) {
            $nextNumber = $this->nextNumberFromExistingOrders($businessId);
            $sequence = RestaurantOrderSequence::create([
                'business_id' => $businessId,
                'next_number' => $nextNumber + 1,
            ]);
        } else {
            $nextNumber = (int) $sequence->next_number;
            $sequence->update(['next_number' => $nextNumber + 1]);
        }

        return 'OP-'.str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
    }

    private function nextNumberFromExistingOrders(string $businessId): int
    {
        $nextNumber = 1;

        foreach (RestaurantOrder::where('business_id', $businessId)->pluck('order_number') as $orderNumber) {
            if (preg_match('/^OP-(\d+)$/', (string) $orderNumber, $matches)) {
                $nextNumber = max($nextNumber, ((int) $matches[1]) + 1);
            }
        }

        return $nextNumber;
    }

    /**
     * Format order into clean structure for AI reply.
     */
    public function formatForAi(RestaurantOrder $order, bool $isDuplicate = false): array
    {
        $order->loadMissing(['items', 'business']);

        $items = $order->items->map(function (RestaurantOrderItem $item) {
            $dealDetails = ! empty($item->deal_snapshot) ? [
                'deal_id' => $item->deal_snapshot['deal_id'] ?? $item->menu_deal_id,
                'deal_name' => $item->deal_snapshot['deal_name'] ?? $item->item_name_snapshot,
                'included_items' => $item->deal_snapshot['included_items'] ?? null,
                'selections' => $item->deal_snapshot['selections'] ?? null,
            ] : null;

            return [
                'name' => $item->item_name_snapshot,
                'variant' => $item->variant_name_snapshot,
                'is_deal' => ! empty($item->menu_deal_id),
                'deal_details' => $dealDetails,
                'quantity' => (int) $item->quantity,
                'line_total' => (float) $item->line_total,
            ];
        })->values()->all();

        return [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'payment_method' => $order->payment_method,
            'payment_status' => $order->payment_status,
            'delivery_address' => $order->delivery_address,
            'delivery_area' => $order->area,
            // Method policy (receipts are always needed for digital payments) vs. whether one is outstanding now.
            'requires_receipt' => BusinessPaymentMethodService::requiresReceipt($order->payment_method),
            'receipt_status' => BusinessPaymentMethodService::receiptState($order),
            'fulfillment_type' => $order->fulfillment_type,
            'currency' => $order->business?->currency ?? 'PKR',
            'items_count' => count($items),
            'items' => $items,
            'subtotal' => (float) $order->subtotal,
            'delivery_fee' => (float) $order->delivery_fee,
            'total' => (float) $order->total,
            'placed_at' => $order->placed_at?->toIso8601String(),
            'is_replay' => $isDuplicate,
            'instructions' => $this->paymentInstructionForAi($order),
        ];
    }

    /** What the bot should say about payment for this order, from its actual payment and lifecycle state. */
    private function paymentInstructionForAi(RestaurantOrder $order): string
    {
        $number = $order->order_number;
        $method = $order->payment_method;
        $noReceipt = 'Do NOT ask for a payment receipt or screenshot.';

        return match (BusinessPaymentMethodService::receiptState($order)) {
            BusinessPaymentMethodService::RECEIPT_REQUIRED => "Order {$number} has been placed in pending state. Payment method is {$method}. Provide account details to customer and instruct: 'Payment ke baad receipt/screenshot bhej dein. Payment verify hone ke baad order confirm hoga.' Do NOT say the order is confirmed.",
            BusinessPaymentMethodService::RECEIPT_RESUBMIT => "Order {$number}: the payment receipt was rejected by the restaurant. Ask the customer to send a clear replacement receipt/screenshot for the {$method} payment. Do NOT say the payment is verified.",
            BusinessPaymentMethodService::RECEIPT_SUBMITTED => "Order {$number}: the payment receipt has already been received and the restaurant is verifying it. {$noReceipt} Do NOT say the payment is verified.",
            BusinessPaymentMethodService::RECEIPT_VERIFIED => "Order {$number}: the {$method} payment has already been verified. {$noReceipt}",
            BusinessPaymentMethodService::RECEIPT_ORDER_CLOSED => "Order {$number} is {$order->status}. {$noReceipt}",
            BusinessPaymentMethodService::RECEIPT_UNRESOLVED => "Order {$number}: payment status is {$order->payment_status}. {$noReceipt} Do NOT say the payment is verified; the restaurant team will follow up.",
            default => ! RestaurantOrderStateMachine::isActive((string) $order->status)
                ? "Order {$number} is {$order->status}. {$noReceipt}"
                : (BusinessPaymentMethodService::isCash($method)
                    ? "Order {$number} has been placed with Cash on Delivery. Total bill is {$order->total} PKR. State that order has been received."
                    : "Order {$number} has been placed. Payment method is {$method}. {$noReceipt} Do NOT describe it as cash on delivery."),
        };
    }

    /**
     * Whether a new customer order can be placed right now: open, or set to accept orders while
     * closed. Unknown or invalid hours count as closed, as they always have for createFromCart().
     */
    public function acceptsOrdersNow(Business $business): bool
    {
        return ! empty($this->operatingHoursService->resolve($business)['is_open'])
            || ! empty(($business->metadata ?? [])['accept_orders_when_closed']);
    }

    private function assertFulfillmentChannelEnabled(Business $business, string $fulfillmentType): void
    {
        $metadata = $business->metadata ?? [];

        if ($fulfillmentType === 'delivery') {
            $enabled = array_key_exists('delivery_enabled', $metadata) ? (bool) $metadata['delivery_enabled'] : true;
            if (! $enabled) {
                throw new InvalidArgumentException('FULFILLMENT_CHANNEL_DISABLED: Delivery is currently disabled for this restaurant.');
            }
        } elseif (in_array($fulfillmentType, ['pickup', 'takeaway'], true)) {
            $enabled = array_key_exists('takeaway_enabled', $metadata)
                ? (bool) $metadata['takeaway_enabled']
                : (array_key_exists('pickup_enabled', $metadata) ? (bool) $metadata['pickup_enabled'] : true);
            if (! $enabled) {
                throw new InvalidArgumentException('FULFILLMENT_CHANNEL_DISABLED: Takeaway is currently disabled for this restaurant.');
            }
        } elseif ($fulfillmentType === 'dine_in') {
            $enabled = array_key_exists('dine_in_enabled', $metadata) ? (bool) $metadata['dine_in_enabled'] : true;
            if (! $enabled) {
                throw new InvalidArgumentException('FULFILLMENT_CHANNEL_DISABLED: Dine-in is currently disabled for this restaurant.');
            }
        }
    }
}
