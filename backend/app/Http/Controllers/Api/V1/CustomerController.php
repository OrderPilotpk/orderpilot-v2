<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Services\CustomerService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    public function __construct(
        private readonly CustomerService $customerService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = (int) $request->query('per_page', 20);
        $startDate = $request->query('start_date') ? (string) $request->query('start_date') : null;
        $endDate = $request->query('end_date') ? (string) $request->query('end_date') : null;

        $customers = $this->customerService->listCustomers(
            filters: [
                'search' => $request->query('search'),
                'filter' => $request->query('filter'),
                'channel' => $request->query('channel'),
                'order_type' => $request->query('order_type'),
                'start_date' => $startDate,
                'end_date' => $endDate,
                'sort' => $request->query('sort'),
            ],
            perPage: $perPage
        );

        $transformed = collect($customers->items())
            ->map(fn (Customer $c) => $this->transformCustomerSummary($c))
            ->values()
            ->all();

        return ApiResponse::success(
            $transformed,
            [
                'total' => $customers->total(),
                'current_page' => $customers->currentPage(),
                'last_page' => $customers->lastPage(),
                'per_page' => $customers->perPage(),
                'segment_counts' => $this->customerService->getSegmentCounts(false, $startDate, $endDate),
            ]
        );
    }

    public function show(string $id): JsonResponse
    {
        $customer = $this->customerService->getCustomer($id);

        $recentOrders = RestaurantOrder::where('customer_id', $customer->id)
            ->where('is_test', false)
            ->where('status', '!=', 'cancelled')
            ->with('items')
            ->latest('placed_at')
            ->take(10)
            ->get();

        return ApiResponse::success($this->transformCustomerDetail($customer, $recentOrders));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:255',
            'notes' => 'nullable|string',
            'delivery_address' => 'nullable|string',
            'delivery_area' => 'nullable|string',
            'address' => 'nullable|string',
            'area' => 'nullable|string',
        ]);

        $business = $request->attributes->get('business');
        if ($business) {
            $validated['business_id'] = $business->id;
        }

        $customer = $this->customerService->createCustomer($validated);

        return ApiResponse::success($this->transformCustomerSummary($customer), [], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $customer = $this->customerService->getCustomer($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:255',
            'notes' => 'nullable|string',
            'delivery_address' => 'nullable|string',
            'delivery_area' => 'nullable|string',
            'address' => 'nullable|string',
            'area' => 'nullable|string',
        ]);

        $updated = $this->customerService->updateCustomer($customer, $validated);

        return ApiResponse::success($this->transformCustomerSummary($updated));
    }

    public function updateNotes(Request $request, string $id): JsonResponse
    {
        $customer = $this->customerService->getCustomer($id);

        $validated = $request->validate([
            'notes' => 'nullable|string',
        ]);

        $updated = $this->customerService->updateCustomer($customer, ['notes' => $validated['notes'] ?? null]);

        return ApiResponse::success($this->transformCustomerSummary($updated));
    }

    /**
     * Transform customer model for list/table rendering with zero N+1 database queries.
     */
    private function transformCustomerSummary(Customer $customer): array
    {
        $totalOrders = (int) $customer->total_orders;
        $totalSpent = (float) $customer->total_spend;

        $hasConversation = $customer->relationLoaded('conversations')
            ? $customer->conversations->isNotEmpty()
            : $customer->conversations()->where('channel', '!=', 'test')->exists();

        $conversationId = $customer->relationLoaded('conversations')
            ? $customer->conversations->first()?->id
            : $customer->conversations()->where('channel', '!=', 'test')->latest('last_message_at')->value('id');

        $isVip = $totalOrders >= 5 || $totalSpent >= 5000;
        $isAtRisk = ! $isVip && $totalOrders >= 1 && (! $customer->last_active_at || $customer->last_active_at->lt(now()->subDays(30)));
        $segment = $isVip
            ? 'vip'
            : ($isAtRisk
                ? 'at_risk'
                : ($totalOrders >= 2
                    ? 'regular'
                    : ($totalOrders === 1
                        ? 'new'
                        : ($hasConversation ? 'enquired' : 'added'))));

        $tags = [];
        if ($isVip) {
            $tags[] = '⭐ VIP Buyer';
        } elseif ($totalOrders >= 2) {
            $tags[] = 'Repeat Customer';
        } elseif ($hasConversation) {
            $tags[] = 'WhatsApp Lead';
        }

        $lastOrderDate = 'New Lead';
        if ($customer->last_active_at) {
            if ($customer->last_active_at->isToday()) {
                $lastOrderDate = 'Today, '.$customer->last_active_at->format('g:i A');
            } elseif ($customer->last_active_at->isYesterday()) {
                $lastOrderDate = 'Yesterday, '.$customer->last_active_at->format('g:i A');
            } else {
                $lastOrderDate = $customer->last_active_at->format('M d, Y');
            }
        }

        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'email' => $customer->email ?? '',
            'area' => $customer->delivery_area ?: ($customer->area ?: null),
            'address' => $customer->delivery_address ?: ($customer->address ?: null),
            'totalOrders' => $totalOrders,
            'totalSpent' => $totalSpent,
            'lastOrderDate' => $lastOrderDate,
            'isVip' => $isVip,
            'segment' => $segment,
            'notes' => $customer->notes ?? '',
            'tags' => $tags,
            'hasConversation' => $hasConversation,
            'conversationId' => $conversationId,
        ];
    }

    /**
     * Transform customer model with full detail and customer-specific order timeline.
     */
    private function transformCustomerDetail(Customer $customer, $recentOrders): array
    {
        $summary = $this->transformCustomerSummary($customer);

        $summary['recentOrders'] = $recentOrders->map(function (RestaurantOrder $order) {
            return [
                'id' => $order->id,
                'orderNumber' => $order->order_number,
                'status' => $order->status,
                'total' => (float) $order->total,
                'placedAt' => $order->placed_at?->toIso8601String() ?? $order->created_at?->toIso8601String(),
                'items' => $order->items->map(fn ($item) => [
                    'id' => $item->id,
                    'name' => $item->item_name_snapshot,
                    'quantity' => (int) $item->quantity,
                    'lineTotal' => (float) $item->line_total,
                ])->values()->all(),
            ];
        })->values()->all();

        return $summary;
    }
}
