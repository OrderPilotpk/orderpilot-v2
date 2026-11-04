<?php

namespace App\Domain\Restaurant\Services;

use App\Domain\AI\Services\DeliveryAddressGrounder;
use App\Domain\Restaurant\Exceptions\DealClarificationException;
use App\Models\Business;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Conversation;
use App\Models\MenuDeal;
use App\Support\CaseInsensitiveLike;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\BusinessOperatingHoursService;
use App\Services\DeliveryZoneService;
use Illuminate\Support\Facades\DB;

class RestaurantCartService
{
    public function assertMutationAllowed(Business $business): void
    {
        $status = app(BusinessOperatingHoursService::class)->resolve($business);
        $acceptWhenClosed = ! empty(($business->metadata ?? [])['accept_orders_when_closed']);

        if ($status['is_open'] === false && ! $acceptWhenClosed) {
            throw new \InvalidArgumentException('BUSINESS_CLOSED: The restaurant is currently closed and not accepting cart changes.');
        }
    }

    /**
     * Retrieve or initialize an active cart for the conversation.
     */
    public function getOrCreateCart(string $businessId, string $conversationId): Cart
    {
        return DB::transaction(function () use ($businessId, $conversationId) {
            $conversation = Conversation::where('business_id', $businessId)
                ->with('customer')
                ->lockForUpdate()
                ->findOrFail($conversationId);

            $cart = Cart::where('business_id', $businessId)
                ->where('conversation_id', $conversationId)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if ($cart) {
                $this->bindPreCartAddressToCart($conversation, $cart);
                return $this->recalculateTotals($cart);
            }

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

            $this->bindPreCartAddressToCart($conversation, $cart);

            return $this->recalculateTotals($cart);
        });
    }

