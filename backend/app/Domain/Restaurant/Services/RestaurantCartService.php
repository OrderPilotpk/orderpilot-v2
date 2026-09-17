<?php

namespace App\Domain\Restaurant\Services;

use App\Domain\Restaurant\Exceptions\DealClarificationException;
use App\Models\Business;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Conversation;
use App\Models\MenuDeal;
use App\Models\MenuDealItem;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use Illuminate\Support\Facades\DB;

class RestaurantCartService
{
    /**
     * Retrieve or initialize an active cart for the conversation.
     */
    public function getOrCreateCart(string $businessId, string $conversationId): Cart
    {
        $cart = Cart::where('business_id', $businessId)
            ->where('conversation_id', $conversationId)
            ->where('status', 'active')
            ->first();

        if ($cart) {
            return $this->recalculateTotals($cart);
        }

        $conversation = Conversation::where('business_id', $businessId)
            ->with('customer')
            ->findOrFail($conversationId);

        $cart = Cart::create([
            'business_id' => $businessId,
            'conversation_id' => $conversationId,
            'customer_id' => $conversation->customer_id,
            'cart_type' => 'restaurant',
            'status' => 'active',
            'subtotal' => 0.00,
            'delivery_fee' => 0.00,
            'discount' => 0.00,
            'total' => 0.00,
            'version' => 1,
        ]);

        return $this->recalculateTotals($cart);
    }

    /**
     * Clear / cancel active cart deterministically for a conversation.
     */
    public function resetCart(string $businessId, string $conversationId): bool
    {
        $activeCarts = Cart::where('business_id', $businessId)
            ->where('conversation_id', $conversationId)
            ->where('status', 'active')
            ->with('items')
            ->get();

        foreach ($activeCarts as $cart) {
            $cart->items()->delete();
            $cart->update([
                'status' => 'cancelled',
                'subtotal' => 0.00,
                'delivery_fee' => 0.00,
                'discount' => 0.00,
                'total' => 0.00,
                'version' => $cart->version + 1,
            ]);
        }

        return true;
    }

