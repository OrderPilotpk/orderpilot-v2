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
use App\Support\ApiResponse;
use App\Support\TableToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class StorefrontController extends Controller
{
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
        $tableOrdering = $meta['table_ordering'] ?? [];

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
            'bankDetails' => $meta['bank_details'] ?? [
                'bankName' => 'Meezan Bank',
                'accountTitle' => $business->name,
                'accountNumber' => '0217-0104567890',
                'iban' => 'PK15MEZN0002170104567890',
            ],
            'tableOrderingEnabled' => (bool) ($tableOrdering['enabled'] ?? false),
        ];

        // 2. Categories with active item counts
        $categories = MenuCategory::where('business_id', $business->id)
            ->orderBy('sort_order')
            ->get();

        // 3. Products with variants and addons
        $items = MenuItem::where('business_id', $business->id)
            ->where('is_available', true)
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

        // 4. Deals
        $deals = MenuDeal::where('business_id', $business->id)
            ->where('is_available', true)
            ->with('items')
            ->get()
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
                        return [
                            'id' => (string) $di->id,
                            'name' => $di->item_name,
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
            'items.*.menu_item_id' => 'required|uuid',
            'items.*.quantity' => 'required|integer|min:1|max:50',
            'items.*.variant_id' => 'nullable|uuid',
            'items.*.add_on_ids' => 'nullable|array',
            'items.*.add_on_ids.*' => 'uuid',
            'items.*.special_instructions' => 'nullable|string|max:500',
            'customer_name' => 'nullable|string|max:180',
            'customer_phone' => 'nullable|string|max:32',
            'notes' => 'nullable|string|max:1000',
            'payment_method' => 'nullable|string|in:cod,card',
            'idempotency_key' => 'nullable|string|max:128',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', $validator->errors()->first(), 422);
        }

        $validated = $validator->validated();

        // 2. Resolve business
        $business = Business::where('slug', $slug)
            ->where('is_active', true)
            ->first();

        if (!$business) {
            return ApiResponse::error('NOT_FOUND', 'Restaurant not found or inactive', 404);
        }

        // 3. Check table ordering is enabled
        $tableOrdering = ($business->metadata ?? [])['table_ordering'] ?? [];
        if (empty($tableOrdering['enabled'])) {
            return ApiResponse::error('TABLE_ORDERING_DISABLED', 'Table ordering is not enabled for this restaurant', 403);
        }

        // 4. Verify table number is in configured tables list
        $configuredTables = $tableOrdering['tables'] ?? [];
        if (!empty($configuredTables) && !in_array($validated['table_number'], array_map('strval', $configuredTables))) {
            return ApiResponse::error('INVALID_TABLE', 'This table number is not configured', 400);
        }

        // 5. Verify HMAC token
        if (!TableToken::verify($validated['token'], $business->id, $validated['table_number'])) {
            return ApiResponse::error('INVALID_TOKEN', 'Invalid or tampered table token', 403);
        }

        // 6. Idempotency check
        if (!empty($validated['idempotency_key'])) {
            $existing = RestaurantOrder::where('business_id', $business->id)
                ->where('idempotency_key', $validated['idempotency_key'])
                ->first();

            if ($existing) {
                return ApiResponse::success($this->transformPublicOrder($existing->load('items')));
            }
        }

        // 7. Build order atomically
        $order = DB::transaction(function () use ($business, $validated) {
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
                    if ($variant) {
                        $variantName = $variant->name;
                        // If variant has a price_override, use it as the base price
                        if ($variant->price_override && $variant->price_override > 0) {
                            $unitPrice = (float) $variant->price_override;
                        }
                        $variantAdj = (float) ($variant->price_adjustment ?? 0);
                    }
                }

                // Resolve add-ons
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
                    'item_name_snapshot' => $menuItem->name,
                    'unit_price' => $effectivePrice,
                    'quantity' => (int) $cartItem['quantity'],
                    'variant_name_snapshot' => $variantName,
                    'variant_price_adjustment' => $variantAdj,
                    'add_ons_snapshot' => !empty($addOnsSnapshot) ? $addOnsSnapshot : null,
                    'special_instructions' => $cartItem['special_instructions'] ?? null,
                    'line_total' => $lineTotal,
                ];
            }

            // Generate order number
            $count = RestaurantOrder::where('business_id', $business->id)->count() + 1;
            $orderNumber = 'OP-' . str_pad((string) $count, 4, '0', STR_PAD_LEFT);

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
                'payment_method' => $validated['payment_method'] ?? 'cod',
                'payment_status' => 'pending',
                'source' => 'qr_menu',
                'idempotency_key' => $validated['idempotency_key'] ?? null,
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
                Customer::where('id', $customerId)->increment('total_orders');
                Customer::where('id', $customerId)->update(['last_active_at' => now()]);
            }

            return $order;
        });

        $order->load('items');

        return ApiResponse::success($this->transformPublicOrder($order), [], 201);
    }

    /**
     * Get order status by ID (public, no auth).
     */
    public function orderStatus(string $orderId): JsonResponse
    {
        $order = RestaurantOrder::where('id', $orderId)
            ->where('source', 'qr_menu')
            ->with('items')
            ->first();

        if (!$order) {
            return ApiResponse::error('NOT_FOUND', 'Order not found', 404);
        }

        return ApiResponse::success($this->transformPublicOrder($order));
    }

    /**
     * Get table ordering settings and generate QR tokens for a business.
     * This is an authenticated endpoint for the dashboard.
     */
    public function tableSettings(Request $request): JsonResponse
    {
        $business = $request->attributes->get('business');
        if (!$business) {
            return ApiResponse::error('NO_BUSINESS', 'Business context required', 403);
        }

        $meta = $business->metadata ?? [];
        $tableOrdering = $meta['table_ordering'] ?? [
            'enabled' => false,
            'tables' => [],
            'require_customer_name' => false,
            'require_customer_phone' => false,
            'auto_confirm' => true,
        ];

        // Generate tokens for each configured table
        $tables = [];
        foreach (($tableOrdering['tables'] ?? []) as $tableNum) {
            $tableStr = (string) $tableNum;
            $tables[] = [
                'number' => $tableStr,
                'token' => TableToken::generate($business->id, $tableStr),
                'url' => url("/") . "?restaurant={$business->slug}&table={$tableStr}&token=" . TableToken::generate($business->id, $tableStr),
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
        $business = $request->attributes->get('business');
        if (!$business) {
            return ApiResponse::error('NO_BUSINESS', 'Business context required', 403);
        }

        $validator = Validator::make($request->all(), [
            'enabled' => 'required|boolean',
            'tables' => 'present|array',
            'tables.*' => 'nullable',
            'require_customer_name' => 'nullable|boolean',
            'require_customer_phone' => 'nullable|boolean',
            'auto_confirm' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', $validator->errors()->first(), 422);
        }

        $validated = $validator->validated();
        $meta = $business->metadata ?? [];

        $cleanTables = array_values(array_unique(array_filter(
            array_map('strval', $validated['tables'] ?? []),
            fn($t) => trim($t) !== ''
        )));

        $meta['table_ordering'] = [
            'enabled' => (bool) $validated['enabled'],
            'tables' => $cleanTables,
            'require_customer_name' => (bool) ($validated['require_customer_name'] ?? false),
            'require_customer_phone' => (bool) ($validated['require_customer_phone'] ?? false),
            'auto_confirm' => (bool) ($validated['auto_confirm'] ?? true),
        ];

        $business->update(['metadata' => $meta]);

        // Generate updated tokens for response
        $tables = [];
        foreach ($cleanTables as $tableNum) {
            $tableStr = (string) $tableNum;
            $tables[] = [
                'number' => $tableStr,
                'token' => TableToken::generate($business->id, $tableStr),
                'url' => url("/") . "?restaurant={$business->slug}&table={$tableStr}&token=" . TableToken::generate($business->id, $tableStr),
            ];
        }

        return ApiResponse::success([
            'enabled' => (bool) $meta['table_ordering']['enabled'],
            'tables' => $tables,
            'message' => 'Table ordering settings updated successfully',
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
        // If phone provided, try to find existing customer
        if ($phone) {
            $customer = Customer::where('business_id', $businessId)
                ->where('phone', $phone)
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
        $guestPhone = $phone ?: "table-{$tableNumber}-" . now()->format('YmdHis');

        $customer = Customer::create([
            'business_id' => $businessId,
            'name' => $guestName,
            'phone' => $guestPhone,
            'notes' => "Dine-in guest, Table {$tableNumber}",
        ]);

        return $customer->id;
    }

    /**
     * Transform order for public (customer-facing) response.
     */
    private function transformPublicOrder(RestaurantOrder $order): array
    {
        return [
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
    }
}
