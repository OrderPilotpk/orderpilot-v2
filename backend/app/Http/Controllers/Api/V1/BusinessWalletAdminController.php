<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpReadService;
use App\Http\Controllers\Controller;
use App\Models\BusinessBillingMode;
use App\Models\Business;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** SuperAdmin read-only view of one restaurant's wallet. Nothing here changes a balance or a ledger row. */
class BusinessWalletAdminController extends Controller
{
    public function __construct(
        private readonly BillingModeService $modes,
        private readonly WalletService $wallet,
        private readonly WalletTopUpReadService $read,
    ) {}

    public function show(Business $business): JsonResponse
    {
        $mode = $this->modes->modeFor((string) $business->id);

        return ApiResponse::success([
            'billing_mode' => $mode,
            'is_prepaid' => $mode === BusinessBillingMode::MODE_PREPAID,
            'wallet' => $this->wallet->summary((string) $business->id),
        ]);
    }

    public function transactions(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $page = $this->read->adminTransactions($business, (int) ($data['per_page'] ?? 30));

        return ApiResponse::success($page->items(), ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }
}