    /**
     * Preserves legitimate pre-cart delivery address intake by explicitly binding verified pre-cart evidence to the active cart.
     * Prevents transferring provenance already bound to a different cart and forbids historical message searching.
     */
    public function bindPreCartAddressToCart(Conversation $conversation, Cart $cart): void
    {
        $metadata = $conversation->metadata ?? [];
        $state = $metadata['delivery_address_state'] ?? null;

        if (! is_array($state) || empty($state['address']) || empty($state['source'])) {
            return;
        }

        $existingCartId = (string) ($state['cart_id'] ?? '');

        // 1. If already bound to this active cart, nothing to do
        if ($existingCartId === (string) $cart->id) {
            return;
        }

        // 2. Do not transfer provenance already bound to a different/previous cart
        if ($existingCartId !== '') {
            return;
        }

        // 3. Require the original verified inbound source_message_id before binding pre-cart evidence.
        // Do not search historical messages to reconstruct missing provenance.
        $msgId = $state['source_message_id'] ?? null;
        if (empty($msgId)) {
            return;
        }

        $address = (string) $state['address'];
        $source = (string) ($state['original_source'] ?? $state['source']);

        $msg = Message::find($msgId);
        if (! $msg || (string) $msg->business_id !== (string) $conversation->business_id ||
            (string) $msg->conversation_id !== (string) $conversation->id ||
            $msg->direction !== 'inbound' ||
            ! in_array($msg->sender_type, ['customer', 'client'], true)) {
            return;
        }

        $grounder = app(DeliveryAddressGrounder::class);
        $isValidContent = false;
        if ($source === DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT) {
            $isValidContent = $grounder->isAddressPresentInText($address, (string) $msg->content);
        } elseif ($source === DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED) {
            $savedAddress = trim((string) ($conversation->customer?->delivery_address ?? $conversation->customer?->address ?? ''));
            $isValidContent = ($savedAddress !== '' && DeliveryAddressGrounder::normalize($address) === DeliveryAddressGrounder::normalize($savedAddress))
                && $grounder->isSavedAddressExplicitlyChosen((string) $msg->content);
        } elseif ($source === DeliveryAddressGrounder::SOURCE_TRUSTED_PROGRAMMATIC) {
            $isValidContent = true;
        }

        if (! $isValidContent) {
            return;
        }

        // Explicitly bind verified pre-cart evidence to the new cart
        $state['business_id'] = (string) $conversation->business_id;
        $state['conversation_id'] = (string) $conversation->id;
        $state['cart_id'] = (string) $cart->id;
        $state['source_message_id'] = (string) $msgId;
        $state['original_source'] = $source;

        $metadata['delivery_address_state'] = $state;
        $metadata['delivery_address'] = $address;

        $conversation->update(['metadata' => $metadata]);
        $conversation->metadata = $metadata;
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
                'status' => 'abandoned',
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

        /** @var MenuItem|null $menuItem */
        $menuItem = null;
        if (\Illuminate\Support\Str::isUuid($menuItemId)) {
            $menuItem = MenuItem::where('business_id', $cart->business_id)
                ->with(['variants', 'addOns'])
                ->find($menuItemId);
        }

        if (! $menuItem) {
            throw new \InvalidArgumentException('Menu item not found in this restaurant.');
        }

        if (! $menuItem->is_available) {
            throw new \InvalidArgumentException("Menu item '{$menuItem->name}' is currently unavailable.");
        }

        // Variant resolution
        $variantName = null;
        $variantAdjustment = 0.00;
        $unitPrice = (float) $menuItem->price;

        if (! empty($variantId)) {
            $variant = $menuItem->variants->firstWhere('id', $variantId)
                ?? $menuItem->variants->first(fn ($v) => mb_strtolower($v->name) === mb_strtolower($variantId));

            if (! $variant) {
                throw new \InvalidArgumentException("Invalid variant specified for '{$menuItem->name}'.");
            }
            if ($variant->is_available === false) {
                throw new \InvalidArgumentException("Variant '{$variant->name}' is currently unavailable.");
            }
            $variantId = (string) $variant->id;
            $variantName = $variant->name;
            $effectivePrice = $variant->price_override !== null ? (float) $variant->price_override : $unitPrice;
            $variantAdjustment = $effectivePrice - $unitPrice;
            $unitPrice = $effectivePrice;
        }

        // A dish whose price was never set is not sold: the order would be free. (Add-ons may genuinely be free.)
        if ($unitPrice <= 0) {
            throw new \InvalidArgumentException("PRICE_NOT_SET: '{$menuItem->name}' has no price set yet.");
        }

        // Add-ons resolution
        $addOnsSnapshot = [];
        $addOnsSum = 0.00;
        if (! empty($addOnIds)) {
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
                } elseif (! is_numeric($rawKey) && is_numeric($rawVal)) {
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

                $matchedAddOn = $menuItem->addOns->firstWhere('id', $cleanIdentifier)
                    ?? $menuItem->addOns->first(fn ($a) => (string) $a->id === (string) $cleanIdentifier)
                    ?? $menuItem->addOns->first(fn ($a) => mb_strtolower(trim($a->name)) === mb_strtolower(trim($cleanIdentifier)));

                if (! $matchedAddOn) {
                    $fuzzy = $menuItem->addOns->filter(fn ($a) => mb_stripos($a->name, $cleanIdentifier) !== false || mb_stripos($cleanIdentifier, $a->name) !== false);
                    if ($fuzzy->count() > 1) {
                        throw new \InvalidArgumentException("ADDON_IDENTITY_AMBIGUOUS: Add-on '{$cleanIdentifier}' is ambiguous for '{$menuItem->name}'. Matches: {$fuzzy->pluck('name')->implode(', ')}.");
                    }
                    if ($fuzzy->count() === 1) {
                        $matchedAddOn = $fuzzy->first();
                    }
                }

                if (! $matchedAddOn) {
                    throw new \InvalidArgumentException("One or more invalid add-ons specified for '{$menuItem->name}'.");
                }

                if (! $matchedAddOn->is_available) {
                    throw new \InvalidArgumentException("Add-on '{$matchedAddOn->name}' is currently unavailable.");
                }

                $addOnPrice = (float) $matchedAddOn->price;
                // If quantity is explicitly > 1 on add-on, sum is price * addonQty.
                // If legacy add_on_ids with parent item quantity > 1, scale by parent quantity.
                $effectiveAddonQty = (! is_array($rawVal) && $quantity > 1 && $addonQty === 1) ? $quantity : $addonQty;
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

        // Check for existing completely identical item in cart
        // Two cart lines may merge only when their complete configuration is equivalent:
        // menu_item_id, variant_id, normalized add-on IDs, normalized add-on quantities, and special instructions.
        $cart->loadMissing('items');
        $newInstructions = trim((string) $instructions);

        $newAddOnsMap = [];
        foreach ($addOnsSnapshot as $na) {
            $aid = (string) ($na['id'] ?? '');
            $newAddOnsMap[$aid] = [
                'name' => $na['name'] ?? '',
                'price' => (float) ($na['price'] ?? 0),
                'total_qty' => (int) ($na['quantity'] ?? 1),
                'unit_qty' => ((float) ($na['quantity'] ?? 1)) / max(1, $quantity),
            ];
        }

        $existing = $cart->items->first(function (CartItem $item) use ($menuItemId, $variantId, $newInstructions, $newAddOnsMap) {
            if ((string) $item->menu_item_id !== (string) $menuItemId) {
                return false;
            }
            if ((string) $item->variant_id !== (string) $variantId) {
                return false;
            }
            $itemInstructions = trim((string) $item->special_instructions);
            if ($itemInstructions !== $newInstructions) {
                return false;
            }

            $existingAddOnsMap = [];
            foreach ($item->add_ons_snapshot ?? [] as $ea) {
                $aid = (string) ($ea['id'] ?? '');
                $existingAddOnsMap[$aid] = [
                    'name' => $ea['name'] ?? '',
                    'price' => (float) ($ea['price'] ?? 0),
                    'total_qty' => (int) ($ea['quantity'] ?? 1),
                    'unit_qty' => ((float) ($ea['quantity'] ?? 1)) / max(1, $item->quantity),
                ];
            }

            if (count($existingAddOnsMap) !== count($newAddOnsMap)) {
                return false;
            }

            foreach ($existingAddOnsMap as $aid => $eInfo) {
                if (! isset($newAddOnsMap[$aid])) {
                    return false;
                }
                if (abs($newAddOnsMap[$aid]['unit_qty'] - $eInfo['unit_qty']) > 0.0001) {
                    return false;
                }
            }

            return true;
        });

        if ($existing) {
            $newQuantity = $existing->quantity + $quantity;
            $mergedSnapshot = [];
            $mergedAddOnsSum = 0.00;

            $existingSnapshot = $existing->add_ons_snapshot ?? [];
            $existingMap = [];
            foreach ($existingSnapshot as $ea) {
                $existingMap[(string) $ea['id']] = $ea;
            }

            foreach ($newAddOnsMap as $aid => $nInfo) {
                $eQty = isset($existingMap[$aid]) ? (int) ($existingMap[$aid]['quantity'] ?? 1) : 0;
                $combinedQty = $eQty + $nInfo['total_qty'];
                $price = $nInfo['price'];
                $mergedAddOnsSum += ($price * $combinedQty);
                $mergedSnapshot[] = [
                    'id' => $aid,
                    'name' => $nInfo['name'],
                    'price' => $price,
                    'quantity' => $combinedQty,
                ];
            }

            $mergedLineTotal = round(($unitPrice * $newQuantity) + $mergedAddOnsSum, 2);

            $existing->update([
                'quantity' => $newQuantity,
                'add_ons_snapshot' => ! empty($mergedSnapshot) ? $mergedSnapshot : null,
                'line_total' => $mergedLineTotal,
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

        return $this->recalculateTotals($cart, null, true);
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
        $deal = null;
        if (\Illuminate\Support\Str::isUuid($dealId)) {
            $deal = MenuDeal::where('business_id', $cart->business_id)
                ->with(['items.menuItem.variants'])
                ->find($dealId);
        }

        if (! $deal) {
            // Try matching by name or alias
            $deal = MenuDeal::where('business_id', $cart->business_id)
                ->with(['items.menuItem.variants'])
                ->where(function ($q) use ($dealId) {
                    CaseInsensitiveLike::where($q, 'name', $dealId);
                    CaseInsensitiveLike::where($q, 'description', $dealId, 'or');
                    CaseInsensitiveLike::where($q, 'ai_aliases', $dealId, 'or');
                })
                ->first();
        }

        if (! $deal) {
            throw new \InvalidArgumentException("Deal '{$dealId}' not found in this restaurant.");
        }

        if (! $deal->is_available) {
            throw new \InvalidArgumentException("Deal '{$deal->name}' is currently unavailable.");
        }

        if ((float) $deal->price <= 0) {
            throw new \InvalidArgumentException("PRICE_NOT_SET: Deal '{$deal->name}' has no price set yet.");
        }

        // Check for required selections across bundled items
        $resolvedSelections = [];
        foreach ($deal->items as $dealItem) {
            $menuItem = $dealItem->menuItem;
            if (! $menuItem) {
                continue;
            }

            $variants = $menuItem->variants ?? collect();
            if ($variants->count() > 1) {
                // Check if deal item already has a fixed variant specified by the owner
                if (! empty($dealItem->variant_id) || ! empty($dealItem->special_instructions)) {
                    $fixedVariant = null;
                    if (! empty($dealItem->variant_id)) {
                        $fixedVariant = $variants->firstWhere('id', (string) $dealItem->variant_id);
                    }
                    if (! $fixedVariant && ! empty($dealItem->special_instructions)) {
                        $fixedVariant = $variants->first(fn ($v) => mb_strtolower($v->name) === mb_strtolower($dealItem->special_instructions)
                            || (string) $v->id === (string) $dealItem->special_instructions
                        );
                    }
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
                    $valStr = is_array($val) ? ($val['variant_id'] ?? $val['selected_variant_id'] ?? $val['name'] ?? $val['choice'] ?? '') : (string) $val;
                    $matched = $variants->firstWhere('id', $valStr)
                        ?? $variants->first(fn ($v) => mb_strtolower($v->name) === mb_strtolower($valStr));
                    if ($matched) {
                        $selectionMatched = $matched;
                        break;
                    }
                }

                if (! $selectionMatched) {
                    $variantNames = $variants->pluck('name')->implode(', ');
                    $variantOptions = $variants->map(fn ($v) => [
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
            $selForThis = collect($resolvedSelections)->firstWhere('menu_item_id', (string) $di->menu_item_id);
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

        // Check if identical deal is already in cart, increment quantity if so
        $existing = CartItem::where('cart_id', $cart->id)
            ->where('menu_deal_id', $deal->id)
            ->where('special_instructions', $instructions ?: ($includedSummary ?: null))
            ->first();

        if ($existing) {
            $newQty = $existing->quantity + $quantity;
            $existing->update([
                'quantity' => $newQty,
                'line_total' => round($unitPrice * $newQty, 2),
            ]);
        } else {
            CartItem::create([
                'cart_id' => $cart->id,
                'menu_deal_id' => $deal->id,
                'menu_item_id' => null,
                'item_name_snapshot' => "[Deal] {$deal->name}",
                'unit_price' => $unitPrice,
                'quantity' => $quantity,
                'variant_name_snapshot' => null,
                'variant_price_adjustment' => 0.00,
                'add_ons_snapshot' => [],
                'deal_snapshot' => $dealSnapshot,
                'special_instructions' => $instructions ?: ($includedSummary ?: null),
                'line_total' => $lineTotal,
            ]);
        }

        return $this->recalculateTotals($cart, null, true);
    }

    /**
     * Update add-ons (and their quantities) on an existing cart item with merge/replace/remove and ambiguity protection.
     *
     * @param  string|null  $target  CartItem ID, MenuItem ID, or Item Name (null targets sole/matching item)
     * @param  array  $addOnsInput  List of add-ons (strings/IDs or objects with id/name and quantity)
     * @param  string  $operation  'merge' | 'replace' | 'remove' (defaults to 'merge')
     */
    public function updateItemAddOns(Cart $cart, ?string $target, array $addOnsInput, string $operation = 'merge', ?string $customerText = null): Cart
    {
        $cart->loadMissing(['items.menuItem.addOns', 'items.variant']);

        $cart->load(['items.menuItem.addOns']);
        if ($cart->items->isEmpty()) {
            throw new \InvalidArgumentException('Cannot update add-ons because the cart is empty.');
        }

        // Normalize add-on input entries
        $normalizedInputs = [];
        foreach ($addOnsInput as $rawKey => $rawVal) {
            $addonIdentifier = '';
            $addonQty = 1;
            $entryTarget = null;

            if (is_array($rawVal)) {
                $addonIdentifier = (string) ($rawVal['id'] ?? $rawVal['name'] ?? $rawVal['item'] ?? $rawKey);
                $addonQty = max((int) ($rawVal['quantity'] ?? $rawVal['qty'] ?? 1), 1);
                $entryTarget = $rawVal['target_cart_item_id'] ?? $rawVal['cart_item_id'] ?? $rawVal['target'] ?? $rawVal['target_item'] ?? null;
            } elseif (is_numeric($rawKey) && is_string($rawVal)) {
                $trimmed = trim($rawVal);
                if (preg_match('/^(\d+)\s*x?\s+([a-zA-Z\x{0600}-\x{06FF}].+)$/u', $trimmed, $m)) {
                    $addonQty = max((int) $m[1], 1);
                    $addonIdentifier = trim($m[2]);
                } else {
                    $addonIdentifier = $trimmed;
                    $addonQty = 1;
                }
            } elseif (! is_numeric($rawKey) && is_numeric($rawVal)) {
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

            $normalizedInputs[] = [
                'identifier' => $cleanIdentifier,
                'quantity' => $addonQty,
                'target' => $entryTarget ?: $target,
            ];
        }

        if (empty($normalizedInputs)) {
            return $cart;
        }

        // Map each normalized add-on to appropriate cart item(s)
        $assignments = [];

        foreach ($normalizedInputs as $input) {
            $identifier = $input['identifier'];
            $qty = $input['quantity'];
            $hint = $input['target'];

            // 1. Find all cart items where configured add-ons contain this add-on
            $compatibleCartItems = [];
            $matchingAddOns = [];

            foreach ($cart->items as $ci) {
                if (! $ci->menuItem || ! $ci->menuItem->addOns) {
                    continue;
                }

                $matchedAddon = $ci->menuItem->addOns->firstWhere('id', $identifier)
                    ?? $ci->menuItem->addOns->first(fn ($a) => (string) $a->id === (string) $identifier)
                    ?? $ci->menuItem->addOns->first(fn ($a) => mb_strtolower(trim($a->name)) === mb_strtolower(trim($identifier)));

                if (! $matchedAddon) {
                    $fuzzy = $ci->menuItem->addOns->filter(fn ($a) => mb_stripos($a->name, $identifier) !== false || mb_stripos($identifier, $a->name) !== false);
                    if ($fuzzy->count() > 1) {
                        throw new \InvalidArgumentException("ADDON_IDENTITY_AMBIGUOUS: Add-on '{$identifier}' is ambiguous for '{$ci->item_name_snapshot}'. Matches: {$fuzzy->pluck('name')->implode(', ')}.");
                    }
                    if ($fuzzy->count() === 1) {
                        $matchedAddon = $fuzzy->first();
                    }
                }

                if ($matchedAddon) {
                    $compatibleCartItems[] = $ci;
                    $matchingAddOns[(string) $ci->id] = $matchedAddon;
                }
            }

            if (empty($compatibleCartItems)) {
                throw new \InvalidArgumentException("Add-on '{$identifier}' is not valid for any items currently in your order.");
            }

            // 2. Resolve destination cart item(s)
            $targetItems = [];

            if (! empty($hint)) {
                $cleanHint = mb_strtolower(trim($hint));
                // 1. Exact cart_item_id check (unique primary key)
                $exactIdMatches = collect($compatibleCartItems)->filter(fn ($ci) => (string) $ci->id === $cleanHint);
                if ($exactIdMatches->count() === 1) {
                    $targetItems = [$exactIdMatches->first()];
                } else {
                    // 2. Filter compatible items by variant name or item name or menu_item_id
                    // ONLY treat target as authoritative when it identifies EXACTLY ONE compatible cart row!
                    $matchedItems = collect($compatibleCartItems)->filter(function ($ci) use ($cleanHint) {
                        return (string) $ci->id === $cleanHint
                            || (string) $ci->menu_item_id === $cleanHint
                            || mb_stripos($ci->item_name_snapshot, $cleanHint) !== false
                            || ($ci->variant_name_snapshot && mb_stripos($ci->variant_name_snapshot, $cleanHint) !== false);
                    });

                    if ($matchedItems->count() === 1) {
                        $targetItems = [$matchedItems->first()];
                    }
                    // If matchedItems->count() > 1 (e.g. broad menu_item_id or shared item name),
                    // DO NOT pick first()! Leave $targetItems empty so it continues to ambiguity handling!
                }
            }

            if (empty($targetItems)) {
                if (count($compatibleCartItems) === 1) {
                    $targetItems = [$compatibleCartItems[0]];
                } else {
                    // Multiple compatible cart items (e.g. 1 Large Fajita, 1 Jumbo Fajita both take Dip Sauce)
                    $cText = mb_strtolower((string) $customerText);
                    $isDono = preg_match('/\b(dono|both|each|har ek|sab)\b/iu', $cText) === 1;

                    if ($isDono && $qty === count($compatibleCartItems)) {
                        foreach ($compatibleCartItems as $ci) {
                            $assignments[(string) $ci->id][] = [
                                'addon' => $matchingAddOns[(string) $ci->id],
                                'quantity' => 1,
                            ];
                        }

                        continue;
                    } elseif ($isDono && $qty % count($compatibleCartItems) === 0 && preg_match('/\b(\d+)\s*-\s*(\d+)\b/u', $cText, $sm) && ((int) $sm[1] * count($compatibleCartItems) === $qty)) {
                        $perItem = (int) $sm[1];
                        foreach ($compatibleCartItems as $ci) {
                            $assignments[(string) $ci->id][] = [
                                'addon' => $matchingAddOns[(string) $ci->id],
                                'quantity' => $perItem,
                            ];
                        }

                        continue;
                    } else {
                        $candidateNames = collect($compatibleCartItems)->map(function ($ci) {
                            return trim("{$ci->item_name_snapshot} ".($ci->variant_name_snapshot ?? ''));
                        })->unique()->implode(' aur ');

                        throw new \InvalidArgumentException("AMBIGUOUS_ADDON_TARGET: {$qty} {$identifier} ko {$candidateNames} ke darmiyan kaise divide karna hai? Barah-e-karam batayein.");
                    }
                }
            }

            $chosenItem = $targetItems[0];
            $assignments[(string) $chosenItem->id][] = [
                'addon' => $matchingAddOns[(string) $chosenItem->id],
                'quantity' => $qty,
            ];
        }

        // Apply all assignments in DB transaction
        DB::transaction(function () use ($cart, $assignments, $operation) {
            foreach ($assignments as $cartItemId => $assignedAddons) {
                $ci = $cart->items->firstWhere('id', $cartItemId);
                if (! $ci) {
                    continue;
                }

                $currentAddOns = [];
                if ($operation === 'merge') {
                    foreach ($ci->add_ons_snapshot ?? [] as $existing) {
                        $currentAddOns[(string) $existing['id']] = $existing;
                    }
                }

                foreach ($assignedAddons as $entry) {
                    $addon = $entry['addon'];
                    $addonId = (string) $addon->id;
                    $addonQty = $entry['quantity'];

                    if (! $addon->is_available && $operation !== 'remove') {
                        throw new \InvalidArgumentException("Add-on '{$addon->name}' is currently unavailable.");
                    }

                    if ($operation === 'remove') {
                        unset($currentAddOns[$addonId]);
                    } else {
                        $currentAddOns[$addonId] = [
                            'id' => $addonId,
                            'name' => (string) $addon->name,
                            'price' => (float) $addon->price,
                            'quantity' => $addonQty,
                        ];
                    }
                }

                $addOnsSnapshot = array_values($currentAddOns);
                $addOnsSum = 0.00;
                foreach ($addOnsSnapshot as $addon) {
                    $addOnsSum += ((float) $addon['price'] * (int) $addon['quantity']);
                }

                $lineTotal = round(((float) $ci->unit_price * (int) $ci->quantity) + $addOnsSum, 2);

                $ci->update([
                    'add_ons_snapshot' => $addOnsSnapshot,
                    'line_total' => $lineTotal,
                ]);
            }
        });

        return $this->recalculateTotals($cart, null, true);
    }

    /**
     * Update quantity of a specific cart item.
     */
    public function updateQuantity(Cart $cart, string $cartItemId, int $newQuantity): Cart
    {
        $item = CartItem::where('cart_id', $cart->id)->find($cartItemId);

        if (! $item) {
            throw new \InvalidArgumentException('Cart item not found.');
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

        return $this->recalculateTotals($cart, null, true);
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

        return $this->recalculateTotals($cart, null, true);
    }

    /**
     * Recalculate cart totals, checking area-based delivery zones for exact fee calculation.
     */
    public function recalculateTotals(Cart $cart, ?string $specifiedArea = null, bool $incrementVersion = false): Cart
    {
        $cart->load(['items', 'business', 'customer', 'conversation.customer']);

        $subtotal = round((float) $cart->items->sum('line_total'), 2);

        $areaString = $specifiedArea
            ?: ($cart->customer?->delivery_address ?: $cart->customer?->address ?: $cart->customer?->delivery_area ?: $cart->customer?->area)
            ?: ($cart->conversation?->customer?->delivery_address ?: $cart->conversation?->customer?->address ?: $cart->conversation?->customer?->delivery_area ?: $cart->conversation?->customer?->area)
            ?: ($cart->conversation?->metadata['delivery_address'] ?? null);

        $deliveryQuote = $cart->business
            ? app(DeliveryZoneService::class)->quote($cart->business, $areaString)
            : ['fee' => null, 'status' => 'not_configured'];

        $resolvedFee = $deliveryQuote['fee'];
        $feeForTotal = $resolvedFee !== null ? (float) $resolvedFee : 0.00;
        $total = max(0.00, round($subtotal + $feeForTotal - (float) $cart->discount, 2));

        $newSubtotal = $subtotal;
        $newDeliveryFee = $resolvedFee !== null ? (float) $resolvedFee : 0.00;
        $newTotal = $total;

        $hasMaterialChange = (round((float) $cart->subtotal, 2) !== round($newSubtotal, 2))
            || (round((float) $cart->delivery_fee, 2) !== round($newDeliveryFee, 2))
            || (round((float) $cart->total, 2) !== round($newTotal, 2));

        $newVersion = ($incrementVersion || $hasMaterialChange) ? ((int) $cart->version + 1) : (int) $cart->version;

        $cart->update([
            'subtotal' => $newSubtotal,
            'delivery_fee' => $newDeliveryFee,
            'total' => $newTotal,
            'version' => $newVersion,
        ]);

        return $cart->fresh(['items.menuItem', 'items.variant', 'business']);
    }

    /**
     * Resolve exact delivery fee by delegating strictly to canonical DeliveryZoneService.
     */
    public function resolveDeliveryFee(Business $business, ?string $areaString = null): ?float
    {
        $quote = app(DeliveryZoneService::class)->quote($business, $areaString);

        if (isset($quote['is_eligible']) && $quote['is_eligible'] === false) {
            return null;
        }

        return $quote['fee'];
    }

    /**
     * Format cart into clean, authoritative structure for AI & frontend.
     */
    public function formatForAi(Cart $cart, ?string $areaOverride = null): array
    {
        $cart->loadMissing(['items.menuItem.addOns', 'items.variant', 'business', 'customer']);

        $items = $cart->items->map(function (CartItem $item) use ($cart) {
            $addOnNames = array_map(function ($a) {
                $qty = isset($a['quantity']) && (int) $a['quantity'] > 1 ? "{$a['quantity']}x " : '';
                $totalPrice = (float) ($a['price'] ?? 0) * (int) ($a['quantity'] ?? 1);

                return "{$qty}{$a['name']} (+Rs {$totalPrice})";
            }, $item->add_ons_snapshot ?? []);

            $selectedAddOns = array_map(function ($a) {
                return [
                    'id' => (string) ($a['id'] ?? ''),
                    'name' => (string) ($a['name'] ?? ''),
                    'price' => (float) ($a['price'] ?? 0),
                    'quantity' => (int) ($a['quantity'] ?? 1),
                ];
            }, $item->add_ons_snapshot ?? []);

            // Canonical available add-ons queried from current menu DB
            $availableAddOns = [];
            if ($item->menuItem && $item->menuItem->addOns) {
                $availableAddOns = $item->menuItem->addOns
                    ->filter(fn ($a) => (bool) $a->is_available && (string) $a->business_id === (string) $cart->business_id)
                    ->map(fn ($a) => [
                        'id' => (string) $a->id,
                        'name' => (string) $a->name,
                        'price' => (float) $a->price,
                    ])
                    ->values()
                    ->all();
            }

            $dealDetails = null;
            if (! empty($item->deal_snapshot)) {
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
                'is_deal' => ! empty($item->menu_deal_id),
                'name' => $item->item_name_snapshot,
                'variant' => $item->variant_name_snapshot,
                'add_ons' => $addOnNames,
                'selected_add_ons' => $selectedAddOns,
                'available_add_ons' => $availableAddOns,
                'deal_details' => $dealDetails,
                'unit_price' => (float) $item->unit_price,
                'quantity' => (int) $item->quantity,
                'line_total' => (float) $item->line_total,
                'special_instructions' => $item->special_instructions,
            ];
        })->values()->all();

        $areaString = ($areaOverride ?: $cart->customer?->delivery_address ?: $cart->customer?->address ?: $cart->customer?->delivery_area ?: $cart->customer?->area)
            ?: ($cart->conversation?->customer?->delivery_address ?: $cart->conversation?->customer?->address ?: $cart->conversation?->customer?->delivery_area ?: $cart->conversation?->customer?->area)
            ?: ($cart->conversation?->metadata['delivery_address'] ?? null);

        $hasArea = ! empty($areaString) && $areaString !== 'NOT_PROVIDED';

        $recentOrderData = null;
        if (count($items) === 0 && ! empty($cart->conversation_id)) {
            $recentOrder = RestaurantOrder::where('business_id', $cart->business_id)
                ->where('conversation_id', $cart->conversation_id)
                ->where('created_at', '>=', now()->subMinutes(60))
                ->latest('created_at')
                ->with('items')
                ->first();

            if ($recentOrder) {
                $orderItems = $recentOrder->items->map(fn ($i) => "{$i->quantity}x {$i->item_name_snapshot}")->implode(', ');
                $recentOrderData = [
                    'order_number' => $recentOrder->order_number,
                    'status' => $recentOrder->status,
                    'subtotal' => (float) $recentOrder->subtotal,
                    'delivery_fee' => (float) $recentOrder->delivery_fee,
                    'total' => (float) $recentOrder->total,
                    'items_summary' => $orderItems,
                    'note' => "Active cart is empty because Order {$recentOrder->order_number} was placed recently for Rs ".number_format($recentOrder->total, 0)." containing ({$orderItems}). If customer asks about their order or previous bill, reference this order.",
                ];
            }
        }

        $isEmpty = count($items) === 0;

        $deliveryQuote = $cart->business
            ? app(DeliveryZoneService::class)->quote($cart->business, $areaString)
            : ['fee' => null, 'status' => 'not_configured'];

        $canonicalFee = $deliveryQuote['fee'];
        $isFeeConfigured = $canonicalFee !== null;

        if (! $isFeeConfigured) {
            $deliveryInstruction = $hasArea
                ? "Delivery address/area is '{$areaString}', but delivery pricing is NOT CONFIGURED for this restaurant. Tell the customer that delivery pricing is not configured."
                : 'Customer delivery area/address NOT provided yet. Do NOT state a delivery fee or assumed total. Quote subtotal (Rs '.number_format($cart->subtotal, 0).') and ask customer for their delivery area/address.';
        } elseif ($canonicalFee === 0.0) {
            $deliveryInstruction = $hasArea
                ? "Delivery address/area is ALREADY KNOWN & SAVED: '{$areaString}' (Delivery is FREE - Rs 0). DO NOT ask the customer for their delivery area/address again."
                : 'Customer delivery area/address NOT provided yet. Delivery is configured as free (Rs 0). Quote subtotal (Rs '.number_format($cart->subtotal, 0).') and ask customer for their delivery address.';
        } else {
            $deliveryInstruction = $hasArea
                ? "Delivery address/area is ALREADY KNOWN & SAVED: '{$areaString}' (Delivery fee: Rs ".number_format($canonicalFee, 0).'). DO NOT ask the customer for their delivery area/address again.'
                : 'Customer delivery area/address NOT provided yet. Do NOT state a delivery fee or assumed total. Quote subtotal (Rs '.number_format($cart->subtotal, 0).') and ask customer for their delivery area/address.';
        }

        $displayTotal = (! $cart->exists || $areaOverride !== null)
            ? max(0.00, round((float) $cart->subtotal + ($canonicalFee !== null ? (float) $canonicalFee : 0.00) - (float) $cart->discount, 2))
            : (float) $cart->total;

        return [
            'cart_id' => $cart->id,
            'status' => $cart->status,
            'currency' => $cart->business?->currency ?? 'PKR',
            'is_empty' => $isEmpty,
            'empty_message' => $isEmpty ? 'Aap ki cart abhi khali hai. (The active cart is currently empty).' : null,
            'items_count' => count($items),
            'items' => $items,
            'subtotal' => (float) $cart->subtotal,
            'delivery_fee' => $canonicalFee,
            'delivery_fee_status' => $deliveryQuote['status'],
            'is_delivery_fee_calculated' => $hasArea && $isFeeConfigured,
            'is_delivery_fee_configured' => $isFeeConfigured,
            'customer_delivery_area' => $hasArea ? $areaString : 'NOT_PROVIDED',
            'customer_delivery_address' => $hasArea ? $areaString : null,
            'saved_delivery_address' => $hasArea ? $areaString : null,
            'has_saved_delivery_address' => $hasArea,
            'delivery_instruction' => $deliveryInstruction,
            'discount' => (float) $cart->discount,
            'total' => $displayTotal,
            'version' => (int) $cart->version,
            'recent_order' => $recentOrderData,
        ];
    }
}
