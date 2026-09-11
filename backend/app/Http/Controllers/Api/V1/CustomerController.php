<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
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
            perPage: (int) $request->query('per_page', 20)
        );

        return ApiResponse::success(
            $customers->items(),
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

        return ApiResponse::success($customer);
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

        return ApiResponse::success($customer, [], 201);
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

        return ApiResponse::success($updated);
    }
}
