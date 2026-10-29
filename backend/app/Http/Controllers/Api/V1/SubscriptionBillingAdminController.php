<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Billing\BillingModelSwitchService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentProofService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentProofStorageService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentReadService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentService;
use App\Domain\SubscriptionBilling\SubscriptionBillingReadService;
use App\Domain\SubscriptionBilling\SubscriptionPlanAdminService;
use App\Domain\SubscriptionBilling\TrialExtensionService;
use App\Domain\SubscriptionBilling\SubscriptionPlanChangeService;
use App\Domain\SubscriptionBilling\BusinessOperationalHoldService;
use App\Domain\SubscriptionBilling\BusinessBillingAuditReadService;
use App\Models\Business;
use App\Models\Plan;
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
    public function __construct(
        private readonly SubscriptionPaymentService $payments,
        private readonly SubscriptionPaymentReadService $read,
        private readonly SubscriptionPaymentProofService $proofs,
        private readonly SubscriptionPaymentProofStorageService $storage,
        private readonly SubscriptionBillingReadService $billingRead,
        private readonly SubscriptionPlanAdminService $planAdmin,
        private readonly TrialExtensionService $trialExtensions,
        private readonly SubscriptionPlanChangeService $planChanges,
        private readonly BillingModelSwitchService $modelSwitches,
        private readonly BusinessOperationalHoldService $operationalHolds,
        private readonly BusinessBillingAuditReadService $billingAudit,
    ) {}

    public function overview(): JsonResponse { return ApiResponse::success($this->billingRead->adminOverview()); }
    public function businesses(Request $request): JsonResponse { $data=$request->validate(['search'=>['nullable','string','max:120'],'status'=>['nullable','in:trialing,active,grace_period,suspended,expired,cancelled'],'plan_id'=>['nullable','string','max:100'],'payment_status'=>['nullable','in:unpaid,partial,paid'],'renewal_from'=>['nullable','date'],'renewal_to'=>['nullable','date','after_or_equal:renewal_from'],'sort'=>['nullable','in:created_at,current_period_end,status'],'direction'=>['nullable','in:asc,desc'],'per_page'=>['nullable','integer','min:1','max:100']]); $page=$this->billingRead->adminBusinesses($data); return ApiResponse::success($page->items(),['current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'per_page'=>$page->perPage(),'total'=>$page->total()]); }
    public function business(Business $business): JsonResponse { return ApiResponse::success($this->billingRead->adminBusiness($business)); }
    public function billingAudit(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate(['page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $result = $this->billingAudit->paginate($business, (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 20));
        return ApiResponse::success($result['data'], $result['meta']);
    }
    public function previewOperationalHold(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate(['hold' => ['required', 'boolean']]);
        return ApiResponse::success($this->operationalHolds->preview($business, (bool) $data['hold']));
    }
    public function confirmOperationalHold(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'hold' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:1', 'max:500'],
            'idempotency_key' => ['required', 'uuid'],
            'state_version' => ['required', 'string', 'size:64'],
        ]);
        try {
            return ApiResponse::success($this->operationalHolds->confirm($business, (bool) $data['hold'], $data['reason'], $data['idempotency_key'], $data['state_version'], (string) $request->user()->id));
        } catch (LogicException $e) {
            return response()->json(['message' => $e->getMessage()], str_contains($e->getMessage(), 'STALE_PREVIEW') || str_contains($e->getMessage(), 'IDEMPOTENCY_CONFLICT') ? 409 : 422);
        }
    }
    public function invoices(Request $request, Business $business): JsonResponse { $data=$request->validate(['invoice_status'=>['nullable','in:finalized,superseded,voided,void'],'collection_status'=>['nullable','in:unpaid,partial,paid,superseded'],'outstanding_only'=>['nullable','boolean'],'period_start'=>['nullable','date'],'period_end'=>['nullable','date','after_or_equal:period_start'],'per_page'=>['nullable','integer','min:1','max:100']]); $page=$this->billingRead->adminBusinessInvoices($business,$data); return ApiResponse::success($page->items(),['current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'per_page'=>$page->perPage(),'total'=>$page->total()]); }
    public function invoice(Business $business, string $invoice): JsonResponse { return ApiResponse::success($this->billingRead->adminBusinessInvoice($business, $invoice)); }
    public function payments(Request $request): JsonResponse { $data=$request->validate(['business_id'=>['nullable','uuid'],'status'=>['nullable','in:pending_verification,verified,rejected,reversed'],'payment_method'=>['nullable','in:bank_transfer,easypaisa,jazzcash,raast'],'submitted_from'=>['nullable','date'],'submitted_to'=>['nullable','date','after_or_equal:submitted_from'],'search'=>['nullable','string','max:160'],'per_page'=>['nullable','integer','min:1','max:100']]); $page=$this->read->adminPayments($data); return ApiResponse::success($page->items(),['current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'per_page'=>$page->perPage(),'total'=>$page->total()]); }
    public function plans(): JsonResponse { return ApiResponse::success($this->billingRead->adminPlans()); }
    public function plan(Plan $plan): JsonResponse { return ApiResponse::success($this->billingRead->adminPlanDetail($plan)); }
    public function planSubscribers(Request $request, Plan $plan): JsonResponse { $data=$request->validate(['per_page'=>['nullable','integer','min:1','max:100']]); $page=$this->billingRead->adminPlanSubscribers($plan,(int)($data['per_page']??20)); return ApiResponse::success($page->items(),['current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'per_page'=>$page->perPage(),'total'=>$page->total()]); }

    public function previewTrialExtension(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate(['new_trial_ends_on' => ['required', 'date_format:Y-m-d']]);
        return ApiResponse::success($this->trialExtensions->preview($business, $data['new_trial_ends_on']));
    }

    public function confirmTrialExtension(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'new_trial_ends_on' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:1', 'max:500'],
            'idempotency_key' => ['required', 'uuid'],
            'state_version' => ['required', 'string', 'size:64'],
        ]);
        try {
            $result = $this->trialExtensions->confirm($business, $data['new_trial_ends_on'], $data['reason'], $data['idempotency_key'], $data['state_version'], (string) $request->user()->id);
            return ApiResponse::success($result);
        } catch (LogicException $e) {
            $status = str_contains($e->getMessage(), 'STALE_PREVIEW') || str_contains($e->getMessage(), 'IDEMPOTENCY_CONFLICT') ? 409 : 422;
            return response()->json(['message' => $e->getMessage()], $status);
        }
    }

    public function planChange(Business $business): JsonResponse { return ApiResponse::success($this->planChanges->pending($business)); }
    public function previewPlanChange(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate(['target_version_id' => ['required', 'uuid']]);
        return ApiResponse::success($this->planChanges->preview($business, $data['target_version_id']));
    }
    public function confirmPlanChange(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate(['target_version_id' => ['required', 'uuid'], 'reason' => ['required', 'string', 'max:500'], 'idempotency_key' => ['required', 'uuid'], 'state_version' => ['required', 'string', 'size:64']]);
        try { return ApiResponse::success($this->planChanges->confirm($business, $data['target_version_id'], $data['reason'], $data['idempotency_key'], $data['state_version'], (string) $request->user()->id)); }
        catch (LogicException $e) { return response()->json(['message' => $e->getMessage()], str_contains($e->getMessage(), 'STALE') || str_contains($e->getMessage(), 'CONFLICT') ? 409 : 422); }
    }
    public function cancelPlanChange(Request $request, Business $business, string $change): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        try { return ApiResponse::success($this->planChanges->cancel($business, $change, $data['reason'], (string) $request->user()->id)); }
        catch (LogicException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function previewModelSwitch(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate(['target_model' => ['required', 'in:pay_per_order,monthly_subscription'], 'plan_version_id' => ['nullable', 'uuid']]);
        return ApiResponse::success($this->modelSwitches->preview($business, $data['target_model'], $data['plan_version_id'] ?? null));
    }

    public function confirmModelSwitch(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'target_model' => ['required', 'in:pay_per_order,monthly_subscription'],
            'plan_version_id' => ['nullable', 'uuid'],
            'reason' => ['required', 'string', 'min:1', 'max:500'],
            'idempotency_key' => ['required', 'uuid'],
            'state_version' => ['required', 'string', 'size:64'],
        ]);
        try {
            return ApiResponse::success($this->modelSwitches->confirm($business, $data['target_model'], $data['plan_version_id'] ?? null,
                $data['reason'], $data['idempotency_key'], $data['state_version'], (string) $request->user()->id));
        } catch (LogicException $e) {
            return response()->json(['message' => $e->getMessage()], str_contains($e->getMessage(), 'STALE') || str_contains($e->getMessage(), 'CONFLICT') ? 409 : 422);
        }
    }

    public function storePlan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'slug' => ['required', 'string', 'min:1', 'max:100', 'alpha_dash'],
            'description' => ['nullable', 'string', 'max:500'],
            'price_minor' => ['required', 'integer', 'min:0'],
            'currency' => ['nullable', 'string', 'in:PKR,pkr'],
            'staff_limit' => ['required', 'integer', 'min:1'],
            'features' => ['required', 'array'],
            'is_public' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'effective_from' => ['nullable', 'date'],
            'reason' => ['required', 'string', 'min:1', 'max:500'],
        ]);

        try {
            $plan = $this->planAdmin->createPlan($data, (string) $request->user()->id);
            return ApiResponse::success($this->billingRead->adminPlanDetail($plan), [], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function updatePlan(Request $request, Plan $plan): JsonResponse
    {
        if ($request->hasAny(['price_minor', 'staff_limit', 'features', 'features_snapshot', 'currency', 'is_active', 'is_public'])) {
            return response()->json([
                'message' => 'SUBSCRIPTION_PLAN_IMMUTABLE: Financial terms require a new version; availability requires publish, unpublish, or archive actions.',
            ], 422);
        }

        $data = $request->validate([
            'name' => ['nullable', 'string', 'min:1', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_public' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $updated = $this->planAdmin->updatePlan($plan, $data, (string) $request->user()->id);
            return ApiResponse::success($this->billingRead->adminPlanDetail($updated));
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function createPlanVersion(Request $request, Plan $plan): JsonResponse
    {
        $data = $request->validate([
            'price_minor' => ['required', 'integer', 'min:0'],
            'currency' => ['nullable', 'string', 'in:PKR,pkr'],
            'staff_limit' => ['required', 'integer', 'min:1'],
            'features' => ['required', 'array'],
            'effective_from' => ['required', 'date'],
            'reason' => ['required', 'string', 'min:1', 'max:500'],
        ]);

        try {
            $this->planAdmin->createVersion($plan, $data, (string) $request->user()->id);
            return ApiResponse::success($this->billingRead->adminPlanDetail($plan->fresh()), [], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function publishPlan(Request $request, Plan $plan): JsonResponse
    {
        try {
            $plan = $this->planAdmin->publish($plan, (string) $request->user()->id);
            return ApiResponse::success($this->billingRead->adminPlanDetail($plan));
        } catch (LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function unpublishPlan(Request $request, Plan $plan): JsonResponse
    {
        $plan = $this->planAdmin->unpublish($plan, (string) $request->user()->id);
        return ApiResponse::success($this->billingRead->adminPlanDetail($plan));
    }

    public function archivePlan(Request $request, Plan $plan): JsonResponse
    {
        $plan = $this->planAdmin->archive($plan, (string) $request->user()->id);
        return ApiResponse::success($this->billingRead->adminPlanDetail($plan));
    }

    public function payment(string $payment): JsonResponse { return ApiResponse::success($this->read->adminPayment($payment)); }
    public function proof(string $payment): StreamedResponse|JsonResponse { try{return $this->storage->response($this->proofs->adminProof($payment));}catch(RuntimeException $e){return ApiResponse::error('SUBSCRIPTION_PAYMENT_PROOF_UNAVAILABLE','Payment proof file is unavailable.',404);} }
    public function verify(Request $request,string $payment): JsonResponse { $data=$request->validate(['allocations'=>['required','array','min:1'],'allocations.*.invoice_id'=>['required','uuid'],'allocations.*.amount_minor'=>['required','integer','min:1']]); try{$this->payments->verify($payment,$data['allocations'],(string)$request->user()->id);return ApiResponse::success($this->read->adminPayment($payment));}catch(InvalidArgumentException|LogicException $e){return response()->json(['message'=>$e->getMessage()],422);} }
    public function reject(Request $request,string $payment): JsonResponse { $data=$request->validate(['reason'=>['required','string','max:500']]); try{$this->payments->reject($payment,$data['reason'],(string)$request->user()->id);return ApiResponse::success($this->read->adminPayment($payment));}catch(InvalidArgumentException|LogicException $e){return response()->json(['message'=>$e->getMessage()],422);} }
    public function reverse(Request $request,string $payment): JsonResponse { $data=$request->validate(['reason'=>['required','string','max:500']]); try{$this->payments->reverse($payment,$data['reason'],(string)$request->user()->id);return ApiResponse::success($this->read->adminPayment($payment));}catch(InvalidArgumentException|LogicException $e){return response()->json(['message'=>$e->getMessage()],422);} }
}