    /**
     * Add an item to the cart with strict canonical DB validation and price computation.
     */
    public function addItem(
        Cart $cart,
        string $menuItemId,
        int $quantity = 1,
        ?string $variantId = null,
        array $addOnIds = [],
        ?string $instructions = null
    ): Cart {
        if ($quantity < 1) {
            throw new \InvalidArgumentException('Quantity must be at least 1.');
        }

        /** @var MenuItem $menuItem */
        $menuItem = MenuItem::where('business_id', $cart->business_id)
            ->with(['variants', 'addOns'])
            ->find($menuItemId);

        if (!$menuItem) {
            throw new \InvalidArgumentException("Menu item not found in this restaurant.");
        }

        if (!$menuItem->is_available) {
            throw new \InvalidArgumentException("Menu item '{$menuItem->name}' is currently unavailable.");
        }

        // Variant resolution
        $variantName = null;
        $variantAdjustment = 0.00;
        $unitPrice = (float) $menuItem->price;

        if (!empty($variantId)) {
            $variant = $menuItem->variants->firstWhere('id', $variantId)
                ?? $menuItem->variants->first(fn($v) => mb_strtolower($v->name) === mb_strtolower($variantId));

            if (!$variant) {
                throw new \InvalidArgumentException("Invalid variant specified for '{$menuItem->name}'.");
            }
            $variantId = (string) $variant->id;
            $variantName = $variant->name;
            $effectivePrice = $variant->price_override !== null ? (float) $variant->price_override : $unitPrice;
            $variantAdjustment = $effectivePrice - $unitPrice;
            $unitPrice = $effectivePrice;
        }

        // Add-ons resolution
        $addOnsSnapshot = [];
        $addOnsSum = 0.00;
        if (!empty($addOnIds)) {
            $resolvedAddOnIds = [];
            $validAddOns = $menuItem->addOns->filter(function ($a) use ($addOnIds) {
                return in_array((string)$a->id, array_map('strval', $addOnIds), true)
                    || in_array(mb_strtolower($a->name), array_map('mb_strtolower', $addOnIds), true);
            });

            if ($validAddOns->count() !== count($addOnIds)) {
                throw new \InvalidArgumentException("One or more invalid add-ons specified for '{$menuItem->name}'.");
            }

            foreach ($validAddOns as $addOn) {
                if (!$addOn->is_available) {
                    throw new \InvalidArgumentException("Add-on '{$addOn->name}' is currently unavailable.");
                }
                $addOnPrice = (float) $addOn->price;
                $addOnsSum += $addOnPrice;
                $addOnsSnapshot[] = [
                    'id' => (string) $addOn->id,
                    'name' => $addOn->name,
                    'price' => $addOnPrice,
                ];
                $resolvedAddOnIds[] = (string) $addOn->id;
            }
            $addOnIds = $resolvedAddOnIds;
        }

        $lineUnitPrice = $unitPrice + $addOnsSum;
        $lineTotal = round($lineUnitPrice * $quantity, 2);

        // Check for existing identical item in cart
        $cart->loadMissing('items');
        $existing = $cart->items->first(function (CartItem $item) use ($menuItemId, $variantId, $addOnIds) {
            if ($item->menu_item_id !== $menuItemId) {
                return false;
            }
            if ($item->variant_id !== $variantId) {
                return false;
            }
            $existingAddOnIds = array_column($item->add_ons_snapshot ?? [], 'id');
            sort($existingAddOnIds);
            $targetAddOnIds = $addOnIds;
            sort($targetAddOnIds);
            return $existingAddOnIds === $targetAddOnIds;
        });

        if ($existing) {
            $newQuantity = $existing->quantity + $quantity;
            $existing->update([
                'quantity' => $newQuantity,
                'line_total' => round($lineUnitPrice * $newQuantity, 2),
                'special_instructions' => $instructions ?: $existing->special_instructions,
            ]);
        } else {
            CartItem::create([
                'cart_id' => $cart->id,
                'menu_item_id' => $menuItem->id,
                'item_name_snapshot' => $menuItem->name,
                'unit_price' => $unitPrice,
                'quantity' => $quantity,
                'variant_id' => $variantId,
                'variant_name_snapshot' => $variantName,
                'variant_price_adjustment' => $variantAdjustment,
                'add_ons_snapshot' => $addOnsSnapshot,
                'special_instructions' => $instructions,
                'line_total' => $lineTotal,
            ]);
        }

        return $this->recalculateTotals($cart);
    }

