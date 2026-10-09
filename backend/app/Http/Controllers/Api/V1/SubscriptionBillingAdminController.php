<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\SubscriptionBilling\SubscriptionPaymentProofService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentProofStorageService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentReadService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentService;
use App\Domain\SubscriptionBilling\SubscriptionBillingReadService;
use App\Models\Business;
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
    public function __construct(private readonly SubscriptionPaymentService $payments,private readonly SubscriptionPaymentReadService $read,private readonly SubscriptionPaymentProofService $proofs,private readonly SubscriptionPaymentProofStorageService $storage,private readonly SubscriptionBillingReadService $billingRead) {}
    public function overview(): JsonResponse { return ApiResponse::success($this->billingRead->adminOverview()); }
    public function businesses(Request $request): JsonResponse { $data=$request->validate(['search'=>['nullable','string','max:120'],'status'=>['nullable','in:trialing,active,grace_period,suspended,expired,cancelled'],'plan_id'=>['nullable','string','max:100'],'payment_status'=>['nullable','in:unpaid,partial,paid'],'renewal_from'=>['nullable','date'],'renewal_to'=>['nullable','date','after_or_equal:renewal_from'],'sort'=>['nullable','in:created_at,current_period_end,status'],'direction'=>['nullable','in:asc,desc'],'per_page'=>['nullable','integer','min:1','max:100']]); $page=$this->billingRead->adminBusinesses($data); return ApiResponse::success($page->items(),['current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'per_page'=>$page->perPage(),'total'=>$page->total()]); }
    public function business(Business $business): JsonResponse { return ApiResponse::success($this->billingRead->adminBusiness($business)); }
    public function invoices(Request $request, Business $business): JsonResponse { $data=$request->validate(['invoice_status'=>['nullable','in:finalized,void'],'collection_status'=>['nullable','in:unpaid,partial,paid'],'outstanding_only'=>['nullable','boolean'],'period_start'=>['nullable','date'],'period_end'=>['nullable','date','after_or_equal:period_start'],'per_page'=>['nullable','integer','min:1','max:100']]); $page=$this->billingRead->adminBusinessInvoices($business,$data); return ApiResponse::success($page->items(),['current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'per_page'=>$page->perPage(),'total'=>$page->total()]); }
    public function invoice(Business $business, string $invoice): JsonResponse { return ApiResponse::success($this->billingRead->adminBusinessInvoice($business, $invoice)); }
    public function payments(Request $request): JsonResponse { $data=$request->validate(['business_id'=>['nullable','uuid'],'status'=>['nullable','in:pending_verification,verified,rejected,reversed'],'payment_method'=>['nullable','in:bank_transfer,easypaisa,jazzcash,raast'],'submitted_from'=>['nullable','date'],'submitted_to'=>['nullable','date','after_or_equal:submitted_from'],'search'=>['nullable','string','max:160'],'per_page'=>['nullable','integer','min:1','max:100']]); $page=$this->read->adminPayments($data); return ApiResponse::success($page->items(),['current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'per_page'=>$page->perPage(),'total'=>$page->total()]); }
    public function plans(): JsonResponse { return ApiResponse::success($this->billingRead->adminPlans()); }
    public function payment(string $payment): JsonResponse { return ApiResponse::success($this->read->adminPayment($payment)); }
    public function proof(string $payment): StreamedResponse|JsonResponse { try{return $this->storage->response($this->proofs->adminProof($payment));}catch(RuntimeException $e){return ApiResponse::error('SUBSCRIPTION_PAYMENT_PROOF_UNAVAILABLE','Payment proof file is unavailable.',404);} }
    public function verify(Request $request,string $payment): JsonResponse { $data=$request->validate(['allocations'=>['required','array','min:1'],'allocations.*.invoice_id'=>['required','uuid'],'allocations.*.amount_minor'=>['required','integer','min:1']]); try{$this->payments->verify($payment,$data['allocations'],(string)$request->user()->id);return ApiResponse::success($this->read->adminPayment($payment));}catch(InvalidArgumentException|LogicException $e){return response()->json(['message'=>$e->getMessage()],422);} }
    public function reject(Request $request,string $payment): JsonResponse { $data=$request->validate(['reason'=>['required','string','max:500']]); try{$this->payments->reject($payment,$data['reason'],(string)$request->user()->id);return ApiResponse::success($this->read->adminPayment($payment));}catch(InvalidArgumentException|LogicException $e){return response()->json(['message'=>$e->getMessage()],422);} }
    public function reverse(Request $request,string $payment): JsonResponse { $data=$request->validate(['reason'=>['required','string','max:500']]); try{$this->payments->reverse($payment,$data['reason'],(string)$request->user()->id);return ApiResponse::success($this->read->adminPayment($payment));}catch(InvalidArgumentException|LogicException $e){return response()->json(['message'=>$e->getMessage()],422);} }
}
