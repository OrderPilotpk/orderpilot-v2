<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialPaymentProofStorageService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpPolicy;
use App\Domain\CommercialBilling\Wallet\WalletTopUpReadService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\ServiceMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A restaurant's prepaid wallet: balance, history and manual top-up claims. Always scoped to the signed-in restaurant. */
class WalletController extends Controller
{
    public function __construct(
        private readonly WalletTopUpReadService $read,
        private readonly WalletTopUpService $topUps,
        private readonly WalletTopUpPolicy $policy,
        private readonly CommercialPaymentProofStorageService $proofStorage,
    ) {}

    public function overview(): JsonResponse
    {
        return ApiResponse::success($this->read->overview($this->business()));
    }

    public function transactions(Request $request): JsonResponse
    {
        $data = $request->validate(['kind' => ['nullable', 'in:'.implode(',', WalletTopUpReadService::TENANT_KINDS)]]);
        $page = $this->read->tenantTransactions($this->business(), $this->perPage($request), (string) ($data['kind'] ?? 'all'));

        return ApiResponse::success($page->items(), $this->meta($page));
    }

    public function topUps(Request $request): JsonResponse
    {
        $page = $this->read->tenantTopUps($this->business(), $this->perPage($request));

        return ApiResponse::success($page->items(), $this->meta($page));
    }

    public function topUp(string $topUp): JsonResponse
    {
        return ApiResponse::success($this->read->tenantTopUp($this->business(), $topUp));
    }

    public function submitTopUp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1'],
            'currency' => ['nullable', 'regex:/^[A-Za-z]{3}$/'],
            'payment_method' => ['required', 'string', 'in:'.implode(',', $this->policy->allowedMethods())],
            'reference' => ['required', 'string', 'max:160'],
            'notes' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['required', 'string', 'max:160'],
            'file' => ['required', 'file', 'max:10240'],
        ]);

        try {
            $topUp = $this->topUps->submit($this->business(), $data, $data['file'], (string) $request->user()->id);

            return ApiResponse::success($this->read->tenantTopUp($this->business(), (string) $topUp->id), [], 201);
        } catch (InvalidArgumentException|CommercialAccountingException $exception) {
            [$code, $message] = ServiceMessage::split($exception->getMessage(), 'WALLET_TOPUP_INVALID');

            return ApiResponse::error($code, $message, 422);
        }
    }

    public function topUpProof(string $topUp): StreamedResponse|JsonResponse
    {
        $record = $this->read->tenantModel($this->business(), $topUp);
        try {
            return $this->proofStorage->responseForStored($record->proof_disk, $record->proof_path, $record->proof_mime_type, (int) $record->proof_size_bytes, 'wallet-topup-proof-'.$record->id);
        } catch (RuntimeException) {
            return ApiResponse::error('WALLET_TOPUP_PROOF_UNAVAILABLE', 'Payment proof file is unavailable.', 404);
        }
    }

    private function business()
    {
        $business = CurrentBusinessResolver::get();
        abort_unless($business, 400, 'Tenant context required.');

        return $business;
    }

    private function perPage(Request $request): int
    {
        return max(1, min(100, (int) $request->query('per_page', 20)));
    }

    /** @return array<string, int> */
    private function meta($page): array
    {
        return ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()];
    }
}