    /**
     * Add a deal to the cart with canonical DB validation, selection verification, and authoritative deal pricing.
     */
    public function addDeal(
        Cart $cart,
        string $dealId,
        int $quantity = 1,
        array $selections = [],
        ?string $instructions = null
    ): Cart {
        if ($quantity < 1) {
            throw new \InvalidArgumentException('Quantity must be at least 1.');
        }

        /** @var MenuDeal|null $deal */
        $deal = MenuDeal::where('business_id', $cart->business_id)
            ->with(['items.menuItem.variants'])
            ->find($dealId);

        if (!$deal) {
            // Try matching by name or alias
            $deal = MenuDeal::where('business_id', $cart->business_id)
                ->with(['items.menuItem.variants'])
                ->where(function ($q) use ($dealId) {
                    $q->where('name', 'like', "%{$dealId}%")
                      ->orWhere('description', 'like', "%{$dealId}%")
                      ->orWhere('ai_aliases', 'like', "%{$dealId}%");
                })
                ->first();
        }

        if (!$deal) {
            throw new \InvalidArgumentException("Deal '{$dealId}' not found in this restaurant.");
        }

        if (!$deal->is_available) {
            throw new \InvalidArgumentException("Deal '{$deal->name}' is currently unavailable.");
        }

        // Check for required selections across bundled items
        $resolvedSelections = [];
        foreach ($deal->items as $dealItem) {
            $menuItem = $dealItem->menuItem;
            if (!$menuItem) continue;

            $variants = $menuItem->variants ?? collect();
            if ($variants->count() > 1) {
                // Check if deal item already has a fixed variant specified by the owner
                if (!empty($dealItem->special_instructions)) {
                    $fixedVariant = $variants->first(fn($v) =>
                        mb_strtolower($v->name) === mb_strtolower($dealItem->special_instructions)
                        || (string)$v->id === (string)$dealItem->special_instructions
                    );
                    if ($fixedVariant) {
                        $resolvedSelections[] = [
                            'menu_item_id' => (string) $menuItem->id,
                            'item_name' => $menuItem->name,
                            'selected_variant_id' => (string) $fixedVariant->id,
                            'selected_variant_name' => $fixedVariant->name,
                        ];
                        continue;
                    }
                }

                // Check if customer provided a selection for this item
                $selectionMatched = null;
                foreach ($selections as $key => $val) {
                    $valStr = is_array($val) ? ($val['variant_id'] ?? $val['name'] ?? $val['choice'] ?? '') : (string)$val;
                    $matched = $variants->firstWhere('id', $valStr)
                        ?? $variants->first(fn($v) => mb_strtolower($v->name) === mb_strtolower($valStr));
                    if ($matched) {
                        $selectionMatched = $matched;
                        break;
                    }
                }

                if (!$selectionMatched) {
                    $variantNames = $variants->pluck('name')->implode(', ');
                    $variantOptions = $variants->map(fn($v) => [
                        'variant_id' => (string) $v->id,
                        'name' => $v->name,
                    ])->values()->all();

                    throw new DealClarificationException(
                        "Deal '{$deal->name}' includes '{$menuItem->name}' which requires choosing an option ({$variantNames}).",
                        [
                            'clarification_required' => true,
                            'error' => 'DEAL_SELECTION_REQUIRED',
                            'deal_id' => (string) $deal->id,
                            'deal_name' => (string) $deal->name,
                            'menu_item_id' => (string) $menuItem->id,
                            'item_name' => (string) $menuItem->name,
                            'available_choices' => $variantOptions,
                            'message' => "Deal '{$deal->name}' includes '{$menuItem->name}' which requires choosing an option ({$variantNames}). Please ask customer which choice they prefer before adding to cart.",
                        ]
                    );
                }

                $resolvedSelections[] = [
                    'menu_item_id' => (string) $menuItem->id,
                    'item_name' => $menuItem->name,
                    'selected_variant_id' => (string) $selectionMatched->id,
                    'selected_variant_name' => $selectionMatched->name,
                ];
            }
        }

        // Build item summary
        $itemSummaries = [];
        foreach ($deal->items as $di) {
            $name = $di->menuItem?->name ?? 'Item';
            $selForThis = collect($resolvedSelections)->firstWhere('menu_item_id', (string)$di->menu_item_id);
            if ($selForThis) {
                $name .= " ({$selForThis['selected_variant_name']})";
            }
            $itemSummaries[] = "{$di->quantity}x {$name}";
        }
        $includedSummary = implode(', ', $itemSummaries);

        $dealSnapshot = [
            'deal_id' => (string) $deal->id,
            'deal_name' => (string) $deal->name,
            'deal_price' => (float) $deal->price,
            'quantity' => (int) $quantity,
            'included_items' => $includedSummary,
            'selections' => $resolvedSelections,
        ];

        $unitPrice = (float) $deal->price;
        $lineTotal = round($unitPrice * $quantity, 2);

        // Check if identical deal is already in cart
        $cart->loadMissing('items');
        $existing = $cart->items->first(function (CartItem $item) use ($deal, $resolvedSelections) {
            if ($item->menu_deal_id !== (string)$deal->id) {
                return false;
            }
            $existingSel = $item->deal_snapshot['selections'] ?? [];
            return $existingSel === $resolvedSelections;
        });

        if ($existing) {
            $newQuantity = $existing->quantity + $quantity;
            $existing->update([
                'quantity' => $newQuantity,
                'line_total' => round($unitPrice * $newQuantity, 2),
                'special_instructions' => $instructions ?: $existing->special_instructions,
            ]);
        } else {
            CartItem::create([
                'cart_id' => $cart->id,
                'menu_deal_id' => $deal->id,
                'menu_item_id' => null,
                'item_name_snapshot' => "[Deal] {$deal->name}",
                'unit_price' => $unitPrice,
                'quantity' => $quantity,
                'deal_snapshot' => $dealSnapshot,
                'special_instructions' => $instructions ?: ($includedSummary ?: null),
                'line_total' => $lineTotal,
            ]);
        }

        return $this->recalculateTotals($cart);
    }

