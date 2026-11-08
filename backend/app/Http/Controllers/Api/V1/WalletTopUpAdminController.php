<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialPaymentProofStorageService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpReadService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Http\Controllers\Controller;
use App\Models\WalletTopUp;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** SuperAdmin side of manual wallet top-ups: see the claims, check the money arrived, then verify, reject or reverse. */
class WalletTopUpAdminController extends Controller
{
    public function __construct(
        private readonly WalletTopUpReadService $read,
        private readonly WalletTopUpService $topUps,
        private readonly CommercialPaymentProofStorageService $proofStorage,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['nullable', 'uuid'],
            'status' => ['nullable', 'in:pending_verification,verified,rejected,reversed'],
            'payment_method' => ['nullable', 'string', 'max:24'],
            'search' => ['nullable', 'string', 'max:160'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $page = $this->read->adminTopUps($data);

        return ApiResponse::success($page->items(), ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function show(string $topUp): JsonResponse
    {
        return ApiResponse::success($this->read->adminTopUp($topUp));
    }

    public function proof(string $topUp): StreamedResponse|JsonResponse
    {
        $record = WalletTopUp::withoutGlobalScopes()->findOrFail($topUp);
        try {
            return $this->proofStorage->responseForStored($record->proof_disk, $record->proof_path, $record->proof_mime_type, (int) $record->proof_size_bytes, 'wallet-topup-proof-'.$record->id);
        } catch (RuntimeException) {
            return ApiResponse::error('WALLET_TOPUP_PROOF_UNAVAILABLE', 'Payment proof file is unavailable.', 404);
        }
    }

    public function verify(Request $request, string $topUp): JsonResponse
    {
        return $this->act(fn () => $this->topUps->verify($topUp, (string) $request->user()->id), $topUp);
    }

    public function reject(Request $request, string $topUp): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->act(fn () => $this->topUps->reject($topUp, $data['reason'], (string) $request->user()->id), $topUp);
    }

    public function reverse(Request $request, string $topUp): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->act(fn () => $this->topUps->reverse($topUp, $data['reason'], (string) $request->user()->id), $topUp);
    }

    private function act(callable $action, string $topUp): JsonResponse
    {
        try {
            $action();

            return ApiResponse::success($this->read->adminTopUp($topUp));
        } catch (InvalidArgumentException|CommercialAccountingException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }
}
