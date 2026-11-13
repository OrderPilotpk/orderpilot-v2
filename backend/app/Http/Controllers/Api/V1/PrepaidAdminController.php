<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Admin\BillingConfigReport;
use App\Domain\CommercialBilling\Admin\PrepaidAdminReadService;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Phase 9: SuperAdmin-only (the routes sit inside the SuperAdmin group), READ-ONLY views of the PAYG cohort: overview, a filtered
 * restaurant list, one restaurant's financial detail explained from the ledger, and the billing flag/configuration report. No
 * method here changes a wallet, a ledger row, a price, a flag or an access state; the mutations of this area (top-up
 * verification, refunds, incident acknowledgement) stay in their existing, audited endpoints.
 */
class PrepaidAdminController extends Controller
{
    public function __construct(
        private readonly PrepaidAdminReadService $read,
        private readonly BillingConfigReport $config,
    ) {}

    public function overview(): JsonResponse
    {
        return ApiResponse::success($this->read->overview());
    }

    public function restaurants(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'cohort' => ['nullable', Rule::in(PrepaidAdminReadService::COHORTS)],
            'sort' => ['nullable', Rule::in(PrepaidAdminReadService::SORTS)],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.PrepaidAdminReadService::MAX_PER_PAGE],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = $this->read->restaurants($data);

        return ApiResponse::success($page->items(), ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function detail(string $business): JsonResponse
    {
        return ApiResponse::success($this->read->detail(Business::withTrashed()->findOrFail($business)));
    }

    public function config(): JsonResponse
    {
        return ApiResponse::success($this->config->report());
    }
}
