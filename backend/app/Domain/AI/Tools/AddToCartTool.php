<?php

namespace App\Domain\AI\Tools;

use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\MenuItem;

class AddToCartTool implements AiToolInterface
{
    public function __construct(
        private readonly RestaurantCartService $cartService
    ) {}

    public function getName(): string
    {
        return 'Add_To_Cart';
    }

    public function getDescription(): string
    {
        return 'Add an item from the menu to the active cart with quantity. Always provide the canonical item_id from Search_Catalog.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'item_id' => [
                    'type' => 'STRING',
                    'description' => 'The canonical menu item ID obtained from Search_Catalog, or item name.',
                ],
                'quantity' => [
                    'type' => 'INTEGER',
                    'description' => 'Quantity of the item to add (minimum 1). Defaults to 1.',
                ],
                'variant_id' => [
                    'type' => 'STRING',
                    'description' => 'Optional variant ID (UUID) or variant name from Search_Catalog for items with size/variant options (e.g. "Small", "Large", "Single", "Double").',
                ],
                'add_on_ids' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'STRING',
                    ],
                    'description' => 'Optional list of add-on IDs (UUIDs) or add-on names from Search_Catalog for extra add-ons/toppings (e.g. extra cheese, raita, sauce).',
                ],
                'add_ons' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'name' => ['type' => 'STRING'],
                            'quantity' => ['type' => 'INTEGER'],
                        ],
                    ],
                    'description' => 'Optional list of add-ons with independent quantities (e.g. [{"name": "Naan", "quantity": 4}, {"name": "Dip Sauce", "quantity": 2}]).',
                ],
                'special_instructions' => [
                    'type' => 'STRING',
                    'description' => 'Optional customer notes or special preparation instructions.',
                ],
            ],
            'required' => ['item_id'],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        $conversationId = $context['conversation_id'] ?? null;

        if (!$businessId || !$conversationId) {
            return ['error' => 'Missing business_id or conversation_id in tool context'];
        }

        $rawItemId = trim((string) ($args['item_id'] ?? ''));
        if (empty($rawItemId)) {
            return ['error' => 'item_id is required to add an item to cart.'];
        }

        $quantity = max((int) ($args['quantity'] ?? 1), 1);
        $instructions = isset($args['special_instructions']) ? trim((string) $args['special_instructions']) : null;

        // Resolve MenuItem authoritatively with variants and addOns
        $menuItem = MenuItem::where('business_id', $businessId)->with(['variants', 'addOns'])->find($rawItemId);
        if (!$menuItem) {
            $menuItem = MenuItem::where('business_id', $businessId)
                ->with(['variants', 'addOns'])
                ->where(function ($q) use ($rawItemId) {
                    $q->where('name', 'like', "%{$rawItemId}%")
                      ->orWhere('description', 'like', "%{$rawItemId}%");
                })
                ->first();
        }

        if (!$menuItem) {
            $dealExists = \App\Models\MenuDeal::where('business_id', $businessId)
                ->where(function ($q) use ($rawItemId) {
                    $q->where('id', $rawItemId)
                      ->orWhere('name', 'like', "%{$rawItemId}%");
                })
                ->first();

            if ($dealExists) {
                return [
                    'error' => "'{$dealExists->name}' is a combo deal, not an individual menu item. Please use the Add_Deal_To_Cart tool with deal_id to add deals to the cart.",
                ];
            }

            return [
                'error' => "Menu item '{$rawItemId}' does not exist on the menu. Please verify with Search_Catalog first.",
            ];
        }

        if (!$menuItem->is_available) {
            return [
                'error' => "Menu item '{$menuItem->name}' is currently sold out.",
            ];
        }

        // 1. Resolve Variant & Enforce Selection Requirement
        $availableVariants = $menuItem->variants ?? collect();
        $rawVariantId = !empty($args['variant_id']) ? trim((string) $args['variant_id']) : null;
        $resolvedVariantId = null;
        $resolvedVariantName = null;

        // If item has more than one variant and no variant was specified, require clarification
        if ($availableVariants->count() > 1 && empty($rawVariantId)) {
            $variantOptions = $availableVariants->map(function ($v) use ($menuItem) {
                $price = $v->price_override !== null ? (float) $v->price_override : (float) $menuItem->price;
                return [
                    'variant_id' => (string) $v->id,
                    'name' => $v->name,
                    'price' => $price,
                ];
            })->values()->all();

            $variantNames = $availableVariants->pluck('name')->implode(', ');

            return [
                'clarification_required' => true,
                'error' => 'VARIANT_SELECTION_REQUIRED',
                'message' => "'{$menuItem->name}' has multiple sizes/variants ({$variantNames}). Please ask customer which variant they prefer before adding to cart.",
                'menu_item_id' => (string) $menuItem->id,
                'item_name' => (string) $menuItem->name,
                'available_variants' => $variantOptions,
            ];
        }

        if (!empty($rawVariantId)) {
            $matchedVariant = $menuItem->variants->firstWhere('id', $rawVariantId)
                ?? $menuItem->variants->first(fn($v) => mb_strtolower($v->name) === mb_strtolower($rawVariantId));

            if (!$matchedVariant) {
                $availableVariantsList = $menuItem->variants->isEmpty()
                    ? 'None'
                    : $menuItem->variants->pluck('name')->implode(', ');
                return [
                    'error' => "Requested variant '{$rawVariantId}' is not valid for '{$menuItem->name}'. Available options: {$availableVariantsList}.",
                ];
            }

            $resolvedVariantId = (string) $matchedVariant->id;
            $resolvedVariantName = $matchedVariant->name;
        }

        // 2. Resolve Add-ons
        $rawAddOns = !empty($args['add_ons']) && is_array($args['add_ons'])
            ? $args['add_ons']
            : (!empty($args['add_on_ids']) && is_array($args['add_on_ids']) ? $args['add_on_ids'] : []);

        $resolvedAddOnIds = [];
        $resolvedAddOnNames = [];

        if (!empty($rawAddOns)) {
            foreach ($rawAddOns as $rawAddOn) {
                $rawAddOnId = is_array($rawAddOn) ? ($rawAddOn['name'] ?? $rawAddOn['id'] ?? '') : (string) $rawAddOn;
                $rawAddOnId = trim($rawAddOnId);
                if (empty($rawAddOnId)) continue;

                $cleanId = trim($rawAddOnId);
                if (preg_match('/^(\d+)\s*x?\s+([a-zA-Z\x{0600}-\x{06FF}].+)$/u', $cleanId, $m)) {
                    $cleanId = trim($m[2]);
                }

                $matchedAddOn = $menuItem->addOns->firstWhere('id', $cleanId)
                    ?? $menuItem->addOns->first(fn($a) => (string)$a->id === (string)$cleanId)
                    ?? $menuItem->addOns->first(fn($a) => mb_strtolower($a->name) === mb_strtolower($cleanId))
                    ?? $menuItem->addOns->first(fn($a) => mb_stripos($a->name, $cleanId) !== false || mb_stripos($cleanId, $a->name) !== false);

                if (!$matchedAddOn) {
                    $availableAddOns = $menuItem->addOns->isEmpty()
                        ? 'None'
                        : $menuItem->addOns->pluck('name')->implode(', ');
                    return [
                        'error' => "Requested add-on '{$rawAddOnId}' is not valid for '{$menuItem->name}'. Available add-ons: {$availableAddOns}.",
                    ];
                }

                if (!$matchedAddOn->is_available) {
                    return [
                        'error' => "Add-on '{$matchedAddOn->name}' is currently unavailable.",
                    ];
                }

                if (is_array($rawAddOn)) {
                    $resolvedAddOnIds[] = array_merge($rawAddOn, ['id' => (string)$matchedAddOn->id, 'name' => $matchedAddOn->name]);
                } else {
                    $resolvedAddOnIds[] = (string) $matchedAddOn->id;
                }
                $resolvedAddOnNames[] = $matchedAddOn->name;
            }
        }

        try {
            $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);
            $cart = $this->cartService->addItem($cart, (string) $menuItem->id, $quantity, $resolvedVariantId, $resolvedAddOnIds, $instructions);
            $formatted = $this->cartService->formatForAi($cart);

            $newCartItem = $cart->items->first(function ($ci) use ($menuItem, $resolvedVariantId) {
                return $ci->menu_item_id === $menuItem->id && $ci->variant_id === $resolvedVariantId;
            });

            return array_merge([
                'success' => true,
                'added_item' => [
                    'cart_item_id' => (string) ($newCartItem?->id ?? ''),
                    'menu_item_id' => (string) $menuItem->id,
                    'name' => (string) $menuItem->name,
                    'variant' => $resolvedVariantName,
                    'add_ons' => $resolvedAddOnNames,
                    'quantity' => $quantity,
                    'unit_price' => (float) ($newCartItem?->unit_price ?? $menuItem->price),
                ],
            ], $formatted);
        } catch (\Throwable $e) {
            return [
                'error' => $e->getMessage(),
            ];
        }
    }
}
