<?php

namespace App\Domain\Restaurant\Services;

use App\Models\Business;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Conversation;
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
            ->with(['items.variant', 'items.menuItem', 'business'])
            ->first();

        if ($cart) {
            return $cart;
        }

        $conversation = Conversation::where('business_id', $businessId)
            ->findOrFail($conversationId);

        $business = Business::findOrFail($businessId);
        $deliveryFee = (float) ($business->metadata['delivery_fee'] ?? 0.00);

        return Cart::create([
            'business_id' => $businessId,
            'conversation_id' => $conversationId,
            'customer_id' => $conversation->customer_id,
            'cart_type' => 'restaurant',
            'status' => 'active',
            'subtotal' => 0.00,
            'delivery_fee' => $deliveryFee,
            'discount' => 0.00,
            'total' => $deliveryFee,
            'version' => 1,
        ]);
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
            $variant = $menuItem->variants->firstWhere('id', $variantId);
            if (!$variant) {
                throw new \InvalidArgumentException("Invalid variant specified for '{$menuItem->name}'.");
            }
            $variantName = $variant->name;
            $effectivePrice = $variant->price_override !== null ? (float) $variant->price_override : $unitPrice;
            $variantAdjustment = $effectivePrice - $unitPrice;
            $unitPrice = $effectivePrice;
        }

        // Add-ons resolution
        $addOnsSnapshot = [];
        $addOnsSum = 0.00;
        if (!empty($addOnIds)) {
            $validAddOns = $menuItem->addOns->whereIn('id', $addOnIds);
            foreach ($validAddOns as $addOn) {
                if (!$addOn->is_available) {
                    throw new \InvalidArgumentException("Add-on '{$addOn->name}' is currently unavailable.");
                }
                $addOnPrice = (float) $addOn->price;
                $addOnsSum += $addOnPrice;
                $addOnsSnapshot[] = [
                    'id' => $addOn->id,
                    'name' => $addOn->name,
                    'price' => $addOnPrice,
                ];
            }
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
     */
    public function recalculateTotals(Cart $cart): Cart
    {
        $cart->load('items', 'business');

        $subtotal = round((float) $cart->items->sum('line_total'), 2);
        $deliveryFee = 0.00;

        if ($subtotal > 0 && $cart->business) {
            $deliveryFee = (float) ($cart->business->metadata['delivery_fee'] ?? 0.00);
        }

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
     * Format cart into clean, authoritative structure for AI & frontend.
     */
    public function formatForAi(Cart $cart): array
    {
        $cart->loadMissing(['items.menuItem', 'items.variant', 'business']);

        $items = $cart->items->map(function (CartItem $item) {
            $addOnNames = array_map(function ($a) {
                return "{$a['name']} (+Rs {$a['price']})";
            }, $item->add_ons_snapshot ?? []);

            return [
                'cart_item_id' => $item->id,
                'menu_item_id' => $item->menu_item_id,
                'name' => $item->item_name_snapshot,
                'variant' => $item->variant_name_snapshot,
                'add_ons' => $addOnNames,
                'unit_price' => (float) $item->unit_price,
                'quantity' => (int) $item->quantity,
                'line_total' => (float) $item->line_total,
                'special_instructions' => $item->special_instructions,
            ];
        })->values()->all();

        return [
            'cart_id' => $cart->id,
            'status' => $cart->status,
            'currency' => $cart->business?->currency ?? 'PKR',
            'items_count' => count($items),
            'items' => $items,
            'subtotal' => (float) $cart->subtotal,
            'delivery_fee' => (float) $cart->delivery_fee,
            'discount' => (float) $cart->discount,
            'total' => (float) $cart->total,
            'version' => (int) $cart->version,
        ];
    }
}
