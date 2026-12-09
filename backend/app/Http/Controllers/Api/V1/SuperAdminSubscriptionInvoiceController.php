<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Subscriptions\Invoices\InvoicePresenter;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionDocumentService;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceException;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** SuperAdmin subscription invoices: platform-wide reads (always available) and the audited mutations (void, reactivation invoice; only while servicing is on). */
class SuperAdminSubscriptionInvoiceController extends Controller
{
    public function __construct(private readonly SubscriptionInvoiceService $invoices, private readonly SubscriptionDocumentService $documents) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:open,paid,void'], 'kind' => ['nullable', 'in:initial,renewal,reactivation'], 'business_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:60'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $paginator = SubscriptionInvoice::query()
            ->when($data['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($data['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($data['business_id'] ?? null, fn ($q, $v) => $q->where('business_id', $v))
            ->when($data['search'] ?? null, fn ($q, $v) => $q->where('invoice_number', 'like', '%'.addcslashes($v, '%_\\').'%'))
            ->orderByDesc('issued_at')->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 25));

        return ApiResponse::success(
            collect($paginator->items())->map(fn (SubscriptionInvoice $i) => InvoicePresenter::invoice($i, false, true))->all(),
            ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()],
        );
    }

    public function show(string $invoice): JsonResponse
    {
        $row = SubscriptionInvoice::query()->find($invoice);

        return $row === null ? $this->notFound() : ApiResponse::success(InvoicePresenter::invoice($row, true, true));
    }

    public function pdf(string $invoice): Response|JsonResponse
    {
        $row = SubscriptionInvoice::query()->find($invoice);
        $business = $row === null ? null : Business::withoutGlobalScopes()->find($row->business_id);
        if ($row === null || $business === null) {
            return $this->notFound();
        }

        return response($this->documents->renderInvoice($row, $business), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="invoice-'.$row->invoice_number.'.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    public function void(Request $request, string $invoice): JsonResponse
    {
        if ($disabled = $this->servicingOff()) {
            return $disabled;
        }
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        try {
            $row = $this->invoices->voidOpenInvoice($invoice, (string) $request->user()->id, $data['reason']);
        } catch (SubscriptionInvoiceException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        }

        return ApiResponse::success(InvoicePresenter::invoice($row, true, true));
    }

    public function reactivation(Request $request, string $business): JsonResponse
    {
        if ($disabled = $this->servicingOff()) {
            return $disabled;
        }
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $subscription = BusinessSubscription::query()->where('business_id', $business)->where('current_guard', BusinessSubscription::GUARD_CURRENT)->first();
        if ($subscription === null) {
            return ApiResponse::error('SUBSCRIPTION_NOT_FOUND', 'The restaurant has no current subscription.', 404);
        }
        try {
            $row = $this->invoices->issueReactivationInvoice($subscription->id, (string) $request->user()->id, $data['reason']);
        } catch (SubscriptionInvoiceException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        }

        return ApiResponse::success(InvoicePresenter::invoice($row, true, true), [], 201);
    }

    private function servicingOff(): ?JsonResponse
    {
        return config('commercial_billing.monthly.servicing_enabled')
            ? null
            : ApiResponse::error('SUBSCRIPTION_SERVICING_DISABLED', 'Monthly subscription servicing is switched off.', 409);
    }

    private function notFound(): JsonResponse
    {
        return ApiResponse::error('SUBSCRIPTION_INVOICE_NOT_FOUND', 'Invoice not found.', 404);
    }
}
