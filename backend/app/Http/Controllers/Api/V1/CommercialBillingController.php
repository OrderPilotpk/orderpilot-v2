<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialBillingReminderService;
use App\Domain\CommercialBilling\CommercialPaymentProofService;
use App\Domain\CommercialBilling\CommercialPaymentProofStorageService;
use App\Domain\CommercialBilling\CommercialPaymentReadService;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\CommercialReadService;
use App\Domain\CommercialBilling\CommercialReceivingAccountService;
use App\Domain\CommercialBilling\CommercialStatementPdfDownloadService;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialPaymentProof;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CommercialBillingController extends Controller
{
    public function __construct(
        private readonly CommercialReadService $read,
        private readonly CommercialPaymentReadService $paymentRead,
        private readonly CommercialPaymentService $payments,
        private readonly CommercialPaymentProofService $proofs,
        private readonly CommercialPaymentProofStorageService $proofStorage,
        private readonly CommercialReceivingAccountService $receivingAccounts,
        private readonly CommercialStatementPdfDownloadService $pdfDownload,
        private readonly CommercialBillingReminderService $reminders,
    ) {}

    public function reminders(): JsonResponse
    {
        return ApiResponse::success($this->reminders->getDashboardReminderState($this->business()));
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

    public function statementPdf(string $statement): Response|JsonResponse
    {
        $business = $this->business();
        $record = BusinessBillingStatement::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->whereKey($statement)
            ->first();

        if ($record === null) {
            return $this->pdfDownload->unavailableResponse();
        }

        return $this->pdfDownload->download($record);
    }

    public function payments(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:pending_verification,verified,rejected,reversed'],
            'payment_method' => ['nullable', 'in:bank_transfer,easypaisa,jazzcash,raast,cash,other'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $paginator = $this->paymentRead->tenantPayments($this->business(), $data);

        return ApiResponse::success($paginator->items(), $this->meta($paginator));
    }

    public function payment(string $payment): JsonResponse
    {
        return ApiResponse::success($this->paymentRead->tenantPayment($this->business(), $payment));
    }

    public function uploadPaymentProof(Request $request, string $payment): JsonResponse
    {
        $data = $request->validate(['file' => ['required', 'file', 'max:10240']]);
        try {
            $proof = $this->proofs->upload($this->business(), $payment, $data['file'], (string) $request->user()->id);

            return ApiResponse::success($this->proofMetadata($proof), [], 201);
        } catch (InvalidArgumentException|CommercialAccountingException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function paymentProof(string $payment): StreamedResponse|JsonResponse
    {
        try {
            return $this->proofStorage->response($this->proofs->tenantProof($this->business(), $payment));
        } catch (RuntimeException $exception) {
            return ApiResponse::error('COMMERCIAL_PAYMENT_PROOF_UNAVAILABLE', 'Payment proof file is unavailable.', 404);
        }
    }

    public function submitPayment(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1'],
            'currency' => ['required', 'regex:/^[A-Za-z]{3}$/'],
            'payment_method' => ['required', 'in:bank_transfer,easypaisa,jazzcash,raast,cash,other'],
            'external_reference' => ['nullable', 'string', 'max:160'],
            'notes' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:160'],
        ]);
        try {
            $payment = $this->payments->submit($this->business()->id, $data, (string) $request->user()->id);

            return ApiResponse::success($this->paymentRead->tenantPayment($this->business(), $payment->id), [], 201);
        } catch (InvalidArgumentException|CommercialAccountingException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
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

    private function proofMetadata(CommercialPaymentProof $proof): array
    {
        return [
            'id' => $proof->id,
            'mime_type' => $proof->mime_type,
            'file_size_bytes' => $proof->file_size_bytes,
            'uploaded_at' => $proof->uploaded_at?->toIso8601String(),
            'original_name' => $proof->original_name,
        ];
    }
}
