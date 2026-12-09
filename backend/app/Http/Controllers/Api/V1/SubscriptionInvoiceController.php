<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Subscriptions\Invoices\InvoicePresenter;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionDocumentService;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceException;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The restaurant's own subscription invoices and receipts (tenant + owner/manager; read only). Every query is scoped to the current
 * business, and an id that belongs to another restaurant answers 404, exactly like an id that does not exist.
 */
class SubscriptionInvoiceController extends Controller
{
    public function __construct(private readonly SubscriptionDocumentService $documents) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', 'in:open,paid,void'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $paginator = SubscriptionInvoice::query()
            ->where('business_id', $this->business()->id)
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('issued_at')->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20));

        return ApiResponse::success(
            collect($paginator->items())->map(fn (SubscriptionInvoice $i) => InvoicePresenter::invoice($i))->all(),
            ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()],
        );
    }

    public function show(string $invoice): JsonResponse
    {
        $row = $this->find($invoice);

        return $row === null ? $this->notFound() : ApiResponse::success(InvoicePresenter::invoice($row, true));
    }

    public function pdf(string $invoice): Response|JsonResponse
    {
        $row = $this->find($invoice);
        if ($row === null) {
            return $this->notFound();
        }

        return $this->download($this->documents->renderInvoice($row, $this->business()), 'invoice-'.$row->invoice_number.'.pdf');
    }

    public function receipt(string $payment): Response|JsonResponse
    {
        $business = $this->business();
        $row = SubscriptionPayment::query()->where('business_id', $business->id)->whereKey($payment)->first();
        if ($row === null) {
            return ApiResponse::error('SUBSCRIPTION_PAYMENT_NOT_FOUND', 'Payment not found.', 404);
        }
        $invoice = SubscriptionInvoice::query()->where('business_id', $business->id)->whereKey($row->subscription_invoice_id)->first();
        $period = SubscriptionPeriod::query()->where('business_id', $business->id)->where('subscription_payment_id', $row->id)->whereNull('voided_at')->first();
        if ($invoice === null) {
            return ApiResponse::error('SUBSCRIPTION_PAYMENT_NOT_FOUND', 'Payment not found.', 404);
        }
        try {
            if ($row->status !== SubscriptionPayment::VERIFIED || $period === null) {
                throw new SubscriptionInvoiceException('SUBSCRIPTION_RECEIPT_UNAVAILABLE', 'A receipt exists only for a verified payment.');
            }
            $pdf = $this->documents->renderReceipt($invoice, $row, $period, $business);
        } catch (SubscriptionInvoiceException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        }

        return $this->download($pdf, 'receipt-'.$invoice->invoice_number.'.pdf');
    }

    private function find(string $id): ?SubscriptionInvoice
    {
        return SubscriptionInvoice::query()->where('business_id', $this->business()->id)->whereKey($id)->first();
    }

    private function notFound(): JsonResponse
    {
        return ApiResponse::error('SUBSCRIPTION_INVOICE_NOT_FOUND', 'Invoice not found.', 404);
    }

    private function download(string $pdf, string $filename): Response
    {
        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$filename.'"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function business()
    {
        $business = CurrentBusinessResolver::get();
        abort_unless($business, 400, 'Tenant context required.');

        return $business;
    }
}
