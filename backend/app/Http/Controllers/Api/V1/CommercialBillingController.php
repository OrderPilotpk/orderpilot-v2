<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\CommercialReadService;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CommercialBillingController extends Controller
{
    public function __construct(private readonly CommercialReadService $read) {}

    public function overview(): JsonResponse
    {
        return ApiResponse::success($this->read->overview($this->business()));
    }

    public function orders(Request $request): JsonResponse
    {
        $request->validate([
            'period_start' => ['nullable', 'date'],
            'period_end' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:120'],
            'billing_status' => ['nullable', 'in:pending,charged,excluded'],
            'source' => ['nullable', 'string', 'max:40'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $paginator = $this->read->orders($this->business(), $request->only(['search', 'period_start', 'period_end', 'billing_status', 'source', 'per_page']));
        return ApiResponse::success($paginator->items(), $this->meta($paginator));
    }

    public function order(string $order): JsonResponse
    {
        return ApiResponse::success($this->read->order($this->business(), $order));
    }

    public function statements(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:120'], 'status' => ['nullable', 'in:open,finalized'], 'collection_status' => ['nullable', 'in:unpaid,partial,paid'], 'period_start' => ['nullable', 'date'], 'period_end' => ['nullable', 'date'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $paginator = $this->read->statements($this->business(), $data);
        return ApiResponse::success($paginator->items(), $this->meta($paginator));
    }

    public function statement(string $statement): JsonResponse
    {
        return ApiResponse::success($this->read->statement($this->business(), $statement));
    }

    private function business()
    {
        $business = CurrentBusinessResolver::get();
        abort_unless($business, 400, 'Tenant context required.');
        return $business;
    }

    private function meta($paginator): array
    {
        return ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()];
    }
}