    /**
     * Update quantity of a specific cart item.
     */
    public function updateQuantity(Cart $cart, string $cartItemId, int $newQuantity): Cart
    {
        $item = CartItem::where('cart_id', $cart->id)->find($cartItemId);

        if (!$item) {
            throw new \InvalidArgumentException("Cart item not found.");
        }

        if ($newQuantity <= 0) {
            $item->delete();
        } else {
            $addOnsSum = array_sum(array_column($item->add_ons_snapshot ?? [], 'price'));
            $lineUnitPrice = $item->unit_price + $addOnsSum;
            $item->update([
                'quantity' => $newQuantity,
                'line_total' => round($lineUnitPrice * $newQuantity, 2),
            ]);
        }

        return $this->recalculateTotals($cart);
    }

    /**
     * Remove an item from the cart.
     */
    public function removeItem(Cart $cart, string $cartItemId): Cart
    {
        $item = CartItem::where('cart_id', $cart->id)->find($cartItemId);

        if ($item) {
            $item->delete();
        }

        return $this->recalculateTotals($cart);
    }

    /**
     * Authoritatively recalculate subtotal, delivery fee, and grand total.
    /**
     * Recalculate cart totals, checking area-based delivery zones for exact fee calculation.
     */
    public function recalculateTotals(Cart $cart, ?string $specifiedArea = null): Cart
    {
        $cart->load(['items', 'business', 'customer', 'conversation.customer']);

        $subtotal = round((float) $cart->items->sum('line_total'), 2);
        
        $areaString = $specifiedArea 
            ?: ($cart->customer?->area ?: $cart->customer?->address) 
            ?: ($cart->conversation?->customer?->area ?: $cart->conversation?->customer?->address);

        $deliveryFee = $cart->business ? $this->resolveDeliveryFee($cart->business, $areaString) : 0.00;
        $total = max(0.00, round($subtotal + $deliveryFee - (float) $cart->discount, 2));

        $cart->update([
            'subtotal' => $subtotal,
            'delivery_fee' => $deliveryFee,
            'total' => $total,
            'version' => $cart->version + 1,
        ]);

        return $cart->fresh(['items.menuItem', 'items.variant', 'business']);
    }

    /**
     * Resolve exact delivery fee by matching customer area against delivery zones.
     */
    public function resolveDeliveryFee(Business $business, ?string $areaString = null): float
    {
        $metadata = $business->metadata ?? [];
        $defaultFee = isset($metadata['delivery_fee']) ? (float) $metadata['delivery_fee'] : 0.00;
        $zones = $metadata['delivery_zones'] ?? [];

        if (empty($areaString)) {
            return $defaultFee;
        }

        $lowerArea = mb_strtolower(trim($areaString));
        foreach ($zones as $zone) {
            $zoneName = mb_strtolower($zone['name'] ?? '');
            $cleanZoneName = trim(preg_replace('/\([^\)]*\)/', '', $zoneName));
            $keywords = array_map('mb_strtolower', $zone['keywords'] ?? []);

            if (!empty($cleanZoneName) && (str_contains($lowerArea, $cleanZoneName) || str_contains($cleanZoneName, $lowerArea))) {
                return (float) ($zone['fee'] ?? $defaultFee);
            }

            foreach ($keywords as $kw) {
                if (!empty($kw) && (str_contains($lowerArea, $kw) || str_contains($kw, $lowerArea))) {
                    return (float) ($zone['fee'] ?? $defaultFee);
                }
            }
        }

        return $defaultFee;
    }

