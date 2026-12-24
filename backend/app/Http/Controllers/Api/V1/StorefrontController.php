<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Access\CommercialAccessLifecycle;
use App\Domain\CommercialBilling\Access\CommercialAccessPausedException;
use App\Domain\CommercialBilling\Access\CommercialAccessPolicySettings;
use App\Domain\CommercialBilling\CommercialOrderIntakeGuard;
use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\CommercialOrderRestrictedException;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\Restaurant\Services\DealListPrice;
use App\Domain\Restaurant\Services\CustomerMetricsService;
use App\Domain\Restaurant\Services\MenuCache;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Domain\Restaurant\Services\RestaurantTableSessionService;
use App\Domain\Restaurant\Services\RestaurantTableServiceRequestService;
use App\Domain\Restaurant\Services\RestaurantOrderChangeRequestService;
use App\Enums\BusinessMemberRole;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessStorefrontDomain;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Services\BusinessOperatingHoursService;
use App\Services\BusinessPaymentMethodService;
use App\Services\BusinessProfileService;
use App\Services\WebsiteSettingsService;
use App\Services\DeliveryZoneService;
use App\Services\StorefrontDomainProvisioningService;
use App\Services\StorefrontTenantResolver;
use App\Services\StorefrontUrlResolver;
use App\Services\TableOrderingAvailabilityService;
use App\Support\ApiResponse;
use App\Support\OrderTrackingToken;
use App\Support\PhoneNormalizer;
use App\Support\StorefrontHostname;
use App\Support\TableIdentifier;
use App\Support\TableToken;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class StorefrontController extends Controller
{
    private const CART_CHANGED_MESSAGE = 'One or more items changed since you opened the menu. Please review your cart.';

    public function __construct(
        private readonly StorefrontUrlResolver $storefrontUrlResolver,
        private readonly TableOrderingAvailabilityService $tableOrderingAvailability,
        private readonly StorefrontTenantResolver $storefrontTenantResolver,
        private readonly StorefrontDomainProvisioningService $domainProvisioningService,
    ) {
    }

    /** The preset reasons of the staff "reject order" dialog (OrderAlertCenter), written for the customer. */
    private const PUBLIC_CANCELLATION_REASONS = ['Item not available', 'Too busy right now', 'Restaurant is closed'];

    private const DEFAULT_TABLE_ORDERING_SETTINGS = [
        'enabled' => false,
        'tables' => [],
        'require_customer_name' => true,
        'require_customer_phone' => true,
        'auto_confirm' => true,
    ];

    /**
     * Get the public storefront catalog (restaurant info, categories, items, and deals).
     */
    public function resolveHost(Request $request): JsonResponse
    {
        $business = $this->storefrontTenantResolver->resolve($request);
        if (! $business) {
            return ApiResponse::error('NOT_FOUND', 'Restaurant not found or inactive', 404);
        }

        return ApiResponse::success(['slug' => $business->slug]);
    }

    public function menu(string $slug): JsonResponse
    {
        $business = $this->storefrontTenantResolver->resolve(request(), $slug);

        if (! $business) {
            return ApiResponse::error('NOT_FOUND', 'Restaurant not found or inactive', 404);
        }
        // Phase 7: a plan without the public page (for example WhatsApp-only) has no public page. The same answer as an unknown slug,
        // so nothing about the restaurant's plan is exposed. A lapsed subscription does not close it (the menu stays readable).
        if (app(BusinessAccessPolicy::class)->publicStorefrontClosed($business)) {
            return ApiResponse::error('NOT_FOUND', 'Restaurant not found or inactive', 404);
        }

        $profileService = app(BusinessProfileService::class);
        $hoursService = app(BusinessOperatingHoursService::class);
        $paymentService = app(BusinessPaymentMethodService::class);

        $profile = $profileService->resolve($business);
        $hours = $hoursService->resolve($business);
        // The web storefront sees only what the owner lets it sell online (the WhatsApp bot keeps using resolve()).
        $payments = $paymentService->resolveForWeb($business);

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
            'rating' => isset($meta['rating']) && is_numeric($meta['rating']) ? (float) $meta['rating'] : null,
            'isOpen' => $hours['is_open'],
            'operatingStatus' => $hours['status'],
            'activeIntervalStart' => $hours['active_interval_start'] ?? null,
            'activeIntervalEnd' => $hours['active_interval_end'] ?? null,
            'nextOpen' => $hours['next_open'] ?? null,
            'imageUrl' => $profile['logo_url'] ?? $meta['logo_url'] ?? $meta['banner_url'] ?? null,
            'heroImageUrl' => $meta['banner_url'] ?? $profile['logo_url'] ?? null,
            'deliveryFee' => $profile['delivery_fee'],
            'minOrder' => $profile['min_order'],
            'paymentMethods' => $payments['methods'],
            'paymentInstructions' => $payments['instructions'],
            'bankDetails' => $bankDetails,
            'webOnlinePayments' => BusinessPaymentMethodService::webOnlinePaymentsEnabled($business),
            'tableOrderingEnabled' => $this->tableOrderingAvailability->isAvailable($business, $tableOrdering) && (array_key_exists('dine_in_enabled', $meta) ? (bool) $meta['dine_in_enabled'] : true),
            'deliveryEnabled' => array_key_exists('delivery_enabled', $meta) ? (bool) $meta['delivery_enabled'] : true,
            'deliveryZones' => $this->publicDeliveryZones($meta['delivery_zones'] ?? null),
            'takeawayEnabled' => array_key_exists('takeaway_enabled', $meta)
                ? (bool) $meta['takeaway_enabled']
                : (array_key_exists('pickup_enabled', $meta) ? (bool) $meta['pickup_enabled'] : true),
        ];
        // Phase 7: the menu stays readable while online ordering is paused; the page can show a friendly message instead
        // of failing at checkout. No billing detail is exposed.
        $access = app(CommercialAccessLifecycle::class)->decide($business);
        // A channel the SuperAdmin charges also needs wallet funds for an order (BusinessAccessPolicy::channelStatus); a free channel
        // is never paused by an empty wallet. The guest only ever sees "paused", never why.
        $payg = app(BusinessAccessPolicy::class);
        $tableQrOpen = $payg->publicChannelOpen($business, CommercialAccessPolicySettings::CHANNEL_TABLE_QR, $access->channelOpen(CommercialAccessPolicySettings::CHANNEL_TABLE_QR));
        $tableQrOpen = $tableQrOpen && ! $payg->monthlyNewOrdersStopped($business);   // a lapsed monthly subscription pauses new table orders (open sessions can still settle)
        $webOpen = $payg->publicChannelOpen($business, CommercialAccessPolicySettings::CHANNEL_WEB, $access->channelOpen(CommercialAccessPolicySettings::CHANNEL_WEB))
            && $business->hasFeature('web_ordering');
        $restaurant['onlineOrdering'] = [
            'tableQr' => $tableQrOpen,
            'web' => $webOpen,
            'pausedMessage' => $tableQrOpen && $webOpen ? null : CommercialAccessPausedException::SAFE_MESSAGE,
        ];

        // 2-4. Categories, products and deals come from the shared menu cache; a menu change refreshes it.
        $catalog = MenuCache::remember($business->id, 'storefront', fn () => $this->buildMenuCatalog($business));

        // The menu is public and the same for everybody, so a browser may reuse it for a few seconds (back button, reload). Orders are
        // always checked on the server, so a menu that is 15 seconds old can never place a wrong order.
        return ApiResponse::success([
            'restaurant' => $restaurant,
            'categories' => $catalog['categories'],
            'products' => $catalog['products'],
            'deals' => $catalog['deals'],
        ] + app(WebsiteSettingsService::class)->publicPayload($business))->header('Cache-Control', 'public, max-age=15');
    }

    /**
     * The menu part of the storefront response: active categories with item counts, available products with
     * variants and add-ons, and deals whose items are all available. Cached per business by menu()
     * (about a dozen queries otherwise on every visit).
     *
     * @return array{categories: array, products: array, deals: array}
     */
    private function buildMenuCatalog(Business $business): array
    {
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
                'variations' => ! empty($variantNames) ? $variantNames : null,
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
                    if (! $di->menuItem || ! $di->menuItem->is_available) {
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
                        $displayName = $variantName && ! str_contains($baseName, "({$variantName})")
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

        return [
            'categories' => $formattedCategories->all(),
            'products' => $formattedProducts->all(),
            'deals' => $deals->all(),
        ];
    }

    /**
     * Validate a public table QR before the storefront enables dine-in ordering.
     */
    public function validateTableToken(Request $request, string $slug): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'table' => 'required|string|max:16',
            'table_token' => 'required|string|size:64',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('INVALID_TABLE_QR', 'This table QR is not valid.', 422);
        }

        $business = $this->storefrontTenantResolver->resolve($request, $slug);

        if (! $business) {
            return ApiResponse::error('INVALID_TABLE_QR', 'This table QR is not valid.', 404);
        }

        $validated = $validator->validated();
        if (! TableIdentifier::isValid($validated['table'])) {
            return ApiResponse::error('INVALID_TABLE_QR', 'This table QR is not valid.', 422);
        }
        $tableOrdering = $this->tableOrderingSettings($business);
        if (! $this->tableOrderingAvailability->isAvailable($business, $tableOrdering)
            || ! $this->hasCurrentTableToken(
                $business,
                $tableOrdering,
                $validated['table'],
                $validated['table_token']
            )) {
            return ApiResponse::error('INVALID_TABLE_QR', 'This table QR is not valid.', 422);
        }

        $meta = $business->metadata ?? [];
        $dineInEnabled = array_key_exists('dine_in_enabled', $meta) ? (bool) $meta['dine_in_enabled'] : true;
        if (! $dineInEnabled) {
            return ApiResponse::error('DINE_IN_DISABLED', 'Dine-in ordering is currently disabled for this restaurant.', 403);
        }

        return ApiResponse::success([
            'valid' => true,
            'table' => $validated['table'],
        ]);
    }

    /**
     * Place a dine-in order from the QR menu storefront.
     * Public endpoint — no auth required. Secured via HMAC table token.
     */
    public function placeOrder(Request $request, string $slug): JsonResponse
    {
        $maxOrderLines = (int) config('storefront.limits.max_order_lines', 50);
        $maxQuantityPerLine = (int) config('storefront.limits.max_quantity_per_line', 50);
        $maxAddOnsPerLine = (int) config('storefront.limits.max_add_ons_per_line', 20);

        // 1. Validate input
        $validator = Validator::make($request->all(), [
            'table_number' => 'required|string|max:16',
            'table_token' => 'nullable|string|size:64',
            'items' => ['required', 'array', 'min:1', 'max:'.$maxOrderLines],
            'items.*.menu_item_id' => 'nullable|uuid',
            'items.*.menu_deal_id' => 'nullable|uuid',
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.$maxQuantityPerLine],
            'items.*.variant_id' => 'nullable|uuid',
            'items.*.add_on_ids' => ['nullable', 'array', 'max:'.$maxAddOnsPerLine],
            'items.*.add_on_ids.*' => 'uuid',
            'items.*.expected_unit_price' => 'nullable|numeric|min:0',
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
        foreach ($validated['items'] as $idx => $cartItem) {
            if (! is_int($cartItem['quantity'])) {
                return ApiResponse::error('VALIDATION_ERROR', "Item at index {$idx} quantity must be an integer.", 422);
            }
        }
        if (! TableIdentifier::isValid($validated['table_number'])) {
            return ApiResponse::error('INVALID_TABLE', 'Use letters, numbers, hyphens, or underscores only.', 422);
        }

        // Ensure each item specifies at least a menu_item_id or a menu_deal_id
        foreach ($validated['items'] as $idx => $cartItem) {
            if (empty($cartItem['menu_item_id']) && empty($cartItem['menu_deal_id'])) {
                return ApiResponse::error('VALIDATION_ERROR', "Item at index {$idx} must have either menu_item_id or menu_deal_id", 422);
            }
            if (! empty($cartItem['menu_item_id']) && ! empty($cartItem['menu_deal_id'])) {
                return ApiResponse::error('VALIDATION_ERROR', "Item at index {$idx} must have exactly one of menu_item_id or menu_deal_id, not both", 422);
            }
        }

        // 2. Resolve business
        $business = $this->storefrontTenantResolver->resolve($request, $slug);

        if (! $business) {
            return ApiResponse::error('NOT_FOUND', 'Restaurant not found or inactive', 404);
        }

        // 3. Check table ordering is enabled and enforce current server settings
        $tableOrdering = $this->tableOrderingSettings($business);
        if (! $this->tableOrderingAvailability->isEntitled($business)) {
            return ApiResponse::error('TABLE_ORDERING_UNAVAILABLE', 'This table ordering link is not available.', 403);
        }
        if (! (bool) ($tableOrdering['enabled'] ?? false)) {
            return ApiResponse::error('TABLE_ORDERING_DISABLED', 'Table ordering is not enabled for this restaurant', 403);
        }

        $presentedTableSessionToken = $request->header('X-Table-Session-Token');
        $tableSessionService = app(RestaurantTableSessionService::class);
        $authorizedSession = null;
        if (is_string($presentedTableSessionToken) && $presentedTableSessionToken !== '') {
            $authorizedSession = $tableSessionService->findActive($business->id, $validated['table_number']);
            if (! $tableSessionService->validateCredential($authorizedSession, $presentedTableSessionToken, $business->id, $validated['table_number'])) {
                return ApiResponse::error('TABLE_SESSION_INVALID', 'This table visit is no longer active.', 403);
            }
            if (! $authorizedSession->primary_customer_id) {
                return ApiResponse::error('TABLE_SESSION_INVALID', 'This table visit cannot place additional orders.', 409);
            }
        }
        $isSupplementalOrder = $authorizedSession !== null;

        $customerName = trim((string) ($validated['customer_name'] ?? ''));
        $rawPhone = trim((string) ($validated['customer_phone'] ?? ''));
        $customerPhone = $rawPhone !== '' ? PhoneNormalizer::normalize($rawPhone) : null;

        if (! $isSupplementalOrder && $customerName === '') {
            return ApiResponse::error('CUSTOMER_NAME_REQUIRED', 'Customer name is required for table ordering', 422);
        }

        if (! $isSupplementalOrder && $customerPhone === null) {
            if ($rawPhone === '') {
                return ApiResponse::error('CUSTOMER_PHONE_REQUIRED', 'WhatsApp number is required for table ordering', 422);
            }

            return ApiResponse::error('CUSTOMER_PHONE_INVALID', 'Enter a valid WhatsApp number', 422);
        }

        $validated['customer_name'] = $isSupplementalOrder ? null : ($customerName !== '' ? $customerName : null);
        $validated['customer_phone'] = $isSupplementalOrder ? null : $customerPhone;

        // 4. Verify table number is in configured tables list
        $configuredTables = $tableOrdering['tables'] ?? [];
        if (! empty($configuredTables) && ! in_array($validated['table_number'], array_map('strval', $configuredTables))) {
            return ApiResponse::error('INVALID_TABLE', 'This table number is not configured', 400);
        }

        // 5. Verify HMAC token
        if (! $isSupplementalOrder && (empty($validated['table_token']) || ! $this->hasCurrentTableToken($business, $tableOrdering, $validated['table_number'], $validated['table_token']))) {
            return ApiResponse::error('INVALID_TOKEN', 'Invalid or tampered table token', 403);
        }

        // Validate payment method against business configuration
        $paymentMethod = $isSupplementalOrder ? 'cod' : ($validated['payment_method'] ?? 'cod');
        try {
            $resolvedPayment = app(BusinessPaymentMethodService::class)->validateForOrder($business, $paymentMethod);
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
        $tableSessionToken = null;
        $tableSession = null;
        $orderService = app(RestaurantOrderService::class);
        $intakeGuard = app(CommercialOrderIntakeGuard::class);
        try {
            $order = DB::transaction(function () use ($business, $validated, $paymentMethod, $orderService, $tableSessionService, $intakeGuard, $presentedTableSessionToken, $isSupplementalOrder, $authorizedSession, &$wasIdempotentRetry, &$trackingToken, &$tableSession, &$tableSessionToken) {
                $business = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
                $tableOrdering = $this->tableOrderingSettings($business);
                if (! $this->tableOrderingAvailability->isEntitled($business)) {
                    throw new \RuntimeException('TABLE_ORDERING_UNAVAILABLE');
                }
                if (! (bool) ($tableOrdering['enabled'] ?? false)) {
                    throw new \RuntimeException('TABLE_ORDERING_DISABLED');
                }

                if (! empty($validated['idempotency_key'])) {
                    $existing = RestaurantOrder::where('business_id', $business->id)
                        ->where('idempotency_key', $validated['idempotency_key'])
                        ->with(['items', 'tableSession'])
                        ->first();

                    if ($existing) {
                        $wasIdempotentRetry = true;
                        if ($existing->encrypted_tracking_token) {
                            try {
                                $trackingToken = Crypt::decryptString($existing->encrypted_tracking_token);
                            } catch (\Throwable $e) {
                                $trackingToken = null;
                            }
                        }
                        if ($existing->tableSession) {
                            $tableSession = $existing->tableSession;
                            $tableSessionToken = $tableSessionService->recoverToken($tableSession);
                        }

                        return $existing;
                    }
                }

                $meta = $business->metadata ?? [];
                $dineInEnabled = array_key_exists('dine_in_enabled', $meta) ? (bool) $meta['dine_in_enabled'] : true;
                if (! $dineInEnabled) {
                    throw new \RuntimeException('DINE_IN_DISABLED');
                }

                // Genuinely NEW order: assert commercial intake allowed
                $intakeGuard->assertIntakeAllowed($business, 'qr_menu');
                // Phase 7: the commercial access policy may pause new QR orders (enforce mode only; existing orders are unaffected).
                app(CommercialAccessLifecycle::class)->assertPublicOrderingAllowed($business, CommercialAccessPolicySettings::CHANNEL_TABLE_QR);

                // Validate and price all items from DB
                $orderItems = [];
                $subtotal = 0;

                foreach ($validated['items'] as $cartItem) {
                    if (! empty($cartItem['menu_deal_id'])) {
                        $deal = MenuDeal::where('id', $cartItem['menu_deal_id'])
                            ->where('business_id', $business->id)
                            ->where('is_available', true)
                            ->with(['items.menuItem', 'items.variant'])
                            ->first();

                        if (! $deal) {
                            throw new \InvalidArgumentException('DEAL_SELECTION_CHANGED');
                        }

                        if ($deal->items->isEmpty()) {
                            throw new \InvalidArgumentException('DEAL_SELECTION_CHANGED');
                        }

                        foreach ($deal->items as $dealItem) {
                            $component = $dealItem->menuItem;
                            if (! $component
                                || (string) $component->business_id !== (string) $business->id
                                || ! $component->is_available
                                || (int) $dealItem->quantity < 1
                            ) {
                                throw new \InvalidArgumentException('DEAL_SELECTION_CHANGED');
                            }

                            $componentVariants = $component->variants()->get();
                            if ($dealItem->variant_id) {
                                $variant = $dealItem->variant;
                                if (! $variant
                                    || (string) $variant->item_id !== (string) $component->id
                                    || (string) $variant->business_id !== (string) $business->id
                                ) {
                                    throw new \InvalidArgumentException('DEAL_SELECTION_CHANGED');
                                }
                            } elseif ($componentVariants->isNotEmpty()) {
                                throw new \InvalidArgumentException('DEAL_SELECTION_CHANGED');
                            }
                        }

                        $dealPrice = (float) $deal->price;
                        if (isset($cartItem['expected_unit_price']) && abs($dealPrice - (float) $cartItem['expected_unit_price']) > 0.005) {
                            throw new \InvalidArgumentException('CART_CHANGED');
                        }
                        $lineTotal = $dealPrice * (int) $cartItem['quantity'];
                        $subtotal += $lineTotal;

                        $orderItems[] = [
                            'menu_item_id' => null,
                            'menu_deal_id' => $deal->id,
                            'item_name_snapshot' => $deal->name,
                            'unit_price' => $dealPrice,
                            'list_price' => DealListPrice::unit($deal, $dealPrice),
                            'quantity' => (int) $cartItem['quantity'],
                            'variant_name_snapshot' => null,
                            'variant_price_adjustment' => 0,
                            'add_ons_snapshot' => null,
                            'deal_snapshot' => [
                                'id' => $deal->id,
                                'name' => $deal->name,
                                'price' => $dealPrice,
                                'items' => $deal->items->map(fn ($di) => [
                                    'item_name' => $di->menuItem?->name,
                                    'quantity' => (int) ($di->quantity ?? 1),
                                    'variant_name' => $di->variant?->name,
                                    'special_instructions' => $di->special_instructions,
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

                    if (! $menuItem) {
                        throw new \InvalidArgumentException("Item not found or unavailable: {$cartItem['menu_item_id']}");
                    }

                    $availableVariants = $menuItem->variants()->get();
                    if ($availableVariants->isNotEmpty() && empty($cartItem['variant_id'])) {
                        throw new \InvalidArgumentException("A variant is required for menu item {$cartItem['menu_item_id']}");
                    }

                    $unitPrice = (float) $menuItem->price;
                    $variantName = null;
                    $variantAdj = 0;

                    // Resolve variant
                    if (! empty($cartItem['variant_id'])) {
                        $variant = $availableVariants->firstWhere('id', $cartItem['variant_id']);
                        if (! $variant) {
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
                    $requestedAddOnIds = array_values($cartItem['add_on_ids'] ?? []);
                    if (count($requestedAddOnIds) !== count(array_unique($requestedAddOnIds))) {
                        throw new \InvalidArgumentException('ADD_ON_SELECTION_CHANGED');
                    }

                    if ($requestedAddOnIds !== []) {
                        $addOns = $menuItem->addOns()
                            ->whereIn('id', $requestedAddOnIds)
                            ->with('addonItem')
                            ->get();

                        if ($addOns->count() !== count($requestedAddOnIds) || $addOns->contains(fn ($addOn) => ! $addOn->is_available)) {
                            throw new \InvalidArgumentException('ADD_ON_SELECTION_CHANGED');
                        }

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
                    if (isset($cartItem['expected_unit_price']) && abs($effectivePrice - (float) $cartItem['expected_unit_price']) > 0.005) {
                        throw new \InvalidArgumentException('CART_CHANGED');
                    }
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
                        'add_ons_snapshot' => ! empty($addOnsSnapshot) ? $addOnsSnapshot : null,
                        'deal_snapshot' => null,
                        'special_instructions' => $cartItem['special_instructions'] ?? null,
                        'line_total' => $lineTotal,
                    ];
                }

                // Only create the guest customer after every catalog and price check passes.
                $customerId = $isSupplementalOrder
                    ? $authorizedSession->primary_customer_id
                    : $this->resolveGuestCustomer(
                        $business->id,
                        $validated['customer_name'] ?? null,
                        $validated['customer_phone'] ?? null,
                        $validated['table_number']
                    );

                $acquiredSession = $tableSessionService->acquireForOrder(
                    $business,
                    $validated['table_number'],
                    $customerId,
                    $presentedTableSessionToken
                );
                $tableSession = $acquiredSession['session'];
                $tableSessionToken = $acquiredSession['token'];

                $orderNumber = $orderService->generateOrderNumber($business->id);
                $trackingCredential = OrderTrackingToken::issue();
                $trackingToken = $trackingCredential['plain'];
                $encryptedTrackingToken = Crypt::encryptString($trackingCredential['plain']);

                // Table QR orders always require an operator to explicitly confirm them.
                $order = RestaurantOrder::create([
                    'business_id' => $business->id,
                    'commercial_model' => app(\App\Domain\CommercialBilling\BillingModeService::class)->modelOrNull((string) $business->id),
                    'order_number' => $orderNumber,
                    'customer_id' => $customerId,
                    'conversation_id' => null,
                    'status' => 'new',
                    'fulfillment_type' => 'dine_in',
                    'table_number' => $validated['table_number'],
                    'table_session_id' => $tableSession->id,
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

                // When the SuperAdmin charges dine-in for this restaurant, the commission is held now (supplemental orders of an
                // open table visit included). A wallet that cannot cover it refuses the order as "online ordering paused".
                $orderService->holdCommissionForPublicOrder($order);

                // Update customer stats
                if ($customerId) {
                    $cust = Customer::find($customerId);
                    if ($cust) {
                        CustomerMetricsService::recalculate($cust);
                    }
                }

                return $order;
            });
        } catch (\RuntimeException $e) {
            if ($e instanceof CommercialAccessPausedException) {
                return $this->onlineOrderingPaused($business);
            }
            if ($e instanceof CommercialOrderRestrictedException || $e->getMessage() === CommercialOrderRestrictedException::ERROR_CODE || str_starts_with($e->getMessage(), CommercialOrderRestrictedException::ERROR_CODE)) {
                return ApiResponse::error(
                    CommercialOrderRestrictedException::ERROR_CODE,
                    CommercialOrderRestrictedException::SAFE_MESSAGE,
                    403
                );
            }
            if ($e->getMessage() === 'DINE_IN_DISABLED') {
                return ApiResponse::error('DINE_IN_DISABLED', 'Dine-in ordering is currently disabled for this restaurant.', 403);
            }
            if ($e->getMessage() === 'TABLE_ORDERING_UNAVAILABLE') {
                return ApiResponse::error('TABLE_ORDERING_UNAVAILABLE', 'This table ordering link is not available.', 403);
            }
            if ($e->getMessage() === 'TABLE_ORDERING_DISABLED') {
                return ApiResponse::error('TABLE_ORDERING_DISABLED', 'Table ordering is not enabled for this restaurant', 403);
            }
            if ($e->getMessage() === 'TABLE_SESSION_ACTIVE_REQUIRES_RESUME') {
                return ApiResponse::error('TABLE_SESSION_ACTIVE_REQUIRES_RESUME', 'This table already has an active visit. Resume the table session before placing another order.', 409);
            }
            if ($e->getMessage() === 'TABLE_SESSION_INVALID') {
                return ApiResponse::error('TABLE_SESSION_INVALID', 'This table visit is no longer active.', 403);
            }

            throw $e;
        } catch (\InvalidArgumentException $e) {
            $staleCartReasons = [
                'CART_CHANGED',
                'ADD_ON_SELECTION_CHANGED',
                'DEAL_SELECTION_CHANGED',
            ];
            if (in_array($e->getMessage(), $staleCartReasons, true)
                || str_starts_with($e->getMessage(), 'Item not found or unavailable:')
                || str_starts_with($e->getMessage(), 'Variant ')
                || str_starts_with($e->getMessage(), 'A variant is required')) {
                return ApiResponse::error('CART_CHANGED', self::CART_CHANGED_MESSAGE, 409);
            }

            throw $e;
        }

        $order->load('items');

        $response = $this->transformPublicOrder($order, $trackingToken);
        if ($tableSession && $tableSessionToken) {
            $response['tableSession'] = $this->transformPublicTableSession($tableSession, $tableSessionToken);
        }

        return ApiResponse::success(
            $response,
            [],
            $wasIdempotentRetry ? 200 : 201
        );
    }

    public function resolveTableSession(Request $request, string $slug): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'table_number' => 'required|string|max:16',
            'table_token' => 'required|string|size:64',
        ]);
        if ($validator->fails()) {
            return ApiResponse::error('INVALID_TABLE_QR', 'This table QR is not valid.', 422);
        }

        $business = $this->storefrontTenantResolver->resolve($request, $slug);
        $validated = $validator->validated();
        if (! $business || ! TableIdentifier::isValid($validated['table_number'])) {
            return ApiResponse::error('INVALID_TABLE_QR', 'This table QR is not valid.', 404);
        }

        $tableOrdering = $this->tableOrderingSettings($business);
        $configuredTables = array_map('strval', $tableOrdering['tables'] ?? []);
        if (! $this->tableOrderingAvailability->isAvailable($business, $tableOrdering)
            || ! in_array($validated['table_number'], $configuredTables, true)
            || ! $this->hasCurrentTableToken($business, $tableOrdering, $validated['table_number'], $validated['table_token'])) {
            return ApiResponse::error('INVALID_TABLE_QR', 'This table QR is not valid.', 422);
        }

        $service = app(RestaurantTableSessionService::class);
        $session = $service->findActive($business->id, $validated['table_number']);
        $authorized = $session && $service->validateCredential($session, $request->header('X-Table-Session-Token'), $business->id, $validated['table_number']);
        // A visit whose orders were all rejected or cancelled does not hold the table: the next party may order (the order closes it).
        if (! $session || (! $authorized && ! $service->holdsTable($session))) {
            return ApiResponse::success(['state' => 'available', 'tableNumber' => $validated['table_number']]);
        }

        if (! $authorized) {
            return ApiResponse::success(['state' => 'active_requires_recovery', 'tableNumber' => $validated['table_number']]);
        }

        return ApiResponse::success([
            'state' => 'active_authorized',
            'session' => [
                'id' => $session->id,
                'tableNumber' => $session->table_number,
                'status' => $session->status,
                'lastActivityAt' => $session->last_activity_at?->toISOString(),
            ],
        ]);
    }

    public function tableSessionHub(Request $request, string $slug): JsonResponse
    {
        $tableNumber = (string) $request->query('table_number', '');
        $business = $this->storefrontTenantResolver->resolve($request, $slug);
        if (! $business || ! TableIdentifier::isValid($tableNumber)) {
            return ApiResponse::error('NOT_FOUND', 'Table visit not found.', 404);
        }

        $service = app(RestaurantTableSessionService::class);
        $session = $service->findActive($business->id, $tableNumber);
        if (! $service->validateCredential($session, $request->header('X-Table-Session-Token'), $business->id, $tableNumber)) {
            return ApiResponse::error('NOT_FOUND', 'Table visit not found.', 404);
        }

        $orders = RestaurantOrder::where('business_id', $business->id)
            ->where('table_session_id', $session->id)
            ->with('items')
            ->orderBy('placed_at')
            ->orderBy('created_at')
            ->get();

        return ApiResponse::success([
            'session' => [
                'id' => $session->id,
                'tableNumber' => $session->table_number,
                'status' => $session->status,
                'openedAt' => $session->opened_at?->toIso8601String(),
                'lastActivityAt' => $session->last_activity_at?->toIso8601String(),
            ],
            'orders' => $orders->map(fn (RestaurantOrder $order) => $this->transformTableHubOrder($order))->values()->all(),
            'bill' => [
                'tableTotal' => (float) $orders->where('status', '!=', 'cancelled')->sum('total'),
                'amountPaid' => (float) $orders->where('status', '!=', 'cancelled')->where('payment_status', 'paid')->sum('total'),
                'amountDue' => (float) $orders->where('status', '!=', 'cancelled')->sum('total') - (float) $orders->where('status', '!=', 'cancelled')->where('payment_status', 'paid')->sum('total'),
            ],
            'requests' => $session->serviceRequests()->orderBy('requested_at')->get()->map(fn ($serviceRequest) => $this->transformPublicTableServiceRequest($serviceRequest))->values()->all(),
            'orderRequests' => $session->orderChangeRequests()->with('order')->orderBy('requested_at')->get()->map(fn ($item) => app(\App\Http\Controllers\Api\V1\RestaurantOrderChangeRequestController::class)->dto($item))->values()->all(),
        ]);
    }

    public function createOrderChangeRequest(Request $request, string $slug): JsonResponse
    {
        $validator = Validator::make($request->all(), ['table_number'=>'required|string|max:16','order_id'=>'required|uuid','type'=>'required|in:change_order,cancel_order','reason_code'=>'nullable|in:ordered_by_mistake,no_longer_needed,duplicate_order,other','customer_note'=>'nullable|string|max:300']);
        if ($validator->fails()) return ApiResponse::error('VALIDATION_ERROR','Please provide a valid order request.',422);
        $data=$validator->validated(); $data['customer_note']=isset($data['customer_note'])?trim($data['customer_note']):null;
        if($data['type']==='change_order' && mb_strlen((string)$data['customer_note'])<3)return ApiResponse::error('VALIDATION_ERROR','Please describe the change you need.',422);
        if($data['type']==='cancel_order' && empty($data['reason_code']))return ApiResponse::error('VALIDATION_ERROR','Please choose a cancellation reason.',422);
        $business=$this->storefrontTenantResolver->resolve($request,$slug); if(!$business||!TableIdentifier::isValid($data['table_number']))return ApiResponse::error('NOT_FOUND','Table visit not found.',404);
        $sessions=app(RestaurantTableSessionService::class); $session=$sessions->findActive($business->id,$data['table_number']); if(!$sessions->validateCredential($session,$request->header('X-Table-Session-Token'),$business->id,$data['table_number']))return ApiResponse::error('NOT_FOUND','Table visit not found.',404);
        $order=RestaurantOrder::where('business_id',$business->id)->where('id',$data['order_id'])->where('table_session_id',$session->id)->where('table_number',$session->table_number)->first();
        if(!$order)return ApiResponse::error('NOT_FOUND','Order not found.',404); if(in_array($order->status,['completed','cancelled'],true))return ApiResponse::error('ORDER_NOT_ELIGIBLE','This order can no longer accept requests.',422);
        $item=app(RestaurantOrderChangeRequestService::class)->createOrReturnActive($session,$order,$data['type'],$data['reason_code']??null,$data['customer_note']); $session->update(['last_activity_at'=>now()]); return ApiResponse::success(app(\App\Http\Controllers\Api\V1\RestaurantOrderChangeRequestController::class)->dto($item));
    }

    public function createTableServiceRequest(Request $request, string $slug): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'table_number' => 'required|string|max:16',
            'type' => 'required|string|in:call_waiter,request_bill',
            'reason' => 'nullable|string|in:general_assistance,water_cutlery,payment_help,other',
        ]);
        if ($validator->fails()) return ApiResponse::error('VALIDATION_ERROR', 'Please choose a valid table request.', 422);
        $validated = $validator->validated();
        if ($validated['type'] === 'call_waiter' && empty($validated['reason'])) return ApiResponse::error('VALIDATION_ERROR', 'Please choose a reason for calling staff.', 422);
        if ($validated['type'] === 'request_bill') $validated['reason'] = null;

        $business = $this->storefrontTenantResolver->resolve($request, $slug);
        if (! $business || ! TableIdentifier::isValid($validated['table_number'])) return ApiResponse::error('NOT_FOUND', 'Table visit not found.', 404);
        $sessionService = app(RestaurantTableSessionService::class);
        $session = $sessionService->findActive($business->id, $validated['table_number']);
        if (! $sessionService->validateCredential($session, $request->header('X-Table-Session-Token'), $business->id, $validated['table_number'])) return ApiResponse::error('NOT_FOUND', 'Table visit not found.', 404);
        $serviceRequest = app(RestaurantTableServiceRequestService::class)->createOrReturn($session, $validated['type'], $validated['reason'] ?? null);
        $session->update(['last_activity_at' => now()]);
        return ApiResponse::success($this->transformPublicTableServiceRequest($serviceRequest));
    }

    /**
     * Get order status by ID (public, no auth).
     */
    public function orderStatus(Request $request, string $orderId): JsonResponse
    {
        // Order ids are UUIDs. A malformed id (typo, truncated link) must answer 404 like any unknown order, not reach PostgreSQL,
        // which rejects it with a uuid syntax error (a 500 and a false alert in the logs).
        if (! \Illuminate\Support\Str::isUuid($orderId)) {
            return ApiResponse::error('NOT_FOUND', 'Order not found', 404);
        }

        $trackingToken = (string) $request->header('X-Order-Tracking-Token', '');
        $order = RestaurantOrder::where('id', $orderId)
            ->whereIn('source', ['qr_menu', 'web'])
            ->with('items')
            ->first();

        if (! $order || ! OrderTrackingToken::matches($trackingToken, $order->tracking_token_hash)) {
            return ApiResponse::error('NOT_FOUND', 'Order not found', 404);
        }

        return ApiResponse::success($this->transformPublicTrackingOrder($order));
    }

    /** Public delivery quote for a resolved storefront tenant. */
    public function deliveryQuote(Request $request, string $slug): JsonResponse
    {
        $validator = Validator::make($request->all(), ['delivery_address' => 'required|string|max:500', 'area' => 'nullable|string|max:180']);
        if ($validator->fails()) return ApiResponse::error('VALIDATION_ERROR', $validator->errors()->first(), 422);
        $business = $this->storefrontTenantResolver->resolve($request, $slug);
        if (! $business) return ApiResponse::error('NOT_FOUND', 'Restaurant not found or inactive', 404);
        $input = $validator->validated();
        $quote = app(DeliveryZoneService::class)->quote($business, $input['delivery_address'], $input['area'] ?? null);
        if ($quote['fee'] === null) {
            return ApiResponse::error('DELIVERY_UNAVAILABLE', 'This address is outside the restaurant delivery area.', 422);
        }
        return ApiResponse::success(['deliverable' => true, 'fee' => (float) $quote['fee'], 'area' => $quote['matched_zone_name'], 'minimumOrder' => $quote['min_order']]);
    }

    /**
     * Direct web ordering deliberately does not share the QR/table entry point.
     * It retains the same authoritative catalog, idempotency, tracking and billing contracts.
     */
    public function placeWebOrder(Request $request, string $slug): JsonResponse
    {
        $maxLines = (int) config('storefront.limits.max_order_lines', 50);
        $maxQuantity = (int) config('storefront.limits.max_quantity_per_line', 50);
        $maxAddOns = (int) config('storefront.limits.max_add_ons_per_line', 20);
        $validator = Validator::make($request->all(), [
            'fulfillment_type' => 'required|in:delivery,pickup', 'items' => ['required','array','min:1','max:'.$maxLines],
            'items.*.menu_item_id' => 'nullable|uuid', 'items.*.menu_deal_id' => 'nullable|uuid',
            'items.*.quantity' => ['required','integer','min:1','max:'.$maxQuantity], 'items.*.variant_id' => 'nullable|uuid',
            'items.*.add_on_ids' => ['nullable','array','max:'.$maxAddOns], 'items.*.add_on_ids.*' => 'uuid',
            'items.*.expected_unit_price' => 'nullable|numeric|min:0', 'items.*.special_instructions' => 'nullable|string|max:500',
            'customer_name' => 'required|string|max:180', 'customer_phone' => 'required|string|max:32',
            'delivery_address' => 'nullable|string|max:500', 'area' => 'nullable|string|max:180',
            'payment_method' => 'required|string|max:50', 'notes' => 'nullable|string|max:1000', 'idempotency_key' => 'nullable|string|max:128',
        ]);
        if ($validator->fails()) return ApiResponse::error('VALIDATION_ERROR', $validator->errors()->first(), 422);
        $data = $validator->validated();
        foreach ($data['items'] as $item) {
            if (empty($item['menu_item_id']) && empty($item['menu_deal_id'])) return ApiResponse::error('VALIDATION_ERROR', 'Each item must identify a menu item or deal.', 422);
            if (! empty($item['menu_item_id']) && ! empty($item['menu_deal_id'])) return ApiResponse::error('VALIDATION_ERROR', 'Each item must be either a menu item or a deal, not both.', 422);
        }
        if ($data['fulfillment_type'] === 'delivery' && trim((string) ($data['delivery_address'] ?? '')) === '') return ApiResponse::error('DELIVERY_ADDRESS_REQUIRED', 'Delivery address is required.', 422);
        $business = $this->storefrontTenantResolver->resolve($request, $slug);
        if (! $business) return ApiResponse::error('NOT_FOUND', 'Restaurant not found or inactive', 404);
        if (! app(BusinessOperatingHoursService::class)->resolve($business)['is_open']) return ApiResponse::error('RESTAURANT_CLOSED', 'This restaurant is currently closed.', 422);
        $phone = PhoneNormalizer::normalize(trim($data['customer_phone']));
        if (! $phone) return ApiResponse::error('CUSTOMER_PHONE_INVALID', 'Enter a valid phone number.', 422);
        try { $payment = app(BusinessPaymentMethodService::class)->validateForOrder($business, $data['payment_method']); }
        catch (\InvalidArgumentException $e) { return ApiResponse::error('PAYMENT_METHOD_INVALID', 'This payment method is unavailable.', 422); }
        // Web orders take cash on delivery/pickup, or a manual online method (JazzCash, EasyPaisa, bank transfer) while the owner
        // allows online payments on the web. An online order starts exactly like a WhatsApp one: awaiting_receipt.
        $needsReceipt = (bool) ($payment['requires_receipt'] ?? false);
        if ($needsReceipt && ! BusinessPaymentMethodService::webOnlinePaymentsEnabled($business)) return ApiResponse::error('PAYMENT_METHOD_INVALID', 'Online payment is not available for web orders at this restaurant. Please choose cash.', 422);
        if (! $needsReceipt && ($payment['method'] ?? '') !== 'cod') return ApiResponse::error('PAYMENT_METHOD_INVALID', 'This payment method is unavailable for web ordering.', 422);
        try {
            $retry = false; $token = null;
            $order = DB::transaction(function () use ($business, $data, $phone, $payment, $needsReceipt, &$retry, &$token) {
                $business = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
                if (!empty($data['idempotency_key']) && ($existing = RestaurantOrder::where('business_id',$business->id)->where('idempotency_key',$data['idempotency_key'])->with('items')->first())) {
                    $retry = true; $token = $existing->encrypted_tracking_token ? Crypt::decryptString($existing->encrypted_tracking_token) : null; return $existing;
                }
                // Plan / platform entitlement for NEW web orders only (a retry of an accepted order returned above; tracking never lands here).
                if (! $business->hasFeature('web_ordering')) {
                    throw new CommercialAccessPausedException(CommercialAccessPolicySettings::CHANNEL_WEB);
                }
                $meta = $business->metadata ?? [];
                if ($data['fulfillment_type'] === 'delivery') {
                    $enabled = array_key_exists('delivery_enabled', $meta) ? (bool) $meta['delivery_enabled'] : true;
                    if (! $enabled) {
                        throw new \InvalidArgumentException('DELIVERY_DISABLED');
                    }
                } elseif (in_array($data['fulfillment_type'], ['pickup', 'takeaway'], true)) {
                    $enabled = array_key_exists('takeaway_enabled', $meta)
                        ? (bool) $meta['takeaway_enabled']
                        : (array_key_exists('pickup_enabled', $meta) ? (bool) $meta['pickup_enabled'] : true);
                    if (! $enabled) {
                        throw new \InvalidArgumentException('TAKEAWAY_DISABLED');
                    }
                }
                app(CommercialOrderIntakeGuard::class)->assertIntakeAllowed($business, 'web');
                app(CommercialAccessLifecycle::class)->assertPublicOrderingAllowed($business, CommercialAccessPolicySettings::CHANNEL_WEB);
                $quote = ['fee' => 0, 'matched_zone_name' => null, 'min_order' => null];
                if ($data['fulfillment_type'] === 'delivery') {
                    $quote = app(DeliveryZoneService::class)->quote($business, $data['delivery_address'], $data['area'] ?? null);
                    if ($quote['fee'] === null || (isset($quote['is_eligible']) && $quote['is_eligible'] === false)) throw new \InvalidArgumentException('DELIVERY_UNAVAILABLE');
                }
                [$items, $subtotal] = $this->priceWebOrderItems($business, $data['items']);
                if ($quote['min_order'] !== null && $subtotal < (float) $quote['min_order']) throw new \InvalidArgumentException('MINIMUM_ORDER');
                $customer = Customer::firstOrNew(['business_id' => $business->id, 'phone' => $phone]);
                $customer->name = $customer->name ?: trim($data['customer_name']);
                if ($data['fulfillment_type'] === 'delivery') { $customer->delivery_address = trim($data['delivery_address']); $customer->delivery_area = $quote['matched_zone_name']; }
                $customer->save();
                $credential = OrderTrackingToken::issue(); $token = $credential['plain'];
                $order = RestaurantOrder::create(['business_id'=>$business->id,'commercial_model'=>app(\App\Domain\CommercialBilling\BillingModeService::class)->modelOrNull((string) $business->id),'order_number'=>app(RestaurantOrderService::class)->generateOrderNumber($business->id),'customer_id'=>$customer->id,'status'=>'new','fulfillment_type'=>$data['fulfillment_type'],'delivery_address'=>$data['fulfillment_type']==='delivery' ? trim($data['delivery_address']) : null,'area'=>$data['fulfillment_type']==='delivery' ? $quote['matched_zone_name'] : null,'subtotal'=>$subtotal,'delivery_fee'=>$data['fulfillment_type']==='delivery' ? (float)$quote['fee'] : 0,'discount'=>0,'total'=>$subtotal + ($data['fulfillment_type']==='delivery' ? (float)$quote['fee'] : 0),'payment_method'=>$payment['method'],'payment_status'=>$needsReceipt ? 'awaiting_receipt' : 'pending','source'=>'web','idempotency_key'=>$data['idempotency_key'] ?? null,'tracking_token_hash'=>$credential['hash'],'encrypted_tracking_token'=>Crypt::encryptString($token),'notes'=>$data['notes'] ?? null,'placed_at'=>now()]);
                foreach ($items as $item) RestaurantOrderItem::create($item + ['restaurant_order_id'=>$order->id]);
                app(RestaurantOrderService::class)->holdCommissionForPublicOrder($order); // only when the web channel is charged; paused when the wallet cannot cover it
                CustomerMetricsService::recalculate($customer); return $order;
            });
        } catch (CommercialOrderRestrictedException $e) { return ApiResponse::error(CommercialOrderRestrictedException::ERROR_CODE, CommercialOrderRestrictedException::SAFE_MESSAGE, 403); }
        catch (CommercialAccessPausedException $e) { return $this->onlineOrderingPaused($business); }
        catch (\InvalidArgumentException $e) {
            if ($e->getMessage() === 'DELIVERY_DISABLED') {
                return ApiResponse::error('DELIVERY_DISABLED', 'Delivery ordering is currently disabled for this restaurant.', 403);
            }
            if ($e->getMessage() === 'TAKEAWAY_DISABLED') {
                return ApiResponse::error('TAKEAWAY_DISABLED', 'Takeaway ordering is currently disabled for this restaurant.', 403);
            }
            return ApiResponse::error($e->getMessage() === 'MINIMUM_ORDER' ? 'MINIMUM_ORDER' : ($e->getMessage() === 'DELIVERY_UNAVAILABLE' ? 'DELIVERY_UNAVAILABLE' : 'CART_CHANGED'), $e->getMessage() === 'MINIMUM_ORDER' ? 'Minimum order amount has not been met.' : ($e->getMessage() === 'DELIVERY_UNAVAILABLE' ? 'Delivery pricing is not configured for this restaurant.' : self::CART_CHANGED_MESSAGE), $e->getMessage() === 'DELIVERY_UNAVAILABLE' ? 422 : 409);
        }
        $order->load('items', 'business');
        $created = $this->transformPublicOrder($order, $token);
        // Where to send the money, so the confirmation page can show it straight away (same shape as the status response).
        $created['paymentInstructions'] = app(BusinessPaymentMethodService::class)->paymentInstructionsForOrder($order);
        return ApiResponse::success($created, [], $retry ? 200 : 201);
    }

    /**
     * Customer uploads the payment receipt (screenshot or PDF) for their own web order, authorised only by the order's
     * tracking token. Same states as a WhatsApp receipt: awaiting_receipt or rejected -> verification_pending.
     */
    public function submitPaymentReceipt(Request $request, string $orderId): JsonResponse
    {
        $notFound = fn () => ApiResponse::error('NOT_FOUND', 'Order not found', 404);
        if (! \Illuminate\Support\Str::isUuid($orderId)) {
            return $notFound();
        }

        $trackingToken = (string) $request->header('X-Order-Tracking-Token', '');
        $order = RestaurantOrder::where('id', $orderId)->where('source', 'web')->first();
        if (! $order || ! OrderTrackingToken::matches($trackingToken, $order->tracking_token_hash)) {
            return $notFound();
        }

        if ($refusal = $this->receiptStateRefusal($order)) {
            return $refusal;
        }

        $file = $request->file('receipt');
        $invalid = fn (string $why) => ApiResponse::error('RECEIPT_INVALID_FILE', $why, 422);
        if (! $file instanceof \Illuminate\Http\UploadedFile || ! $file->isValid()) {
            return $invalid('Please attach your payment receipt as a JPG, PNG, WebP or PDF file up to 5 MB.');
        }
        $maxBytes = 5 * 1024 * 1024;
        if ((int) $file->getSize() > $maxBytes || (int) $file->getSize() === 0) {
            return $invalid('The receipt must be a non-empty file of at most 5 MB.');
        }
        if (! in_array(strtolower((string) $file->getClientOriginalExtension()), ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true)) {
            return $invalid('The receipt must be a JPG, PNG, WebP or PDF file.');
        }
        $bytes = (string) file_get_contents($file->getRealPath());
        $storage = app(\App\Services\PaymentReceiptStorageService::class);
        // The real content decides, never the extension or the browser-declared type.
        if (! in_array($storage->detectMimeFromSignature($bytes), \App\Services\PaymentReceiptStorageService::ALLOWED_MIME_TYPES, true)) {
            return $invalid('The receipt must be a JPG, PNG, WebP or PDF file.');
        }

        try {
            $stored = $storage->storeBytes($bytes, (string) $order->business_id, 'web_'.$order->id.'_'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(8)));
        } catch (\InvalidArgumentException $e) {
            return $invalid('The receipt must be a JPG, PNG, WebP or PDF file up to 5 MB.');
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Web receipt storage failed', ['order_id' => (string) $order->id, 'error' => class_basename($e)]);
            return ApiResponse::error('RECEIPT_STORAGE_FAILED', 'We could not save your receipt. Please try again.', 500);
        }

        $refusal = null;
        DB::transaction(function () use ($order, $stored, &$refusal) {
            $locked = RestaurantOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($refusal = $this->receiptStateRefusal($locked)) {
                return;
            }
            $locked->update([
                'payment_receipt_path' => $stored['path'],
                'payment_status' => 'verification_pending',
                'payment_rejection_reason' => null,
                'payment_rejected_at' => null,
            ]);
            app(\App\Domain\Restaurant\Services\RestaurantOrderActionService::class)
                ->recordStatusEvent($locked, $locked->status, $locked->status, 'receipt_submitted', null, null, ['payment_status' => 'verification_pending', 'channel' => 'web']);
        });
        if ($refusal) {
            return $refusal;
        }

        // `success` is kept alongside the usual `data` envelope because the storefront contract names it.
        return response()->json(['success' => true, 'data' => ['paymentStatus' => 'verification_pending']]);
    }

    /** Why this order cannot take a receipt right now, or null when it can. */
    private function receiptStateRefusal(RestaurantOrder $order): ?JsonResponse
    {
        if (! BusinessPaymentMethodService::requiresReceipt($order->payment_method)) {
            return ApiResponse::error('RECEIPT_NOT_REQUIRED', 'This order is not paid online, so no receipt is needed.', 422);
        }
        if (! \App\Domain\Restaurant\Services\RestaurantOrderStateMachine::isActive((string) $order->status)) {
            return ApiResponse::error('ORDER_NOT_ACTIVE', 'This order is closed, so a receipt can no longer be sent.', 422);
        }

        return match ($order->payment_status) {
            'awaiting_receipt', 'rejected' => null,
            'verification_pending' => ApiResponse::error('RECEIPT_ALREADY_SUBMITTED', 'Your receipt was already sent and is being checked.', 422),
            'paid', 'verified' => ApiResponse::error('PAYMENT_ALREADY_VERIFIED', 'Your payment has already been confirmed.', 422),
            default => ApiResponse::error('RECEIPT_NOT_REQUIRED', 'A receipt cannot be sent for this order right now.', 422),
        };
    }

    /** @return array{0: array<int, array<string,mixed>>, 1: float} */
    private function priceWebOrderItems(Business $business, array $cartItems): array
    {
        $items = []; $subtotal = 0.0;
        foreach ($cartItems as $cart) {
            if (!empty($cart['menu_deal_id'])) {
                $deal = MenuDeal::where('id',$cart['menu_deal_id'])->where('business_id',$business->id)->where('is_available',true)->with(['items.menuItem','items.variant'])->first();
                if (!$deal || $deal->items->isEmpty()) throw new \InvalidArgumentException('CART_CHANGED');
                foreach ($deal->items as $dealItem) {
                    $component = $dealItem->menuItem;
                    if (!$component || (string) $component->business_id !== (string) $business->id || !$component->is_available || (int) $dealItem->quantity < 1) throw new \InvalidArgumentException('CART_CHANGED');
                    $variants = $component->variants()->get();
                    if ($dealItem->variant_id) {
                        $variant = $dealItem->variant;
                        if (!$variant || (string) $variant->item_id !== (string) $component->id || (string) $variant->business_id !== (string) $business->id) throw new \InvalidArgumentException('CART_CHANGED');
                    } elseif ($variants->isNotEmpty()) throw new \InvalidArgumentException('CART_CHANGED');
                }
                $price=(float)$deal->price; if (isset($cart['expected_unit_price']) && abs($price-(float)$cart['expected_unit_price'])>.005) throw new \InvalidArgumentException('CART_CHANGED');
                $line=$price*(int)$cart['quantity']; $subtotal+=$line;
                $items[]=['menu_item_id'=>null,'menu_deal_id'=>$deal->id,'item_name_snapshot'=>$deal->name,'unit_price'=>$price,'list_price'=>DealListPrice::unit($deal,$price),'quantity'=>(int)$cart['quantity'],'variant_name_snapshot'=>null,'variant_price_adjustment'=>0,'add_ons_snapshot'=>null,'deal_snapshot'=>['id'=>$deal->id,'name'=>$deal->name,'price'=>$price,'items'=>$deal->items->map(fn($di)=>['item_name'=>$di->menuItem?->name,'quantity'=>(int)($di->quantity??1),'variant_name'=>$di->variant?->name,'special_instructions'=>$di->special_instructions])->values()->all()],'special_instructions'=>$cart['special_instructions']??null,'line_total'=>$line]; continue;
            }
            $menu = MenuItem::where('id',$cart['menu_item_id'])->where('business_id',$business->id)->where('is_available',true)->first();
            if (!$menu) throw new \InvalidArgumentException('CART_CHANGED'); $variants=$menu->variants()->get();
            if ($variants->isNotEmpty() && empty($cart['variant_id'])) throw new \InvalidArgumentException('CART_CHANGED');
            $price=(float)$menu->price; $variantName=null; $adjustment=0.0;
            if (!empty($cart['variant_id'])) { $variant=$variants->firstWhere('id',$cart['variant_id']); if(!$variant) throw new \InvalidArgumentException('CART_CHANGED'); $variantName=$variant->name; $price=$variant->price_override !== null && (float)$variant->price_override>0 ? (float)$variant->price_override : $price; $adjustment=(float)($variant->price_adjustment??0); }
            $ids=array_values($cart['add_on_ids']??[]); if(count($ids)!==count(array_unique($ids))) throw new \InvalidArgumentException('CART_CHANGED'); $addons=[]; $addonTotal=0.0;
            if($ids){$rows=$menu->addOns()->whereIn('id',$ids)->get(); if($rows->count()!==count($ids)||$rows->contains(fn($a)=>!$a->is_available)) throw new \InvalidArgumentException('CART_CHANGED'); foreach($rows as $a){$addons[]=['id'=>$a->id,'name'=>$a->name,'price'=>(float)$a->price];$addonTotal+=(float)$a->price;}}
            $effective=$price+$adjustment+$addonTotal; if(isset($cart['expected_unit_price'])&&abs($effective-(float)$cart['expected_unit_price'])>.005) throw new \InvalidArgumentException('CART_CHANGED'); $line=$effective*(int)$cart['quantity'];$subtotal+=$line;
            $items[]=['menu_item_id'=>$menu->id,'menu_deal_id'=>null,'item_name_snapshot'=>$menu->name,'unit_price'=>$effective,'quantity'=>(int)$cart['quantity'],'variant_name_snapshot'=>$variantName,'variant_price_adjustment'=>$adjustment,'add_ons_snapshot'=>$addons?:null,'deal_snapshot'=>null,'special_instructions'=>$cart['special_instructions']??null,'line_total'=>$line];
        } return [$items,$subtotal];
    }

    /**
     * Get table ordering settings and generate QR tokens for a business.
     * This is an authenticated endpoint for the dashboard.
     */
    public function tableSettings(Request $request): JsonResponse
    {
        $business = $request->attributes->get('business') ?? CurrentBusinessResolver::get();
        if (! $business) {
            return ApiResponse::error('NO_BUSINESS', 'Business context required', 403);
        }

        $tableOrdering = $this->tableOrderingSettings($business);
        $tableOrderingAvailable = $this->tableOrderingAvailability->isAvailable($business, $tableOrdering);
        $canManageCredentials = $this->canManageTableCredentials($request);

        // The configured tables are always listed, also while table ordering is off or unavailable: an owner who switches it off
        // and on again must see (and save back) the same tables, so their printed QR codes keep working. QR credentials (token
        // and link) are only generated while the effective feature is available.
        $tables = [];
        try {
            foreach ($tableOrdering['tables'] ?? [] as $tableNum) {
                $tableStr = (string) $tableNum;
                if (! TableIdentifier::isValid($tableStr)) {
                    return ApiResponse::error('INVALID_TABLE_CONFIGURATION', 'A saved table identifier is invalid. Update the table configuration before generating QR codes.', 422);
                }
                $table = ['number' => $tableStr, 'persisted' => true, 'active' => $tableOrderingAvailable];
                if ($canManageCredentials && $tableOrderingAvailable) {
                    $tokenVersion = $this->tableTokenVersion($tableOrdering, $tableStr);
                    $tableToken = TableToken::generate($business->id, $tableStr, $tokenVersion);
                    $table['tableToken'] = $tableToken;
                    $table['url'] = $this->storefrontUrlResolver->tableQrUrl($business, $tableStr, $tableToken);
                }
                $tables[] = $table;
            }
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error('STOREFRONT_URL_UNAVAILABLE', 'A canonical storefront URL is not available for this restaurant.', 503);
        }

        return ApiResponse::success([
            'enabled' => (bool) ($tableOrdering['enabled'] ?? false),
            // Which layer makes table ordering unavailable (null while it is available): the UI says "not in your plan" only for
            // FEATURE_NOT_IN_PLAN and never for OWNER_SETTING_OFF.
            'unavailable_reason' => $this->tableOrderingAvailability->refusalCode($business, $tableOrdering),
            'tables' => $tables,
            'require_customer_name' => (bool) ($tableOrdering['require_customer_name'] ?? false),
            'require_customer_phone' => (bool) ($tableOrdering['require_customer_phone'] ?? false),
            'auto_confirm' => (bool) ($tableOrdering['auto_confirm'] ?? true),
            'can_manage_credentials' => $canManageCredentials,
            'business_slug' => $business->slug,
            'business_name' => $business->name,
        ]);
    }

    public function storefrontDomain(Request $request): JsonResponse
    {
        $business = $request->attributes->get('business') ?? CurrentBusinessResolver::get();
        if (! $business) {
            return ApiResponse::error('NO_BUSINESS', 'Business context required', 403);
        }

        $domain = BusinessStorefrontDomain::query()
            ->where('business_id', $business->id)
            ->where('is_primary', true)
            ->first();

        // Normal Settings GET must be fast and side-effect free.
        // It returns persisted state and does NOT perform outbound DNS or provider inspection.
        return ApiResponse::success($this->storefrontDomainPayload($business, $domain, $request, null));
    }

    public function updateStorefrontDomain(Request $request): JsonResponse
    {
        $business = $request->attributes->get('business') ?? CurrentBusinessResolver::get();
        if (! $business) {
            return ApiResponse::error('NO_BUSINESS', 'Business context required', 403);
        }

        $validator = Validator::make($request->all(), [
            'hostname' => ['nullable', 'string', 'max:253'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', $validator->errors()->first(), 422);
        }

        $hostname = trim((string) ($validator->validated()['hostname'] ?? ''));
        if ($hostname === '') {
            $currentPrimary = BusinessStorefrontDomain::query()
                ->where('business_id', $business->id)
                ->where('is_primary', true)
                ->first();
            if ($currentPrimary) {
                $this->domainProvisioningService->deactivate($currentPrimary);
            }
            return ApiResponse::success($this->storefrontDomainPayload($business, null, $request));
        }

        try {
            $domain = $this->domainProvisioningService->provision($business, $hostname);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error('INVALID_STOREFRONT_DOMAIN', $e->getMessage(), 422);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'DOMAIN_ALREADY_IN_USE') {
                return ApiResponse::error('DOMAIN_ALREADY_IN_USE', 'This domain is already connected to another restaurant.', 409);
            }
            throw $e;
        } catch (\Illuminate\Database\QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062 || str_contains(strtolower($e->getMessage()), 'unique')) {
                return ApiResponse::error('DOMAIN_ALREADY_IN_USE', 'This domain is already connected to another restaurant.', 409);
            }
            throw $e;
        }

        $diagnostics = $this->domainProvisioningService->diagnose($domain);
        return ApiResponse::success($this->storefrontDomainPayload($business, $domain, $request, $diagnostics));
    }

    public function verifyStorefrontDomain(Request $request): JsonResponse
    {
        $business = $request->attributes->get('business') ?? CurrentBusinessResolver::get();
        if (! $business) {
            return ApiResponse::error('NO_BUSINESS', 'Business context required', 403);
        }

        $domain = BusinessStorefrontDomain::query()
            ->where('business_id', $business->id)
            ->where('is_primary', true)
            ->first();
        if (! $domain) {
            return ApiResponse::error('DOMAIN_NOT_CONFIGURED', 'Add a custom domain before verifying it.', 422);
        }

        $diagnostics = $this->domainProvisioningService->verify($domain);
        $freshDomain = $domain->fresh();

        if ($diagnostics['status'] === BusinessStorefrontDomain::STATUS_ACTIVE) {
            return ApiResponse::success($this->storefrontDomainPayload($business, $freshDomain, $request, $diagnostics));
        }

        if (in_array($diagnostics['status'], [BusinessStorefrontDomain::STATUS_PENDING_CERTIFICATE, BusinessStorefrontDomain::STATUS_PENDING_DEPLOYMENT], true)) {
            // DNS verified! Cloud provisioning in progress
            return ApiResponse::success($this->storefrontDomainPayload($business, $freshDomain, $request, $diagnostics));
        }

        return ApiResponse::error(
            'DOMAIN_NOT_VERIFIED',
            $diagnostics['action_required'] ?: 'Domain verification pending. Point this hostname to the OrderPilot target and try again.',
            422,
            $diagnostics
        );
    }

    private function storefrontDomainPayload(Business $business, ?BusinessStorefrontDomain $domain, Request $request, ?array $diagnostics = null): array
    {
        $slug = strtolower(trim((string) $business->slug));
        $baseDomain = strtolower(trim((string) config('storefront.base_domain', 'orderpilot.pk')));
        $scheme = strtolower(trim((string) config('storefront.scheme', 'https')));
        $defaultUrl = "{$scheme}://{$slug}.{$baseDomain}";
        $canonicalUrl = $this->storefrontUrlResolver->baseUrl($business);
        $configuredDomain = $domain?->hostname;
        $dnsTarget = $domain?->dns_target ?: \App\Services\StorefrontDomainProvisioningService::resolveConfiguredTarget();

        $status = !$configuredDomain ? 'not_configured' : ($domain->status ?: ($domain->is_active ? 'active' : 'pending_dns'));
        $metadata = $domain?->provider_metadata ?? [];
        $certValidationRecord = $diagnostics['certificate_validation_record'] ?? ($metadata['certificate_validation_record'] ?? null);

        return [
            'default_url' => $defaultUrl,
            'canonical_url' => $canonicalUrl,
            'hostname' => $configuredDomain,
            'status' => $status,
            'is_verified' => (bool) ($domain?->is_verified ?? false),
            'is_active' => (bool) ($domain?->is_active ?? false),
            'is_primary' => (bool) ($domain?->is_primary ?? false),
            'verified_at' => $domain?->verified_at?->toISOString(),
            'last_checked_at' => $domain?->last_checked_at?->toISOString(),
            'dns_target' => $dnsTarget,
            'expected_dns_target' => $dnsTarget,
            'domain_ownership_status' => $domain?->domain_ownership_status,
            'certificate_status' => $domain?->certificate_status,
            'deployment_status' => $domain?->deployment_status,
            'certificate_validation_record' => $certValidationRecord,
            'provider_metadata' => $metadata,
            'last_error' => $domain?->last_error,
            'diagnostics' => $diagnostics,
            'can_manage' => $this->canManageTableCredentials($request),
        ];
    }

    /**
     * Update table ordering settings.
     * Authenticated endpoint for dashboard.
     */
    public function updateTableSettings(Request $request): JsonResponse
    {
        $business = $request->attributes->get('business') ?? CurrentBusinessResolver::get();
        if (! $business) {
            return ApiResponse::error('NO_BUSINESS', 'Business context required', 403);
        }

        $validator = Validator::make($request->all(), [
            'enabled' => 'required|boolean',
            'tables' => ['present', 'array', 'max:'.(int) config('storefront.limits.max_configured_tables', 100)],
            'tables.*' => 'required|string|max:16',
            'require_customer_name' => 'nullable|boolean',
            'require_customer_phone' => 'nullable|boolean',
            'auto_confirm' => 'nullable|boolean',
            // Removing saved tables revokes their printed QR codes, so it must be asked for explicitly (never a side effect).
            'confirm_table_removal' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', $validator->errors()->first(), 422);
        }

        $validated = $validator->validated();
        $existingSettings = $this->tableOrderingSettings($business);
        if ($validated['enabled'] && ! $this->tableOrderingAvailability->isAvailable(
            $business,
            array_merge($existingSettings, ['enabled' => true])
        )) {
            return ApiResponse::error('TABLE_ORDERING_UNAVAILABLE', 'Table ordering is not available for this restaurant.', 403);
        }

        $removedTables = [];
        try {
            $updated = DB::transaction(function () use ($business, $validated, &$removedTables) {
                $business = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
                $existingSettings = $this->tableOrderingSettings($business);
                if ($validated['enabled'] && ! $this->tableOrderingAvailability->isAvailable(
                    $business,
                    array_merge($existingSettings, ['enabled' => true])
                )) {
                    throw new \RuntimeException('TABLE_ORDERING_UNAVAILABLE');
                }
                $existingTables = array_map('strval', $existingSettings['tables'] ?? []);
                $existingVersions = is_array($existingSettings['token_versions'] ?? null)
                    ? $existingSettings['token_versions']
                    : [];
                $meta = $business->metadata ?? [];

                try {
                    $cleanTables = array_map(
                        fn ($table) => TableIdentifier::normalize((string) $table),
                        $validated['tables'] ?? []
                    );
                } catch (\InvalidArgumentException $e) {
                    throw $e;
                }

                if (count($cleanTables) !== count(array_unique($cleanTables, SORT_STRING))) {
                    throw new \InvalidArgumentException('DUPLICATE_TABLE_IDENTIFIER: Table identifiers must be unique within this business.');
                }

                // A save that drops saved tables (for example a stale page that shows no tables) must never delete them silently.
                $removedTables = array_values(array_diff($existingTables, $cleanTables));
                if ($removedTables !== [] && ! ($validated['confirm_table_removal'] ?? false)) {
                    throw new \RuntimeException('TABLE_REMOVAL_NOT_CONFIRMED');
                }

                $tokenVersions = [];
                foreach ($cleanTables as $tableNumber) {
                    $currentVersion = max(1, (int) ($existingVersions[$tableNumber] ?? 1));
                    $tokenVersions[$tableNumber] = in_array($tableNumber, $existingTables, true)
                        ? $currentVersion
                        : (array_key_exists($tableNumber, $existingVersions) ? $currentVersion + 1 : 1);
                }

                foreach ($existingTables as $tableNumber) {
                    if (! in_array($tableNumber, $cleanTables, true)) {
                        $tokenVersions[$tableNumber] = max(1, (int) ($existingVersions[$tableNumber] ?? 1)) + 1;
                    }
                }

                $meta['table_ordering'] = array_merge($existingSettings, [
                    'enabled' => (bool) $validated['enabled'],
                    'tables' => $cleanTables,
                    'token_versions' => $tokenVersions,
                    'require_customer_name' => true,
                    'require_customer_phone' => true,
                    'auto_confirm' => array_key_exists('auto_confirm', $validated)
                        ? (bool) $validated['auto_confirm']
                        : (bool) ($existingSettings['auto_confirm'] ?? true),
                ]);

                $business->update(['metadata' => $meta]);

                return [$business, $meta['table_ordering']];
            });
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'TABLE_REMOVAL_NOT_CONFIRMED') {
                $count = count($removedTables);

                return ApiResponse::error(
                    'TABLE_REMOVAL_NOT_CONFIRMED',
                    "This save would remove {$count} ".($count === 1 ? 'table' : 'tables').' and their printed QR codes would stop working. Confirm the removal to continue.',
                    409,
                    ['removed_tables' => $removedTables, 'removed_count' => $count]
                );
            }
            if ($e->getMessage() === 'TABLE_ORDERING_UNAVAILABLE') {
                return ApiResponse::error('TABLE_ORDERING_UNAVAILABLE', 'Table ordering is not available for this restaurant.', 403);
            }

            throw $e;
        } catch (\InvalidArgumentException $e) {
            $parts = explode(':', $e->getMessage(), 2);

            return ApiResponse::error(
                trim($parts[0]),
                trim($parts[1] ?? $e->getMessage()),
                422
            );
        }

        [$business, $tableOrdering] = $updated;
        $cleanTables = $tableOrdering['tables'];

        // Generate updated tokens for response
        $tables = [];
        try {
            foreach ($cleanTables as $tableNum) {
                $tableStr = (string) $tableNum;
                if (! TableIdentifier::isValid($tableStr)) {
                    return ApiResponse::error('INVALID_TABLE_CONFIGURATION', 'A saved table identifier is invalid. Update the table configuration before generating QR codes.', 422);
                }
                $tokenVersion = $this->tableTokenVersion($tableOrdering, $tableStr);
                $tableToken = TableToken::generate($business->id, $tableStr, $tokenVersion);
                $tables[] = [
                    'number' => $tableStr,
                    'tableToken' => $tableToken,
                    'url' => $this->storefrontUrlResolver->tableQrUrl($business, $tableStr, $tableToken),
                ];
            }
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error('STOREFRONT_URL_UNAVAILABLE', 'A canonical storefront URL is not available for this restaurant.', 503);
        }

        return ApiResponse::success([
            'enabled' => (bool) $tableOrdering['enabled'],
            'tables' => $tables,
            'require_customer_name' => true,
            'require_customer_phone' => true,
            'auto_confirm' => (bool) ($tableOrdering['auto_confirm'] ?? true),
            'message' => 'Table ordering settings updated successfully',
        ]);
    }

    public function rotateTableToken(Request $request, string $tableNumber): JsonResponse
    {
        $business = $request->attributes->get('business') ?? CurrentBusinessResolver::get();
        if (! $business) {
            return ApiResponse::error('NO_BUSINESS', 'Business context required', 403);
        }

        try {
            [$business, $token] = DB::transaction(function () use ($business, $tableNumber) {
                $business = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
                $tableOrdering = $this->tableOrderingSettings($business);
                if (! $this->tableOrderingAvailability->isAvailable($business, $tableOrdering)) {
                    throw new \RuntimeException('TABLE_ORDERING_UNAVAILABLE');
                }
                $configuredTables = array_map('strval', $tableOrdering['tables'] ?? []);

                if (! TableIdentifier::isValid($tableNumber)) {
                    throw new \InvalidArgumentException('INVALID_TABLE_IDENTIFIER: Use letters, numbers, hyphens, or underscores only.');
                }

                if (! in_array($tableNumber, $configuredTables, true)) {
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
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'TABLE_ORDERING_UNAVAILABLE') {
                return ApiResponse::error('TABLE_ORDERING_UNAVAILABLE', 'Table ordering is not available for this restaurant.', 403);
            }

            throw $e;
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error('INVALID_TABLE', 'This table number is not configured', 422);
        }

        try {
            $url = $this->storefrontUrlResolver->tableQrUrl($business, $tableNumber, $token);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error('STOREFRONT_URL_UNAVAILABLE', 'A canonical storefront URL is not available for this restaurant.', 503);
        }

        return ApiResponse::success([
            'number' => $tableNumber,
            'tableToken' => $token,
            'url' => $url,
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
        $normalizedPhone = $phone ? PhoneNormalizer::normalize($phone) : null;

        // If phone provided, try to find existing customer
        if ($normalizedPhone) {
            $customer = Customer::where('business_id', $businessId)
                ->where('phone', $normalizedPhone)
                ->first();

            if ($customer) {
                // Update name if provided and missing
                if ($name && ! $customer->name) {
                    $customer->update(['name' => $name]);
                }

                return $customer->id;
            }
        }

        // Create guest customer
        if (! $name || ! $normalizedPhone) {
            throw new \InvalidArgumentException('CUSTOMER_REQUIRED: A real customer name and WhatsApp number are required.');
        }

        $guestName = $name;
        $guestPhone = $normalizedPhone;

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

        $settings = array_merge(
            self::DEFAULT_TABLE_ORDERING_SETTINGS,
            is_array($configured) ? $configured : []
        );

        // Table QR MVP always requires real customer identity. Legacy stored
        // flags remain readable but can never weaken the effective contract.
        $settings['require_customer_name'] = true;
        $settings['require_customer_phone'] = true;

        return $settings;
    }

    private function canManageTableCredentials(Request $request): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        $member = $request->attributes->get('business_member');
        $role = $member?->role;
        $role = $role instanceof BusinessMemberRole ? $role->value : (string) $role;

        return in_array($role, [
            BusinessMemberRole::OWNER->value,
            BusinessMemberRole::MANAGER->value,
        ], true);
    }

    private function tableTokenVersion(array $tableOrdering, string $tableNumber): int
    {
        return max(1, (int) (($tableOrdering['token_versions'] ?? [])[$tableNumber] ?? 1));
    }

    private function hasCurrentTableToken(Business $business, array $tableOrdering, string $tableNumber, string $tableToken): bool
    {
        $configuredTables = array_map('strval', $tableOrdering['tables'] ?? []);
        if (empty($configuredTables) || ! in_array($tableNumber, $configuredTables, true)) {
            return false;
        }

        return TableToken::verify(
            $tableToken,
            $business->id,
            $tableNumber,
            $this->tableTokenVersion($tableOrdering, $tableNumber)
        );
    }

    /**
     * Transform order for public (customer-facing) response.
     */
    /** Phase 7: a friendly, customer-safe refusal (no billing detail) when the access policy pauses new public orders. */
    private function onlineOrderingPaused(Business $business): JsonResponse
    {
        return ApiResponse::error(CommercialAccessPausedException::ERROR_CODE, CommercialAccessPausedException::SAFE_MESSAGE, 403, [
            'restaurant_name' => (string) $business->name,
        ]);
    }

    private function transformPublicOrder(RestaurantOrder $order, ?string $trackingToken = null): array
    {
        $response = [
            'id' => $order->id,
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
                    'dealComponents' => $item->deal_snapshot['items'] ?? [],
                    'specialInstructions' => $item->special_instructions,
                ];
            })->values()->all(),
            'subtotal' => (float) $order->subtotal,
            'deliveryFee' => (float) $order->delivery_fee,
            'discount' => (float) $order->discount,
            'total' => (float) $order->total,
            'paymentMethod' => $order->payment_method,
            'paymentStatus' => $order->payment_status,
            'deliveryAddress' => $order->delivery_address,
            'area' => $order->area,
            'placedAt' => $order->placed_at?->toIso8601String(),
            'createdAt' => $order->created_at?->toIso8601String(),
        ];

        if ($trackingToken !== null) {
            $response['trackingToken'] = $trackingToken;
        }

        return $response;
    }

    private function transformPublicTableSession(\App\Models\RestaurantTableSession $session, string $token): array
    {
        return [
            'id' => $session->id,
            'tableNumber' => $session->table_number,
            'status' => $session->status,
            'token' => $token,
        ];
    }

    private function transformTableHubOrder(RestaurantOrder $order): array
    {
        return [
            'id' => $order->id,
            'orderNumber' => $order->order_number,
            'status' => $order->status,
            'paymentStatus' => $order->payment_status,
            'paymentMethod' => in_array(strtolower((string) $order->payment_method), ['cod', 'cash'], true) ? 'pay_at_table' : $order->payment_method,
            'placedAt' => $order->placed_at?->toIso8601String(),
            'total' => (float) $order->total,
            'cancellationReason' => $this->publicCancellationReason($order),
            'items' => $order->items->map(fn ($item) => [
                'name' => $item->item_name_snapshot,
                'quantity' => (int) $item->quantity,
                'variant' => $item->variant_name_snapshot,
                'addOns' => collect($item->add_ons_snapshot ?? [])->map(fn ($addOn) => ['name' => $addOn['name'] ?? null])->values()->all(),
                'specialInstructions' => $item->special_instructions,
            ])->values()->all(),
        ];
    }

    private function transformPublicTableServiceRequest(\App\Models\RestaurantTableServiceRequest $request): array
    {
        return ['id' => $request->id, 'type' => $request->type, 'status' => $request->status, 'reason' => $request->reason,
            'requestedAt' => $request->requested_at?->toIso8601String(), 'acknowledgedAt' => $request->acknowledged_at?->toIso8601String(),
            'resolvedAt' => $request->resolved_at?->toIso8601String()];
    }

    /**
     * Why the restaurant cancelled (rejected) the order, for the guest. Only the customer-safe preset reasons of the staff reject
     * dialog are shown; a free-text reason is a staff note and is never shown (the page then says the restaurant could not accept it).
     */
    private function publicCancellationReason(RestaurantOrder $order): ?string
    {
        if ($order->status !== 'cancelled') {
            return null;
        }
        $reason = trim((string) $order->cancellation_reason);
        foreach (self::PUBLIC_CANCELLATION_REASONS as $preset) {
            if (strcasecmp($reason, $preset) === 0) {
                return $preset;
            }
        }

        return null;
    }

    private function transformPublicTrackingOrder(RestaurantOrder $order): array
    {
        $response = [
            'orderNumber' => $order->order_number,
            'status' => $order->status,
            'fulfillmentType' => $order->fulfillment_type,
            'tableNumber' => $order->table_number,
            'paymentStatus' => $order->payment_status,
            'items' => $order->items->map(function ($item) {
                return [
                    'name' => $item->item_name_snapshot,
                    'quantity' => (int) $item->quantity,
                    'unitPrice' => (float) $item->unit_price,
                    'lineTotal' => (float) $item->line_total,
                    'variant' => $item->variant_name_snapshot,
                    'addOns' => $item->add_ons_snapshot ?? [],
                    'dealComponents' => $item->deal_snapshot['items'] ?? [],
                ];
            })->values()->all(),
            'subtotal' => (float) $order->subtotal,
            'total' => (float) $order->total,
            'placedAt' => $order->placed_at?->toIso8601String(),
            'createdAt' => $order->created_at?->toIso8601String(),
        ];

        if ($order->source === 'web') {
            $response['deliveryFee'] = (float) $order->delivery_fee;
            $response['discount'] = (float) $order->discount;
            $response['paymentMethod'] = $order->payment_method;
            $response['deliveryAddress'] = $order->delivery_address;
            $response['area'] = $order->area;
        }

        $response['cancellationReason'] = $this->publicCancellationReason($order);

        // Payment follow-up for the customer: why a receipt was refused, and where to pay while it is still owed.
        $response['paymentRejectionReason'] = $order->payment_status === 'rejected' && trim((string) $order->payment_rejection_reason) !== ''
            ? (string) $order->payment_rejection_reason : null;
        $response['paymentInstructions'] = app(BusinessPaymentMethodService::class)->paymentInstructionsForOrder($order);

        return $response;
    }

    /**
     * Public delivery-area list for the web menu: name, fee and minimum order only (never ids or keywords).
     * Invalid entries are skipped, names are de-duplicated case-insensitively (first wins), capped at 100.
     *
     * @return list<array{name: string, fee: float, minOrder: float|null}>
     */
    private function publicDeliveryZones(mixed $zones): array
    {
        if (! is_array($zones)) {
            return [];
        }

        $out = [];
        $seen = [];
        foreach ($zones as $zone) {
            if (! is_array($zone) || ! is_string($zone['name'] ?? null) || ! is_numeric($zone['fee'] ?? null)) {
                continue;
            }
            $name = trim($zone['name']);
            $key = mb_strtolower($name);
            if ($name === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = [
                'name' => $name,
                'fee' => (float) $zone['fee'],
                'minOrder' => is_numeric($zone['min_order'] ?? null) ? (float) $zone['min_order'] : null,
            ];
            if (count($out) >= 100) {
                break;
            }
        }

        return $out;
    }
}
