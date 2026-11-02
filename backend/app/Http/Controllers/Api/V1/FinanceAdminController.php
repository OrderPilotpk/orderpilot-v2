<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\UnifiedFinanceReadService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class FinanceAdminController
{
    public function __construct(
        private readonly UnifiedFinanceReadService $readService,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period_start' => ['nullable', 'date'],
            'period_end' => ['nullable', 'date', 'after:period_start'],
            'model' => ['nullable', 'in:all,ppo,monthly,pay_per_order,monthly_subscription'],
            'currency' => ['nullable', 'string', 'max:10'],
            'business_id' => ['nullable', 'uuid'],
        ]);

        return ApiResponse::success($this->readService->overview($data));
    }

    public function payments(Request $request): JsonResponse
    {
        $data = $request->validate([
            'model' => ['nullable', 'in:all,ppo,monthly,pay_per_order,monthly_subscription'],
            'status' => ['nullable', 'in:pending_verification,verified,rejected,reversed,all'],
            'payment_method' => ['nullable', 'string', 'max:50'],
            'search' => ['nullable', 'string', 'max:160'],
            'submitted_from' => ['nullable', 'date'],
            'submitted_to' => ['nullable', 'date', 'after_or_equal:submitted_from'],
            'business_id' => ['nullable', 'uuid'],
            'currency' => ['nullable', 'string', 'max:10'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $this->readService->payments($data);

        return ApiResponse::success($page->items(), [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ]);
    }
}