    /**
     * Format cart into clean, authoritative structure for AI & frontend.
     */
    public function formatForAi(Cart $cart): array
    {
        $cart->loadMissing(['items.menuItem', 'items.variant', 'business', 'customer']);

        $items = $cart->items->map(function (CartItem $item) {
            $addOnNames = array_map(function ($a) {
                return "{$a['name']} (+Rs {$a['price']})";
            }, $item->add_ons_snapshot ?? []);

            $dealDetails = null;
            if (!empty($item->deal_snapshot)) {
                $dealDetails = [
                    'deal_id' => $item->deal_snapshot['deal_id'] ?? $item->menu_deal_id,
                    'deal_name' => $item->deal_snapshot['deal_name'] ?? $item->item_name_snapshot,
                    'included_items' => $item->deal_snapshot['included_items'] ?? null,
                    'selections' => $item->deal_snapshot['selections'] ?? null,
                ];
            }

            return [
                'cart_item_id' => $item->id,
                'menu_item_id' => $item->menu_item_id,
                'menu_deal_id' => $item->menu_deal_id,
                'is_deal' => !empty($item->menu_deal_id),
                'name' => $item->item_name_snapshot,
                'variant' => $item->variant_name_snapshot,
                'add_ons' => $addOnNames,
                'deal_details' => $dealDetails,
                'unit_price' => (float) $item->unit_price,
                'quantity' => (int) $item->quantity,
                'line_total' => (float) $item->line_total,
                'special_instructions' => $item->special_instructions,
            ];
        })->values()->all();

        $areaString = $cart->customer?->area ?: $cart->customer?->address;
        $hasArea = !empty($areaString);

        $recentOrderData = null;
        if (count($items) === 0 && !empty($cart->conversation_id)) {
            $recentOrder = \App\Models\RestaurantOrder::where('business_id', $cart->business_id)
                ->where('conversation_id', $cart->conversation_id)
                ->where('created_at', '>=', now()->subMinutes(60))
                ->latest('created_at')
                ->with('items')
                ->first();

            if ($recentOrder) {
                $orderItems = $recentOrder->items->map(fn($i) => "{$i->quantity}x {$i->item_name_snapshot}")->implode(', ');
                $recentOrderData = [
                    'order_number' => $recentOrder->order_number,
                    'status' => $recentOrder->status,
                    'subtotal' => (float) $recentOrder->subtotal,
                    'delivery_fee' => (float) $recentOrder->delivery_fee,
                    'total' => (float) $recentOrder->total,
                    'items_summary' => $orderItems,
                    'note' => "Active cart is empty because Order {$recentOrder->order_number} was placed recently for Rs " . number_format($recentOrder->total, 0) . " containing ({$orderItems}). If customer asks about their order or previous bill, reference this order.",
                ];
            }
        }

        $isEmpty = count($items) === 0;

        return [
            'cart_id' => $cart->id,
            'status' => $cart->status,
            'currency' => $cart->business?->currency ?? 'PKR',
            'is_empty' => $isEmpty,
            'empty_message' => $isEmpty ? 'Aap ki cart abhi khali hai. (The active cart is currently empty).' : null,
            'items_count' => count($items),
            'items' => $items,
            'subtotal' => (float) $cart->subtotal,
            'delivery_fee' => (float) $cart->delivery_fee,
            'is_delivery_fee_calculated' => $hasArea,
            'customer_delivery_area' => $areaString ?: 'NOT_PROVIDED',
            'delivery_instruction' => $hasArea
                ? "Delivery fee resolved for area '{$areaString}' (Rs " . number_format($cart->delivery_fee, 0) . ")."
                : "Customer delivery area/address NOT provided yet. Do NOT state a delivery fee or assumed total. Quote subtotal (Rs " . number_format($cart->subtotal, 0) . ") and ask customer for their delivery area/address.",
            'discount' => (float) $cart->discount,
            'total' => (float) $cart->total,
            'version' => (int) $cart->version,
            'recent_order' => $recentOrderData,
        ];
    }
}
