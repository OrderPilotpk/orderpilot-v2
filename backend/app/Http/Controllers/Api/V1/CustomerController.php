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
        $customers = $this->customerService->listCustomers(
            filters: ['search' => $request->query('search')],
            perPage: (int) $request->query('per_page', 100)
        );

        $transformed = collect($customers->items())->map(fn (Customer $c) => $this->transformCustomer($c))->values()->all();

        return ApiResponse::success(
            $transformed,
            [
                'total' => $customers->total(),
                'current_page' => $customers->currentPage(),
                'last_page' => $customers->lastPage(),
                'per_page' => $customers->perPage(),
            ]
        );
    }

    public function show(string $id): JsonResponse
    {
        $customer = $this->customerService->getCustomer($id);

        return ApiResponse::success($this->transformCustomer($customer));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:30',
            'email' => 'nullable|email|max:255',
            'notes' => 'nullable|string',
        ]);

        $customer = $this->customerService->createCustomer($validated);

        return ApiResponse::success($this->transformCustomer($customer), [], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $customer = $this->customerService->getCustomer($id);

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'phone' => 'sometimes|string|max:30',
            'email' => 'nullable|email|max:255',
            'notes' => 'nullable|string',
        ]);

        $updated = $this->customerService->updateCustomer($customer, $validated);

        return ApiResponse::success($this->transformCustomer($updated));
    }

    /**
     * Transform database customer model into frontend Customer structure.
     */
    private function transformCustomer(Customer $customer): array
    {
        $orders = RestaurantOrder::where('customer_id', $customer->id)
            ->where('status', '!=', 'cancelled')
            ->latest()
            ->get();

        $latestOrder = $orders->first();

        $totalOrders = $orders->count() > 0 ? $orders->count() : (int) $customer->total_orders;
        $totalSpent = $orders->count() > 0 ? (float) $orders->sum('total') : (float) $customer->total_spend;

        $area = $latestOrder?->area ?: ($customer->area ?? 'General');
        $address = $latestOrder?->delivery_address ?: ($customer->address ?? 'WhatsApp Delivery');

        $lastOrderDate = 'New Lead';
        if ($latestOrder?->created_at) {
            if ($latestOrder->created_at->isToday()) {
                $lastOrderDate = 'Today, ' . $latestOrder->created_at->format('g:i A');
            } elseif ($latestOrder->created_at->isYesterday()) {
                $lastOrderDate = 'Yesterday, ' . $latestOrder->created_at->format('g:i A');
            } else {
                $lastOrderDate = $latestOrder->created_at->format('M d, Y');
            }
        } elseif ($customer->last_active_at) {
            $lastOrderDate = $customer->last_active_at->format('M d, Y');
        }

        $isVip = $totalOrders >= 5 || $totalSpent >= 5000;

        $tags = [];
        if ($totalOrders >= 5) {
            $tags[] = '⭐ VIP Buyer';
        } elseif ($totalOrders >= 2) {
            $tags[] = 'Repeat Customer';
        } else {
            $tags[] = 'WhatsApp Lead';
        }

        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'email' => $customer->email ?? '',
            'area' => $area,
            'address' => $address,
            'totalOrders' => $totalOrders,
            'totalSpent' => $totalSpent,
            'lastOrderDate' => $lastOrderDate,
            'isVip' => $isVip,
            'notes' => $customer->notes ?? '',
            'tags' => $tags,
        ];
    }
}
