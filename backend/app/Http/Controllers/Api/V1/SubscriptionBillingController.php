<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\CommercialBilling\CommercialReceivingAccountService;
use App\Domain\SubscriptionBilling\SubscriptionBillingReadService;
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

final class SubscriptionBillingController
{
    public function __construct(private readonly SubscriptionPaymentService $payments,private readonly SubscriptionPaymentReadService $read,private readonly SubscriptionPaymentProofService $proofs,private readonly SubscriptionPaymentProofStorageService $storage,private readonly SubscriptionBillingReadService $billingRead,private readonly CommercialReceivingAccountService $receivingAccounts) {}
    public function plans(): JsonResponse { return ApiResponse::success($this->billingRead->publicPlans()); }
    public function overview(): JsonResponse { return ApiResponse::success($this->billingRead->tenantOverview($this->business())); }
    public function invoices(Request $request): JsonResponse { $data=$request->validate(['invoice_status'=>['nullable','in:finalized,superseded,voided,void'],'collection_status'=>['nullable','in:unpaid,partial,paid,superseded'],'period_start'=>['nullable','date'],'period_end'=>['nullable','date','after:period_start'],'per_page'=>['nullable','integer','min:1','max:100']]); $page=$this->billingRead->tenantInvoices($this->business(),$data); return ApiResponse::success($page->items(),['current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'per_page'=>$page->perPage(),'total'=>$page->total()]); }
    public function invoice(string $invoice): JsonResponse { return ApiResponse::success($this->billingRead->tenantInvoice($this->business(),$invoice)); }
    public function receivingAccounts(): JsonResponse { return ApiResponse::success($this->receivingAccounts->listActiveTenantAccounts()); }
    public function payments(Request $request): JsonResponse { $data=$request->validate(['status'=>['nullable','in:pending_verification,verified,rejected,reversed'],'per_page'=>['nullable','integer','min:1','max:100']]); $page=$this->read->tenantPayments($this->business(),$data); return ApiResponse::success($page->items(),['current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'per_page'=>$page->perPage(),'total'=>$page->total()]); }
    public function payment(string $payment): JsonResponse { return ApiResponse::success($this->read->tenantPayment($this->business(),$payment)); }
    public function submit(Request $request): JsonResponse { $data=$request->validate(['amount_minor'=>['required','integer','min:1'],'currency'=>['required','regex:/^[A-Za-z]{3}$/'],'payment_method'=>['required','in:bank_transfer,easypaisa,jazzcash,raast'],'external_reference'=>['nullable','string','max:160'],'notes'=>['nullable','string','max:500'],'idempotency_key'=>['nullable','string','max:160']]); try{$payment=$this->payments->submit($this->business()->id,$data,(string)$request->user()->id);return ApiResponse::success($this->read->tenantPayment($this->business(),$payment->id),[],201);}catch(InvalidArgumentException|LogicException $e){return response()->json(['message'=>$e->getMessage()],422);} }
    public function uploadProof(Request $request,string $payment): JsonResponse { $data=$request->validate(['file'=>['required','file','max:10240']]); try{$proof=$this->proofs->upload($this->business(),$payment,$data['file'],(string)$request->user()->id);return ApiResponse::success(['id'=>$proof->id,'mime_type'=>$proof->mime_type,'file_size_bytes'=>$proof->file_size_bytes,'original_name'=>$proof->original_name],[],201);}catch(InvalidArgumentException|LogicException $e){return response()->json(['message'=>$e->getMessage()],422);} }
    public function proof(string $payment): StreamedResponse|JsonResponse { try{return $this->storage->response($this->proofs->tenantProof($this->business(),$payment));}catch(RuntimeException $e){return ApiResponse::error('SUBSCRIPTION_PAYMENT_PROOF_UNAVAILABLE','Payment proof file is unavailable.',404);} }
    private function business() { $business=CurrentBusinessResolver::get(); abort_unless($business,400,'Tenant context required.'); return $business; }
}
