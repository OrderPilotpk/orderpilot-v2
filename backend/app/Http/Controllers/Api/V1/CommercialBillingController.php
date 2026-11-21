<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\CommercialReadService;
use App\Domain\CommercialBilling\CommercialReceivingAccountService;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The restaurant's own commercial billing reads. Every restaurant pays from its pay-as-you-go wallet (see /billing/wallet and
 * /billing/summary); weekly billing has been retired. The weekly-statement and statement-payment endpoints below remain only
 * so a restaurant dashboard that still calls them keeps working: they answer truthfully (nothing to pay, no statements) and
 * accept nothing. They can be removed once no frontend calls them.
 */
class CommercialBillingController extends Controller
{
    private const RETIRED = 'WEEKLY_BILLING_RETIRED';

    public function __construct(
        private readonly CommercialReadService $read,
        private readonly CommercialReceivingAccountService $receivingAccounts,
    ) {}

    /** There are no weekly bills to remind about: the state is always clear. */
    public function reminders(): JsonResponse
    {
        $zero = ['minor' => 0, 'formatted' => 'Rs. 0.00', 'currency' => 'PKR'];

        return ApiResponse::success([
            'state' => 'clear', 'outstanding' => $zero, 'pending_verification' => $zero,
            'latest_event' => null, 'events' => [], 'currencies' => [],
        ]);
    }

    public function overview(): JsonResponse
    {
        return ApiResponse::success($this->read->overview($this->business()));
    }

    public function receivingAccounts(): JsonResponse
    {
        return ApiResponse::success($this->receivingAccounts->listActiveTenantAccounts());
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

    /** Retired: no weekly statements exist, so the list is empty. */
    public function statements(Request $request): JsonResponse
    {
        return $this->emptyPage($request);
    }

    /** Retired: no weekly statements exist, so a single one is never found. */
    public function statement(string $statement): JsonResponse
    {
        return ApiResponse::error('STATEMENT_NOT_FOUND', 'Weekly statements no longer exist.', 404);
    }

    public function statementPdf(string $statement): JsonResponse
    {
        return ApiResponse::error('STATEMENT_NOT_FOUND', 'Weekly statements no longer exist.', 404);
    }

    /** Retired: statement payments no longer exist, so the list is empty. */
    public function payments(Request $request): JsonResponse
    {
        return $this->emptyPage($request);
    }

    public function payment(string $payment): JsonResponse
    {
        return ApiResponse::error('PAYMENT_NOT_FOUND', 'Weekly statement payments no longer exist.', 404);
    }

    public function uploadPaymentProof(Request $request, string $payment): JsonResponse
    {
        return ApiResponse::error(self::RETIRED, 'Weekly billing has been retired. Add money to your wallet instead.', 410);
    }

    public function paymentProof(string $payment): JsonResponse
    {
        return ApiResponse::error('PAYMENT_NOT_FOUND', 'Weekly statement payments no longer exist.', 404);
    }

    public function submitPayment(Request $request): JsonResponse
    {
        return ApiResponse::error(self::RETIRED, 'Weekly billing has been retired. Add money to your wallet instead.', 410);
    }

    private function emptyPage(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->query('per_page', 20)));

        return ApiResponse::success([], ['current_page' => 1, 'last_page' => 1, 'per_page' => $perPage, 'total' => 0]);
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
