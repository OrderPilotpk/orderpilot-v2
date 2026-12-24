<?php

namespace App\Http\Controllers\Api\V1\SubscriptionPayments;

use App\Domain\CommercialBilling\CommercialPaymentProofStorageService;
use App\Domain\CommercialBilling\Subscriptions\Payments\PaymentPresenter;
use App\Domain\CommercialBilling\Subscriptions\Payments\PaymentRefusal;
use App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionPaymentService;
use App\Models\SubscriptionPayment;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Shared controller plumbing: stable error envelope for refusals, the submission request and the proof stream. */
trait HandlesPaymentRefusals
{
    private function refuse(PaymentRefusal $e): JsonResponse
    {
        return ApiResponse::error($e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
    }

    /** @param callable(): JsonResponse $action */
    private function guard(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (PaymentRefusal $e) {
            return $this->refuse($e);
        }
    }

    /** Validates and runs one submission (owner, or a SuperAdmin entering a payment on a restaurant's behalf). */
    private function submitFor(Request $request, string $businessId, string $invoiceId, string $actorId): JsonResponse
    {
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1'],
            'receiving_account_id' => ['required', 'uuid'],
            'reference' => ['required', 'string', 'max:120'],
            'accepted_plan_version_id' => ['required', 'uuid'],
            'accepted_amount_minor' => ['required', 'integer', 'min:0'],
            'terms_acknowledged' => ['nullable', 'boolean'],
            'proof' => ['required', 'file', 'max:10240'],
        ]);
        $data['idempotency_key'] = (string) $request->header('Idempotency-Key', '');

        return $this->guard(function () use ($data, $businessId, $invoiceId, $actorId): JsonResponse {
            [$payment, $replayed] = app(SubscriptionPaymentService::class)->submit($businessId, $invoiceId, $data, $data['proof'], $actorId);

            return ApiResponse::success(app(PaymentPresenter::class)->payment($payment, $this->adminView ?? false), [], $replayed ? 200 : 201);
        });
    }

    private function proofResponse(SubscriptionPayment $payment): StreamedResponse|JsonResponse
    {
        if ($payment->proof_disk === null || $payment->proof_path === null) {
            return ApiResponse::error('SUBSCRIPTION_PAYMENT_PROOF_UNAVAILABLE', 'Payment proof file is unavailable.', 404);
        }
        try {
            return app(CommercialPaymentProofStorageService::class)->responseForStored($payment->proof_disk, $payment->proof_path, (string) $payment->proof_mime, (int) $payment->proof_size, 'subscription-payment-proof-'.$payment->id);
        } catch (RuntimeException) {
            return ApiResponse::error('SUBSCRIPTION_PAYMENT_PROOF_UNAVAILABLE', 'Payment proof file is unavailable.', 404);
        }
    }
}
