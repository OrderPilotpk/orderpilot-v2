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
            foreach ($addOnIds as $rawKey => $rawVal) {
                $addonIdentifier = '';
                $addonQty = 1;

                if (is_array($rawVal)) {
                    $addonIdentifier = (string) ($rawVal['id'] ?? $rawVal['name'] ?? $rawVal['item'] ?? $rawKey);
                    $addonQty = max((int) ($rawVal['quantity'] ?? $rawVal['qty'] ?? 1), 1);
                } elseif (is_numeric($rawKey) && is_string($rawVal)) {
                    $trimmed = trim($rawVal);
                    if (preg_match('/^(\d+)\s*x?\s+([a-zA-Z\x{0600}-\x{06FF}].+)$/u', $trimmed, $m)) {
                        $addonQty = max((int) $m[1], 1);
                        $addonIdentifier = trim($m[2]);
                    } else {
                        $addonIdentifier = $trimmed;
                        $addonQty = 1;
                    }
                } elseif (!is_numeric($rawKey) && is_numeric($rawVal)) {
                    $addonIdentifier = (string) $rawKey;
                    $addonQty = max((int) $rawVal, 1);
                } else {
                    $addonIdentifier = (string) $rawVal;
                    $addonQty = 1;
                }

                $cleanIdentifier = trim($addonIdentifier);
                if (empty($cleanIdentifier)) continue;

                $matchedAddOn = $menuItem->addOns->firstWhere('id', $cleanIdentifier)
                    ?? $menuItem->addOns->first(fn($a) => (string)$a->id === (string)$cleanIdentifier)
                    ?? $menuItem->addOns->first(fn($a) => mb_strtolower($a->name) === mb_strtolower($cleanIdentifier))
                    ?? $menuItem->addOns->first(fn($a) => mb_stripos($a->name, $cleanIdentifier) !== false || mb_stripos($cleanIdentifier, $a->name) !== false);

                if (!$matchedAddOn) {
                    throw new \InvalidArgumentException("One or more invalid add-ons specified for '{$menuItem->name}'.");
                }

                if (!$matchedAddOn->is_available) {
                    throw new \InvalidArgumentException("Add-on '{$matchedAddOn->name}' is currently unavailable.");
                }

                $addOnPrice = (float) $matchedAddOn->price;
                // If quantity is explicitly > 1 on add-on, sum is price * addonQty.
                // If legacy add_on_ids with parent item quantity > 1, scale by parent quantity.
                $effectiveAddonQty = (!is_array($rawVal) && $quantity > 1 && $addonQty === 1) ? $quantity : $addonQty;
                $addOnsSum += ($addOnPrice * $effectiveAddonQty);
                $addOnsSnapshot[] = [
                    'id' => (string) $matchedAddOn->id,
                    'name' => (string) $matchedAddOn->name,
                    'price' => $addOnPrice,
                    'quantity' => $effectiveAddonQty,
                ];
                $resolvedAddOnIds[] = (string) $matchedAddOn->id;
            }
            $addOnIds = $resolvedAddOnIds;
        }

        $lineTotal = round(($unitPrice * $quantity) + $addOnsSum, 2);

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
                'line_total' => round(($unitPrice * $newQuantity) + $addOnsSum, 2),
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
     * Update add-ons (and their quantities) on an existing cart item without duplicating parent item lines.
     *
     * @param Cart $cart
     * @param string|null $target CartItem ID, MenuItem ID, or Item Name (null targets sole/matching item)
     * @param array $addOnsInput List of add-ons (strings/IDs or objects with id/name and quantity)
     * @return Cart
     */
    public function updateItemAddOns(Cart $cart, ?string $target, array $addOnsInput): Cart
    {
        $cart->loadMissing(['items.menuItem.addOns', 'items.variant']);

        if ($cart->items->isEmpty()) {
            throw new \InvalidArgumentException("Cannot update add-ons because the cart is empty.");
        }

        /** @var CartItem|null $cartItem */
        $cartItem = null;

        if (!empty($target)) {
            $cleanTarget = trim($target);
            // 1. By CartItem UUID
            $cartItem = $cart->items->firstWhere('id', $cleanTarget);

            // 2. By MenuItem ID
            if (!$cartItem) {
                $cartItem = $cart->items->firstWhere('menu_item_id', $cleanTarget);
            }

            // 3. By item name snapshot (exact or substring)
            if (!$cartItem) {
                $cartItem = $cart->items->first(function (CartItem $item) use ($cleanTarget) {
                    return mb_stripos($item->item_name_snapshot, $cleanTarget) !== false;
                });
            }
        }

        // 4. If target is empty or not matched, match by item whose configured add-ons contain requested add-on
        if (!$cartItem) {
            $targetAddonNames = [];
            foreach ($addOnsInput as $input) {
                if (is_array($input)) {
                    $targetAddonNames[] = $input['name'] ?? $input['id'] ?? $input['item'] ?? '';
                } elseif (is_string($input)) {
                    $targetAddonNames[] = $input;
                }
            }
            $targetAddonNames = array_filter($targetAddonNames);

            foreach ($cart->items as $candidate) {
                if ($candidate->menuItem && $candidate->menuItem->addOns) {
                    $configuredAddOnNames = $candidate->menuItem->addOns->pluck('name')->map(fn($n) => mb_strtolower($n))->all();
                    $configuredAddOnIds = $candidate->menuItem->addOns->pluck('id')->map(fn($id) => (string)$id)->all();

                    foreach ($targetAddonNames as $tName) {
                        $lowerT = mb_strtolower(trim($tName));
                        $cleanT = trim(preg_replace('/^\d+\s*x?\s*/i', '', $lowerT));
                        if (in_array($cleanT, $configuredAddOnNames, true) || in_array($cleanT, $configuredAddOnIds, true)) {
                            $cartItem = $candidate;
                            break 2;
                        }
                    }
                }
            }
        }

        // 5. If still not matched and there is only 1 item in cart, use that item
        if (!$cartItem && $cart->items->count() === 1) {
            $cartItem = $cart->items->first();
        }

        // 6. Otherwise use the last added cart item
        if (!$cartItem) {
            $cartItem = $cart->items->last();
        }

        if (!$cartItem || !$cartItem->menu_item_id) {
            throw new \InvalidArgumentException("Could not find a valid menu item in cart to attach add-ons.");
        }

        /** @var MenuItem|null $menuItem */
        $menuItem = MenuItem::where('business_id', $cart->business_id)
            ->with(['addOns'])
            ->find($cartItem->menu_item_id);

        if (!$menuItem) {
            throw new \InvalidArgumentException("Parent menu item for this cart item not found.");
        }

        $availableAddOns = $menuItem->addOns ?? collect();
        $addOnsSnapshot = [];
        $addOnsSum = 0.00;

        foreach ($addOnsInput as $rawKey => $rawVal) {
            $addonIdentifier = '';
            $addonQty = 1;

            if (is_array($rawVal)) {
                $addonIdentifier = (string) ($rawVal['id'] ?? $rawVal['name'] ?? $rawVal['item'] ?? $rawKey);
                $addonQty = max((int) ($rawVal['quantity'] ?? $rawVal['qty'] ?? 1), 1);
            } elseif (is_numeric($rawKey) && is_string($rawVal)) {
                $trimmed = trim($rawVal);
                if (preg_match('/^(\d+)\s*x?\s+([a-zA-Z\x{0600}-\x{06FF}].+)$/u', $trimmed, $m)) {
                    $addonQty = max((int) $m[1], 1);
                    $addonIdentifier = trim($m[2]);
                } else {
                    $addonIdentifier = $trimmed;
                    $addonQty = 1;
                }
            } elseif (!is_numeric($rawKey) && is_numeric($rawVal)) {
                $addonIdentifier = (string) $rawKey;
                $addonQty = max((int) $rawVal, 1);
            } else {
                $addonIdentifier = (string) $rawVal;
                $addonQty = 1;
            }

            $cleanIdentifier = trim($addonIdentifier);
            if (empty($cleanIdentifier)) {
                continue;
            }

            $matchedAddOn = $availableAddOns->firstWhere('id', $cleanIdentifier)
                ?? $availableAddOns->first(fn($a) => (string)$a->id === (string)$cleanIdentifier)
                ?? $availableAddOns->first(fn($a) => mb_strtolower($a->name) === mb_strtolower($cleanIdentifier))
                ?? $availableAddOns->first(fn($a) => mb_stripos($a->name, $cleanIdentifier) !== false || mb_stripos($cleanIdentifier, $a->name) !== false);

            if (!$matchedAddOn) {
                $availableList = $availableAddOns->isEmpty() ? 'None' : $availableAddOns->pluck('name')->implode(', ');
                throw new \InvalidArgumentException("Add-on '{$cleanIdentifier}' is not valid for '{$menuItem->name}'. Configured add-ons: {$availableList}.");
            }

            if (!$matchedAddOn->is_available) {
                throw new \InvalidArgumentException("Add-on '{$matchedAddOn->name}' is currently unavailable.");
            }

            $price = (float) $matchedAddOn->price;
            $addOnsSum += ($price * $addonQty);

            $addOnsSnapshot[] = [
                'id' => (string) $matchedAddOn->id,
                'name' => (string) $matchedAddOn->name,
                'price' => $price,
                'quantity' => $addonQty,
            ];
        }

        $lineTotal = round(((float) $cartItem->unit_price * (int) $cartItem->quantity) + $addOnsSum, 2);

        $cartItem->update([
            'add_ons_snapshot' => $addOnsSnapshot,
            'line_total' => $lineTotal,
        ]);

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
            $addOnsSum = 0.00;
            foreach ($item->add_ons_snapshot ?? [] as $addon) {
                $p = (float) ($addon['price'] ?? 0);
                $q = (int) ($addon['quantity'] ?? 1);
                $addOnsSum += ($p * $q);
            }
            $item->update([
                'quantity' => $newQuantity,
                'line_total' => round(($item->unit_price * $newQuantity) + $addOnsSum, 2),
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
     * Recalculate cart totals, checking area-based delivery zones for exact fee calculation.
     */
    public function recalculateTotals(Cart $cart, ?string $specifiedArea = null): Cart
    {
        $cart->load(['items', 'business', 'customer', 'conversation.customer']);

        $subtotal = round((float) $cart->items->sum('line_total'), 2);
        
        $areaString = $specifiedArea 
            ?: ($cart->customer?->address ?: $cart->customer?->area ?: $cart->customer?->notes) 
            ?: ($cart->conversation?->customer?->address ?: $cart->conversation?->customer?->area ?: $cart->conversation?->customer?->notes)
            ?: ($cart->conversation?->metadata['delivery_address'] ?? null);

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
                $qty = isset($a['quantity']) && (int)$a['quantity'] > 1 ? "{$a['quantity']}x " : "";
                $totalPrice = (float)($a['price'] ?? 0) * (int)($a['quantity'] ?? 1);
                return "{$qty}{$a['name']} (+Rs {$totalPrice})";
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

        $areaString = $cart->customer?->address 
            ?: $cart->customer?->area 
            ?: $cart->customer?->notes 
            ?: ($cart->conversation?->customer?->address ?: $cart->conversation?->customer?->area ?: $cart->conversation?->customer?->notes)
            ?: ($cart->conversation?->metadata['delivery_address'] ?? null);

        $hasArea = !empty($areaString) && $areaString !== 'NOT_PROVIDED';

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
            'customer_delivery_area' => $hasArea ? $areaString : 'NOT_PROVIDED',
            'customer_delivery_address' => $hasArea ? $areaString : null,
            'saved_delivery_address' => $hasArea ? $areaString : null,
            'has_saved_delivery_address' => $hasArea,
            'delivery_instruction' => $hasArea
                ? "Delivery address/area is ALREADY KNOWN & SAVED: '{$areaString}' (Delivery fee: Rs " . number_format($cart->delivery_fee, 0) . "). DO NOT ask the customer for their delivery area/address again."
                : "Customer delivery area/address NOT provided yet. Do NOT state a delivery fee or assumed total. Quote subtotal (Rs " . number_format($cart->subtotal, 0) . ") and ask customer for their delivery area/address.",
            'discount' => (float) $cart->discount,
            'total' => (float) $cart->total,
            'version' => (int) $cart->version,
            'recent_order' => $recentOrderData,
        ];
    }
}
