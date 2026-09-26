<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Support\ApiResponse;
use App\Support\OrderTrackingToken;
use App\Support\TableToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class StorefrontController extends Controller
{
    private const DEFAULT_TABLE_ORDERING_SETTINGS = [
        'enabled' => false,
        'tables' => [],
        'require_customer_name' => false,
        'require_customer_phone' => false,
        'auto_confirm' => true,
    ];

    /**
     * Get the public storefront catalog (restaurant info, categories, items, and deals).
     */
    public function menu(string $slug): JsonResponse
    {
        $business = Business::where('slug', $slug)
            ->where('is_active', true)
            ->first();

        if (!$business) {
            return ApiResponse::error('NOT_FOUND', 'Restaurant not found or inactive', 404);
        }

        $profileService = app(\App\Services\BusinessProfileService::class);
        $hoursService = app(\App\Services\BusinessOperatingHoursService::class);
        $paymentService = app(\App\Services\BusinessPaymentMethodService::class);

        $profile = $profileService->resolve($business);
        $hours = $hoursService->resolve($business);
        $payments = $paymentService->resolve($business);

        $meta = $business->metadata ?? [];
        $tableOrdering = $this->tableOrderingSettings($business);

        $bankMethod = collect($payments['methods'])->firstWhere('code', 'bank_transfer');
        $bankDetails = $bankMethod ? [
            'bankName' => $bankMethod['bank_name'] ?? null,
            'accountTitle' => $bankMethod['account_title'] ?? null,
            'accountNumber' => $bankMethod['account_number'] ?? null,
            'iban' => $bankMethod['iban'] ?? null,
        ] : null;

        // 1. Restaurant Summary (Canonical source of truth)
        $restaurant = [
            'id' => $business->id,
            'name' => $profile['name'],
            'slug' => $business->slug,
            'phone' => $profile['phone'] ?? $business->phone ?? '',
            'currency' => $profile['currency'],
            'currencyLabel' => $profile['currency'] === 'USD' ? '$' : 'Rs.',
            'address' => $profile['address'],
            'city' => $profile['city'],
            'area' => $profile['area'],
            'description' => $profile['description'],
            'rating' => isset($meta['rating']) && is_numeric($meta['rating']) ? (float) $meta['rating'] : 4.8,
            'isOpen' => $hours['is_open'],
            'operatingStatus' => $hours['status'],
            'activeIntervalStart' => $hours['active_interval_start'] ?? null,
            'activeIntervalEnd' => $hours['active_interval_end'] ?? null,
            'nextOpen' => $hours['next_open'] ?? null,
            'imageUrl' => $profile['logo_url'] ?? $meta['logo_url'] ?? $meta['banner_url'] ?? 'https://images.unsplash.com/photo-1513104890138-7c749659a591?auto=format&fit=crop&w=900&q=80',
            'heroImageUrl' => $meta['banner_url'] ?? $profile['logo_url'] ?? 'https://images.unsplash.com/photo-1513104890138-7c749659a591?auto=format&fit=crop&w=900&q=80',
            'deliveryFee' => $profile['delivery_fee'],
            'minOrder' => $profile['min_order'],
            'paymentMethods' => $payments['methods'],
            'paymentInstructions' => $payments['instructions'],
            'bankDetails' => $bankDetails,
            'tableOrderingEnabled' => (bool) ($tableOrdering['enabled'] ?? false),
        ];

        // 2. Categories with active item counts
        $categories = MenuCategory::where('business_id', $business->id)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        $activeCategoryIds = $categories->pluck('id')->all();

        // 3. Products with variants and addons (belonging to active categories)
        $items = MenuItem::where('business_id', $business->id)
            ->where('is_available', true)
            ->whereIn('category_id', $activeCategoryIds)
            ->with(['variants', 'addOns'])
            ->orderBy('sort_order')
            ->get();

        $categoryCounts = $items->groupBy('category_id')->map->count();

        $formattedCategories = $categories->map(function ($cat) use ($categoryCounts) {
            return [
                'id' => (string) $cat->id,
                'name' => $cat->name,
                'itemCount' => $categoryCounts->get($cat->id, 0),
            ];
        })->values();

        $formattedProducts = $items->map(function ($item) {
            $variantNames = $item->variants->pluck('name')->toArray();
            $variants = $item->variants->map(function ($v) use ($item) {
                return [
                    'id' => (string) $v->id,
                    'name' => $v->name,
                    'price' => (float) ($v->price_override ?? $item->price),
                ];
            })->values();

            $addOns = $item->addOns->where('is_available', true)->map(function ($a) {
                return [
                    'id' => (string) $a->id,
                    'name' => $a->name,
                    'price' => (float) $a->price,
                ];
            })->values();

            return [
                'id' => (string) $item->id,
                'categoryId' => (string) $item->category_id,
                'name' => $item->name,
                'description' => $item->description ?? '',
                'price' => (float) $item->price,
                'imageUrl' => $item->image_url ?: null,
                'badge' => $item->spice_level ? ucfirst($item->spice_level) : null,
                'variations' => !empty($variantNames) ? $variantNames : null,
                'variants' => $variants,
                'addOns' => $addOns,
            ];
        })->values();

        // 4. Deals (Only deals where is_available is true AND all bundled items are available)
        $deals = MenuDeal::where('business_id', $business->id)
            ->where('is_available', true)
            ->with('items.menuItem')
            ->get()
            ->filter(function ($deal) {
                // If any item in the deal is sold out / deleted / unavailable, exclude deal from storefront
                foreach ($deal->items as $di) {
                    if (!$di->menuItem || !$di->menuItem->is_available) {
                        return false;
                    }
                }
                return true;
            })
            ->map(function ($deal) {
                return [
                    'id' => (string) $deal->id,
                    'title' => $deal->name,
                    'description' => $deal->description ?? '',
                    'price' => (float) $deal->price,
                    'originalPrice' => $deal->original_price ? (float) $deal->original_price : null,
                    'badge' => $deal->group_name ?: 'Special Deal',
                    'imageUrl' => $deal->image_url ?? null,
                    'products' => $deal->items->map(function ($di) {
                        $baseName = (string) ($di->menuItem?->name ?? 'Menu Item');
                        $variantName = $di->special_instructions ? trim($di->special_instructions) : null;
                        $displayName = $variantName && !str_contains($baseName, "({$variantName})")
                            ? "{$baseName} ({$variantName})"
                            : $baseName;

                        return [
                            'id' => (string) $di->id,
                            'name' => $displayName,
                            'quantity' => (int) ($di->quantity ?? 1),
                        ];
                    })->values(),
                ];
            })->values();

        return ApiResponse::success([
            'restaurant' => $restaurant,
            'categories' => $formattedCategories,
            'products' => $formattedProducts,
            'deals' => $deals,
        ]);
    }

    /**
     * Place a dine-in order from the QR menu storefront.
     * Public endpoint — no auth required. Secured via HMAC table token.
     */
    public function placeOrder(Request $request, string $slug): JsonResponse
    {
        // 1. Validate input
        $validator = Validator::make($request->all(), [
            'table_number' => 'required|string|max:16',
            'token' => 'required|string|size:64',
            'items' => 'required|array|min:1',
            'items.*.menu_item_id' => 'nullable|uuid',
            'items.*.menu_deal_id' => 'nullable|uuid',
            'items.*.quantity' => 'required|integer|min:1|max:50',
            'items.*.variant_id' => 'nullable|uuid',
            'items.*.add_on_ids' => 'nullable|array',
            'items.*.add_on_ids.*' => 'uuid',
            'items.*.special_instructions' => 'nullable|string|max:500',
            'customer_name' => 'nullable|string|max:180',
            'customer_phone' => 'nullable|string|max:32',
            'notes' => 'nullable|string|max:1000',
            'payment_method' => 'nullable|string|max:50',
            'idempotency_key' => 'nullable|string|max:128',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', $validator->errors()->first(), 422);
        }

        $validated = $validator->validated();

        // Ensure each item specifies at least a menu_item_id or a menu_deal_id
        foreach ($validated['items'] as $idx => $cartItem) {
            if (empty($cartItem['menu_item_id']) && empty($cartItem['menu_deal_id'])) {
                return ApiResponse::error('VALIDATION_ERROR', "Item at index {$idx} must have either menu_item_id or menu_deal_id", 422);
            }
        }

        // 2. Resolve business
        $business = Business::where('slug', $slug)
            ->where('is_active', true)
            ->first();

        if (!$business) {
            return ApiResponse::error('NOT_FOUND', 'Restaurant not found or inactive', 404);
        }

        // 3. Check table ordering is enabled and enforce current server settings
        $tableOrdering = $this->tableOrderingSettings($business);
        if (!$tableOrdering['enabled']) {
            return ApiResponse::error('TABLE_ORDERING_DISABLED', 'Table ordering is not enabled for this restaurant', 403);
        }

        $customerName = trim((string) ($validated['customer_name'] ?? ''));
        $rawPhone = trim((string) ($validated['customer_phone'] ?? ''));
        $customerPhone = $rawPhone !== '' ? (\App\Support\PhoneNormalizer::normalize($rawPhone) ?? $rawPhone) : '';

        if ($tableOrdering['require_customer_name'] && $customerName === '') {
            return ApiResponse::error('CUSTOMER_NAME_REQUIRED', 'Customer name is required for table ordering', 422);
        }

        if ($tableOrdering['require_customer_phone'] && $customerPhone === '') {
            return ApiResponse::error('CUSTOMER_PHONE_REQUIRED', 'Customer phone is required for table ordering', 422);
        }

        $validated['customer_name'] = $customerName !== '' ? $customerName : null;
        $validated['customer_phone'] = $customerPhone !== '' ? $customerPhone : null;

        // 4. Verify table number is in configured tables list
        $configuredTables = $tableOrdering['tables'] ?? [];
        if (!empty($configuredTables) && !in_array($validated['table_number'], array_map('strval', $configuredTables))) {
            return ApiResponse::error('INVALID_TABLE', 'This table number is not configured', 400);
        }

        // 5. Verify HMAC token
        $tokenVersion = $this->tableTokenVersion($tableOrdering, $validated['table_number']);
        if (!TableToken::verify($validated['token'], $business->id, $validated['table_number'], $tokenVersion)) {
            return ApiResponse::error('INVALID_TOKEN', 'Invalid or tampered table token', 403);
        }

        // Validate payment method against business configuration
        $paymentMethod = $validated['payment_method'] ?? 'cod';
        try {
            $resolvedPayment = app(\App\Services\BusinessPaymentMethodService::class)->validateForOrder($business, $paymentMethod);
            $paymentMethod = $resolvedPayment['method'] ?? $resolvedPayment['code'] ?? $paymentMethod;
        } catch (\Throwable $e) {
            // For dine-in table ordering, if payment settings are not explicitly configured, default to table COD
            if ($paymentMethod === 'cod' && empty($business->metadata['payment_settings'])) {
                $paymentMethod = 'cod';
            } else {
                return ApiResponse::error('PAYMENT_METHOD_INVALID', $e->getMessage(), 422);
            }
        }

        // Dine-In table orders only support Cash / Pay at Table (receipt verification flow is not supported for Dine-In)
        if ($paymentMethod !== 'cod') {
            return ApiResponse::error('PAYMENT_METHOD_INVALID', 'Dine-in table orders only support Cash / Pay at Table (COD).', 422);
        }

        // 6. Build order atomically
        $wasIdempotentRetry = false;
        $trackingToken = null;
        $orderService = app(RestaurantOrderService::class);
        $order = DB::transaction(function () use ($business, $validated, $paymentMethod, $orderService, &$wasIdempotentRetry, &$trackingToken) {
                $business = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();

                if (!empty($validated['idempotency_key'])) {
                    $existing = RestaurantOrder::where('business_id', $business->id)
                        ->where('idempotency_key', $validated['idempotency_key'])
                        ->with('items')
                        ->first();

                    if ($existing) {
                        $wasIdempotentRetry = true;
                        if ($existing->encrypted_tracking_token) {
                            try {
                                $trackingToken = \Illuminate\Support\Facades\Crypt::decryptString($existing->encrypted_tracking_token);
                            } catch (\Throwable $e) {
                                $trackingToken = null;
                            }
                        }
                        return $existing;
                    }
                }

                // Resolve or create guest customer
                $customerId = $this->resolveGuestCustomer(
                    $business->id,
                    $validated['customer_name'] ?? null,
                    $validated['customer_phone'] ?? null,
                    $validated['table_number']
                );

                // Validate and price all items from DB
                $orderItems = [];
                $subtotal = 0;

                foreach ($validated['items'] as $cartItem) {
                    if (!empty($cartItem['menu_deal_id'])) {
                        $deal = MenuDeal::where('id', $cartItem['menu_deal_id'])
                            ->where('business_id', $business->id)
                            ->where('is_available', true)
                            ->with('items')
                            ->first();

                        if (!$deal) {
                            throw new \InvalidArgumentException("Deal not found or unavailable: {$cartItem['menu_deal_id']}");
                        }

                        $dealPrice = (float) $deal->price;
                        $lineTotal = $dealPrice * (int) $cartItem['quantity'];
                        $subtotal += $lineTotal;

                        $orderItems[] = [
                            'menu_item_id' => null,
                            'menu_deal_id' => $deal->id,
                            'item_name_snapshot' => $deal->name,
                            'unit_price' => $dealPrice,
                            'quantity' => (int) $cartItem['quantity'],
                            'variant_name_snapshot' => null,
                            'variant_price_adjustment' => 0,
                            'add_ons_snapshot' => null,
                            'deal_snapshot' => [
                                'id' => $deal->id,
                                'name' => $deal->name,
                                'price' => $dealPrice,
                                'items' => $deal->items->map(fn($di) => [
                                    'item_name' => $di->item_name,
                                    'quantity' => (int) ($di->quantity ?? 1),
                                ])->values()->all(),
                            ],
                            'special_instructions' => $cartItem['special_instructions'] ?? null,
                            'line_total' => $lineTotal,
                        ];
                        continue;
                    }

                    $menuItem = MenuItem::where('id', $cartItem['menu_item_id'])
                        ->where('business_id', $business->id)
                        ->where('is_available', true)
                        ->first();

                    if (!$menuItem) {
                        throw new \InvalidArgumentException("Item not found or unavailable: {$cartItem['menu_item_id']}");
                    }

                    $unitPrice = (float) $menuItem->price;
                    $variantName = null;
                    $variantAdj = 0;

                    // Resolve variant
                    if (!empty($cartItem['variant_id'])) {
                        $variant = $menuItem->variants()->where('id', $cartItem['variant_id'])->first();
                        if (!$variant) {
                            throw new \InvalidArgumentException("Variant {$cartItem['variant_id']} does not belong to menu item {$cartItem['menu_item_id']}");
                        }
                        $variantName = $variant->name;
                        // If variant has a price_override, use it as the base price
                        if ($variant->price_override !== null && (float) $variant->price_override > 0) {
                            $unitPrice = (float) $variant->price_override;
                        }
                        $variantAdj = (float) ($variant->price_adjustment ?? 0);
                    }

                    // Resolve add-ons snapshot if present (legacy standalone add-ons deferred in Menu audit)
                    $addOnsSnapshot = [];
                    $addOnsTotal = 0;
                    if (!empty($cartItem['add_on_ids'])) {
                        $addOns = $menuItem->addOns()
                            ->whereIn('id', $cartItem['add_on_ids'])
                            ->where('is_available', true)
                            ->get();

                        foreach ($addOns as $addOn) {
                            $addOnsSnapshot[] = [
                                'id' => $addOn->id,
                                'name' => $addOn->name,
                                'price' => (float) $addOn->price,
                            ];
                            $addOnsTotal += (float) $addOn->price;
                        }
                    }

                    $effectivePrice = $unitPrice + $variantAdj + $addOnsTotal;
                    $lineTotal = $effectivePrice * (int) $cartItem['quantity'];
                    $subtotal += $lineTotal;

                    $orderItems[] = [
                        'menu_item_id' => $menuItem->id,
                        'menu_deal_id' => null,
                        'item_name_snapshot' => $menuItem->name,
                        'unit_price' => $effectivePrice,
                        'quantity' => (int) $cartItem['quantity'],
                        'variant_name_snapshot' => $variantName,
                        'variant_price_adjustment' => $variantAdj,
                        'add_ons_snapshot' => !empty($addOnsSnapshot) ? $addOnsSnapshot : null,
                        'deal_snapshot' => null,
                        'special_instructions' => $cartItem['special_instructions'] ?? null,
                        'line_total' => $lineTotal,
                    ];
                }

                $orderNumber = $orderService->generateOrderNumber($business->id);
                $trackingCredential = OrderTrackingToken::issue();
                $trackingToken = $trackingCredential['plain'];
                $encryptedTrackingToken = \Illuminate\Support\Facades\Crypt::encryptString($trackingCredential['plain']);

                // Dine-in = no delivery fee
                $autoConfirm = (bool) (($business->metadata ?? [])['table_ordering']['auto_confirm'] ?? true);

                $order = RestaurantOrder::create([
                    'business_id' => $business->id,
                    'order_number' => $orderNumber,
                    'customer_id' => $customerId,
                    'conversation_id' => null,
                    'status' => $autoConfirm ? 'confirmed' : 'new',
                    'fulfillment_type' => 'dine_in',
                    'table_number' => $validated['table_number'],
                    'delivery_address' => null,
                    'area' => null,
                    'subtotal' => $subtotal,
                    'delivery_fee' => 0,
                    'discount' => 0,
                    'total' => $subtotal,
                    'payment_method' => $paymentMethod,
                    'payment_status' => 'pending',
                    'source' => 'qr_menu',
                    'idempotency_key' => $validated['idempotency_key'] ?? null,
                    'tracking_token_hash' => $trackingCredential['hash'],
                    'encrypted_tracking_token' => $encryptedTrackingToken,
                    'notes' => $validated['notes'] ?? null,
                    'placed_at' => now(),
                ]);

                // Create order items
                foreach ($orderItems as $itemData) {
                    RestaurantOrderItem::create(array_merge($itemData, [
                        'restaurant_order_id' => $order->id,
                    ]));
                }

                // Update customer stats
                if ($customerId) {
                    $cust = Customer::find($customerId);
                    if ($cust) {
                        \App\Domain\Restaurant\Services\CustomerMetricsService::recalculate($cust);
                    }
                }

                return $order;
            });

        $order->load('items');

        return ApiResponse::success(
            $this->transformPublicOrder($order, $trackingToken),
            [],
            $wasIdempotentRetry ? 200 : 201
        );
    }

    /**
     * Get order status by ID (public, no auth).
     */
    public function orderStatus(Request $request, string $orderId): JsonResponse
    {
        $trackingToken = (string) ($request->header('X-Order-Tracking-Token') ?: $request->query('token', ''));
        $order = RestaurantOrder::where('id', $orderId)
            ->where('source', 'qr_menu')
            ->with('items')
            ->first();

        if (!$order || !OrderTrackingToken::matches($trackingToken, $order->tracking_token_hash)) {
            return ApiResponse::error('NOT_FOUND', 'Order not found', 404);
        }

        return ApiResponse::success($this->transformPublicTrackingOrder($order));
    }

    /**
     * Get table ordering settings and generate QR tokens for a business.
     * This is an authenticated endpoint for the dashboard.
     */
    public function tableSettings(Request $request): JsonResponse
    {
        $business = $request->attributes->get('business') ?? \App\Domain\MultiTenancy\CurrentBusinessResolver::get();
        if (!$business) {
            return ApiResponse::error('NO_BUSINESS', 'Business context required', 403);
        }

        $tableOrdering = $this->tableOrderingSettings($business);

        // Generate tokens for each configured table
        $tables = [];
        foreach (($tableOrdering['tables'] ?? []) as $tableNum) {
            $tableStr = (string) $tableNum;
            $tokenVersion = $this->tableTokenVersion($tableOrdering, $tableStr);
            $tables[] = [
                'number' => $tableStr,
                'token' => TableToken::generate($business->id, $tableStr, $tokenVersion),
                'url' => url("/") . "?restaurant={$business->slug}&table={$tableStr}&token=" . TableToken::generate($business->id, $tableStr, $tokenVersion),
            ];
        }

        return ApiResponse::success([
            'enabled' => (bool) ($tableOrdering['enabled'] ?? false),
            'tables' => $tables,
            'require_customer_name' => (bool) ($tableOrdering['require_customer_name'] ?? false),
            'require_customer_phone' => (bool) ($tableOrdering['require_customer_phone'] ?? false),
            'auto_confirm' => (bool) ($tableOrdering['auto_confirm'] ?? true),
            'business_slug' => $business->slug,
            'business_name' => $business->name,
        ]);
    }

    /**
     * Update table ordering settings.
     * Authenticated endpoint for dashboard.
     */
    public function updateTableSettings(Request $request): JsonResponse
    {
        $business = $request->attributes->get('business') ?? \App\Domain\MultiTenancy\CurrentBusinessResolver::get();
        if (!$business) {
            return ApiResponse::error('NO_BUSINESS', 'Business context required', 403);
        }

        $validator = Validator::make($request->all(), [
            'enabled' => 'required|boolean',
            'tables' => 'present|array',
            'tables.*' => 'required|string|max:16',
            'require_customer_name' => 'nullable|boolean',
            'require_customer_phone' => 'nullable|boolean',
            'auto_confirm' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', $validator->errors()->first(), 422);
        }

        $validated = $validator->validated();
        $updated = DB::transaction(function () use ($business, $validated) {
            $business = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
            $existingSettings = $this->tableOrderingSettings($business);
            $existingTables = array_map('strval', $existingSettings['tables'] ?? []);
            $existingVersions = is_array($existingSettings['token_versions'] ?? null)
                ? $existingSettings['token_versions']
                : [];
            $meta = $business->metadata ?? [];

            $cleanTables = array_values(array_unique(array_filter(
                array_map('strval', $validated['tables'] ?? []),
                fn($t) => trim($t) !== ''
            )));

            $tokenVersions = [];
            foreach ($cleanTables as $tableNumber) {
                $currentVersion = max(1, (int) ($existingVersions[$tableNumber] ?? 1));
                $tokenVersions[$tableNumber] = in_array($tableNumber, $existingTables, true)
                    ? $currentVersion
                    : (array_key_exists($tableNumber, $existingVersions) ? $currentVersion + 1 : 1);
            }

            foreach ($existingTables as $tableNumber) {
                if (!in_array($tableNumber, $cleanTables, true)) {
                    $tokenVersions[$tableNumber] = max(1, (int) ($existingVersions[$tableNumber] ?? 1)) + 1;
                }
            }

            $meta['table_ordering'] = [
                'enabled' => (bool) $validated['enabled'],
                'tables' => $cleanTables,
                'token_versions' => $tokenVersions,
                'require_customer_name' => (bool) ($validated['require_customer_name'] ?? false),
                'require_customer_phone' => (bool) ($validated['require_customer_phone'] ?? false),
                'auto_confirm' => (bool) ($validated['auto_confirm'] ?? true),
            ];

            $business->update(['metadata' => $meta]);

            return [$business, $meta['table_ordering']];
        });

        [$business, $tableOrdering] = $updated;
        $cleanTables = $tableOrdering['tables'];

        // Generate updated tokens for response
        $tables = [];
        foreach ($cleanTables as $tableNum) {
            $tableStr = (string) $tableNum;
            $tokenVersion = $this->tableTokenVersion($tableOrdering, $tableStr);
            $tables[] = [
                'number' => $tableStr,
                'token' => TableToken::generate($business->id, $tableStr, $tokenVersion),
                'url' => url("/") . "?restaurant={$business->slug}&table={$tableStr}&token=" . TableToken::generate($business->id, $tableStr, $tokenVersion),
            ];
        }

        return ApiResponse::success([
            'enabled' => (bool) $tableOrdering['enabled'],
            'tables' => $tables,
            'message' => 'Table ordering settings updated successfully',
        ]);
    }

    public function rotateTableToken(Request $request, string $tableNumber): JsonResponse
    {
        $business = $request->attributes->get('business') ?? \App\Domain\MultiTenancy\CurrentBusinessResolver::get();
        if (!$business) {
            return ApiResponse::error('NO_BUSINESS', 'Business context required', 403);
        }

        try {
            [$business, $token] = DB::transaction(function () use ($business, $tableNumber) {
                $business = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
                $tableOrdering = $this->tableOrderingSettings($business);
                $configuredTables = array_map('strval', $tableOrdering['tables'] ?? []);

                if (!in_array($tableNumber, $configuredTables, true)) {
                    throw new \InvalidArgumentException('INVALID_TABLE: This table number is not configured');
                }

                $meta = $business->metadata ?? [];
                $versions = is_array($tableOrdering['token_versions'] ?? null)
                    ? $tableOrdering['token_versions']
                    : [];
                $nextVersion = $this->tableTokenVersion($tableOrdering, $tableNumber) + 1;
                $versions[$tableNumber] = $nextVersion;
                $meta['table_ordering']['token_versions'] = $versions;
                $business->update(['metadata' => $meta]);

                $token = TableToken::generate($business->id, $tableNumber, $nextVersion);

                return [$business, $token];
            });
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error('INVALID_TABLE', 'This table number is not configured', 422);
        }

        return ApiResponse::success([
            'number' => $tableNumber,
            'token' => $token,
            'url' => url("/") . "?restaurant={$business->slug}&table={$tableNumber}&token={$token}",
        ]);
    }

    /**
     * Resolve or create a guest customer for dine-in orders.
     */
    private function resolveGuestCustomer(
        string $businessId,
        ?string $name,
        ?string $phone,
        string $tableNumber
    ): string {
        $normalizedPhone = $phone ? (\App\Support\PhoneNormalizer::normalize($phone) ?? $phone) : null;

        // If phone provided, try to find existing customer
        if ($normalizedPhone) {
            $customer = Customer::where('business_id', $businessId)
                ->where('phone', $normalizedPhone)
                ->first();

            if ($customer) {
                // Update name if provided and missing
                if ($name && !$customer->name) {
                    $customer->update(['name' => $name]);
                }
                return $customer->id;
            }
        }

        // Create guest customer
        $guestName = $name ?: "Table {$tableNumber} Guest";
        $guestPhone = $normalizedPhone ?: 'table-' . $tableNumber . '-' . substr(str_replace('-', '', (string) Str::uuid()), 0, 16);

        $customer = Customer::create([
            'business_id' => $businessId,
            'name' => $guestName,
            'phone' => $guestPhone,
            'notes' => "Dine-in guest, Table {$tableNumber}",
        ]);

        return $customer->id;
    }

    private function tableOrderingSettings(Business $business): array
    {
        $configured = data_get($business->metadata ?? [], 'table_ordering', []);

        return array_merge(
            self::DEFAULT_TABLE_ORDERING_SETTINGS,
            is_array($configured) ? $configured : []
        );
    }

    private function tableTokenVersion(array $tableOrdering, string $tableNumber): int
    {
        return max(1, (int) (($tableOrdering['token_versions'] ?? [])[$tableNumber] ?? 1));
    }

    /**
     * Transform order for public (customer-facing) response.
     */
    private function transformPublicOrder(RestaurantOrder $order, ?string $trackingToken = null): array
    {
        $response = [
            'id' => $order->id,
            'orderNumber' => $order->order_number,
            'status' => $order->status,
            'tableNumber' => $order->table_number,
            'items' => $order->items->map(function ($item) {
                return [
                    'name' => $item->item_name_snapshot,
                    'quantity' => (int) $item->quantity,
                    'unitPrice' => (float) $item->unit_price,
                    'lineTotal' => (float) $item->line_total,
                    'variant' => $item->variant_name_snapshot,
                    'addOns' => $item->add_ons_snapshot ?? [],
                    'specialInstructions' => $item->special_instructions,
                ];
            })->values()->all(),
            'subtotal' => (float) $order->subtotal,
            'total' => (float) $order->total,
            'paymentMethod' => $order->payment_method,
            'placedAt' => $order->placed_at?->toIso8601String(),
            'createdAt' => $order->created_at?->toIso8601String(),
        ];

        if ($trackingToken !== null) {
            $response['trackingToken'] = $trackingToken;
        }

        return $response;
    }

    private function transformPublicTrackingOrder(RestaurantOrder $order): array
    {
        return [
            'orderNumber' => $order->order_number,
            'status' => $order->status,
            'fulfillmentType' => $order->fulfillment_type,
            'tableNumber' => $order->table_number,
            'items' => $order->items->map(function ($item) {
                return [
                    'name' => $item->item_name_snapshot,
                    'quantity' => (int) $item->quantity,
                    'unitPrice' => (float) $item->unit_price,
                    'lineTotal' => (float) $item->line_total,
                    'variant' => $item->variant_name_snapshot,
                    'addOns' => $item->add_ons_snapshot ?? [],
                ];
            })->values()->all(),
            'subtotal' => (float) $order->subtotal,
            'total' => (float) $order->total,
            'placedAt' => $order->placed_at?->toIso8601String(),
            'createdAt' => $order->created_at?->toIso8601String(),
        ];
    }
}
