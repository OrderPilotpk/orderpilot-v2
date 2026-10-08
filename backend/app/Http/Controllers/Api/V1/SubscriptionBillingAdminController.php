<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\SubscriptionBilling\SubscriptionPaymentProofService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentProofStorageService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentReadService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class SubscriptionBillingAdminController
{
    public function __construct(private readonly SubscriptionPaymentService $payments,private readonly SubscriptionPaymentReadService $read,private readonly SubscriptionPaymentProofService $proofs,private readonly SubscriptionPaymentProofStorageService $storage) {}
    public function payment(string $payment): JsonResponse { return ApiResponse::success($this->read->adminPayment($payment)); }
    public function proof(string $payment): StreamedResponse|JsonResponse { try{return $this->storage->response($this->proofs->adminProof($payment));}catch(RuntimeException $e){return ApiResponse::error('SUBSCRIPTION_PAYMENT_PROOF_UNAVAILABLE','Payment proof file is unavailable.',404);} }
    public function verify(Request $request,string $payment): JsonResponse { $data=$request->validate(['allocations'=>['required','array','min:1'],'allocations.*.invoice_id'=>['required','uuid'],'allocations.*.amount_minor'=>['required','integer','min:1']]); try{$this->payments->verify($payment,$data['allocations'],(string)$request->user()->id);return ApiResponse::success($this->read->adminPayment($payment));}catch(InvalidArgumentException|LogicException $e){return response()->json(['message'=>$e->getMessage()],422);} }
    public function reject(Request $request,string $payment): JsonResponse { $data=$request->validate(['reason'=>['required','string','max:500']]); try{$this->payments->reject($payment,$data['reason'],(string)$request->user()->id);return ApiResponse::success($this->read->adminPayment($payment));}catch(InvalidArgumentException|LogicException $e){return response()->json(['message'=>$e->getMessage()],422);} }
    public function reverse(Request $request,string $payment): JsonResponse { $data=$request->validate(['reason'=>['required','string','max:500']]); try{$this->payments->reverse($payment,$data['reason'],(string)$request->user()->id);return ApiResponse::success($this->read->adminPayment($payment));}catch(InvalidArgumentException|LogicException $e){return response()->json(['message'=>$e->getMessage()],422);} }
}
