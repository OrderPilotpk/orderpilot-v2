<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountExposureService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialAccountLimitService;
use App\Domain\CommercialBilling\CommercialAccountRestrictionService;
use App\Domain\CommercialBilling\CommercialAdjustmentService;
use App\Domain\CommercialBilling\CommercialAdminReadService;
use App\Domain\CommercialBilling\CommercialAuditService;
use App\Domain\CommercialBilling\CommercialBillingReminderService;
use App\Domain\CommercialBilling\CommercialCollectionService;
use App\Domain\CommercialBilling\CommercialPaymentProofService;
use App\Domain\CommercialBilling\CommercialPaymentProofStorageService;
use App\Domain\CommercialBilling\CommercialPaymentReadService;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\CommercialPlatformPolicyAuditService;
use App\Domain\CommercialBilling\CommercialPlatformPolicyService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialReceivingAccountService;
use App\Domain\CommercialBilling\CommercialStatementPdfDownloadService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Domain\CommercialBilling\Payg\PaygPricingImpactException;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Payg\PaygChannels;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Domain\CommercialBilling\Wallet\CommissionRefundException;
use App\Domain\CommercialBilling\Wallet\CommissionRefundService;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialReceivingAccount;
use App\Support\ApiResponse;
use App\Support\BooleanQuery;
use App\Support\ServiceMessage;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CommercialBillingAdminController
{
    public function __construct(
        private readonly CommercialAdminReadService $read,
        private readonly CommercialPricingVersionService $pricing,
        private readonly CommercialStatementService $statements,
        private readonly CommercialAdjustmentService $adjustments,
        private readonly CommercialCollectionService $collections,
        private readonly CommercialPaymentReadService $paymentRead,
        private readonly CommercialPaymentService $payments,
        private readonly CommercialPaymentProofService $proofs,
        private readonly CommercialPaymentProofStorageService $proofStorage,
        private readonly CommercialAuditService $audit,
        private readonly CommercialPlatformPolicyService $platformPolicy,
        private readonly CommercialPlatformPolicyAuditService $platformAudit,
        private readonly CommercialReceivingAccountService $receivingAccounts,
        private readonly CommercialStatementPdfDownloadService $pdfDownload,
        private readonly CommercialBillingReminderService $reminderService,
        private readonly CommercialAccountExposureService $exposureService,
        private readonly CommercialAccountLimitService $limitService,
        private readonly CommercialAccountRestrictionService $restrictionService,
        private readonly PaygPricingSettingsService $paygPricing,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $data = $request->validate(['period_start' => ['nullable', 'date'], 'period_end' => ['nullable', 'date', 'after:period_start']]);

        return ApiResponse::success($this->read->overview($data));
    }

    public function businesses(Request $request): JsonResponse
    {
        BooleanQuery::normalise($request, ['outstanding_only', 'amount_due_only', 'overdue_only']);
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:120'], 'billing_status' => ['nullable', 'in:active,paused'],
            'pricing' => ['nullable', 'in:configured,missing'], 'outstanding_only' => ['nullable', 'boolean'],
            'amount_due_only' => ['nullable', 'boolean'],
            'overdue_only' => ['nullable', 'boolean'],
            'rate_min' => ['nullable', 'integer', 'min:0', 'max:10000'], 'rate_max' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'period_start' => ['nullable', 'date'], 'period_end' => ['nullable', 'date'],
            'sort' => ['nullable', 'in:name,accrued_fee,outstanding,amount_due,overdue,billable_orders,eligible_value'], 'direction' => ['nullable', 'in:asc,desc'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $page = $this->read->businesses($data);

        return ApiResponse::success($page->items(), ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function business(Business $business): JsonResponse
    {
        return ApiResponse::success($this->read->business($business));
    }

    public function updateStatus(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:active,paused'], 'reason' => ['required', 'string', 'max:500']]);
        $old = ['status' => $business->commercial_billing_status ?? 'active'];
        $business->forceFill(['commercial_billing_status' => $data['status']])->save();
        $this->audit->record($business->id, 'billing_status_changed', $business, 'user', (string) $request->user()->id, $data['reason'], null, $old, ['status' => $data['status']]);

        return ApiResponse::success(['status' => $business->commercial_billing_status]);
    }

    public function pricing(Request $request, Business $business): JsonResponse
    {
        return ApiResponse::success($this->read->pricingVersions($business)->values());
    }

    /** A price a SuperAdmin sets for a prepaid restaurant is an intentional agreement: a global PAYG change never overwrites it. */
    private function overrideMarker(Business $business): array
    {
        return app(BillingModeService::class)->isPrepaid((string) $business->id) ? ['pricing_source' => PaygPricingResolver::SOURCE_OVERRIDE] : [];
    }

    public function createPricing(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'effective_from' => ['required', 'date'], 'effective_until' => ['nullable', 'date'],
            'rate_basis_points' => ['required', 'integer', 'min:0', 'max:10000'],
            'minimum_fee_minor' => ['nullable', 'integer', 'min:0'], 'maximum_fee_minor' => ['nullable', 'integer', 'min:0'],
            'billable_sources' => ['required', 'array', 'min:1'], 'billable_sources.*' => ['string', 'max:40'],
            'eligible_value_components' => ['required', 'array', 'min:1'], 'eligible_value_components.*' => ['in:items,delivery,total'],
            'discount_treatment' => ['required', 'in:before_discount,after_discount'],
            'charge_trigger' => ['nullable', 'in:completed'], 'billing_cycle' => ['nullable', 'in:per_order'],
            'currency' => ['required', 'regex:/^[A-Za-z]{3}$/'], 'billing_model' => ['nullable', 'in:percentage'],
        ]);
        try {
            $version = $this->pricing->create($business->id, $data + $this->overrideMarker($business), (string) $request->user()->id);

            return ApiResponse::success($this->read->pricingVersions($business)->firstWhere('id', $version->id), [], 201);
        } catch (InvalidArgumentException|LogicException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function supersedePricing(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'effective_from' => ['required', 'date'], 'rate_basis_points' => ['required', 'integer', 'min:0', 'max:10000'],
            'minimum_fee_minor' => ['nullable', 'integer', 'min:0'], 'maximum_fee_minor' => ['nullable', 'integer', 'min:0'],
            'billable_sources' => ['required', 'array', 'min:1'], 'billable_sources.*' => ['string', 'max:40'],
            'eligible_value_components' => ['required', 'array', 'min:1'], 'eligible_value_components.*' => ['in:items,delivery,total'],
            'discount_treatment' => ['required', 'in:before_discount,after_discount'],
            'charge_trigger' => ['nullable', 'in:completed'], 'billing_cycle' => ['nullable', 'in:per_order'],
            'billing_model' => ['nullable', 'in:percentage'],
            'currency' => ['required', 'regex:/^[A-Za-z]{3}$/'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        try {
            $version = $this->pricing->supersede($business->id, $data + $this->overrideMarker($business), $data['reason'], (string) $request->user()->id);

            return ApiResponse::success($this->read->pricingVersions($business)->firstWhere('id', $version->id), [], 201);
        } catch (InvalidArgumentException|LogicException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function orders(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:120'], 'period_start' => ['nullable', 'date'], 'period_end' => ['nullable', 'date'], 'billing_status' => ['nullable', 'in:pending,charged,excluded'], 'source' => ['nullable', 'string', 'max:40'], 'pricing_version_id' => ['nullable', 'uuid'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $page = $this->read->orders($business, $data);

        return ApiResponse::success($page->items(), ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function order(Business $business, string $entry): JsonResponse
    {
        return ApiResponse::success($this->read->order($business, $entry));
    }

    public function statements(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:120'], 'status' => ['nullable', 'in:open,finalized'], 'collection_status' => ['nullable', 'in:unpaid,partial,paid'], 'period_start' => ['nullable', 'date'], 'period_end' => ['nullable', 'date'], 'outstanding_only' => ['nullable', 'boolean'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $page = $this->read->statements($business, $data);

        return ApiResponse::success($page->items(), ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function allStatements(Request $request): JsonResponse
    {
        $data = $request->validate(['business_id' => ['nullable', 'uuid'], 'search' => ['nullable', 'string', 'max:120'], 'status' => ['nullable', 'in:open,finalized'], 'collection_status' => ['nullable', 'in:unpaid,partial,paid'], 'period_start' => ['nullable', 'date'], 'period_end' => ['nullable', 'date'], 'outstanding_only' => ['nullable', 'boolean'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $page = $this->read->allStatements($data);

        return ApiResponse::success($page->items(), ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function payments(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['nullable', 'uuid'],
            'status' => ['nullable', 'in:pending_verification,verified,rejected,reversed'],
            'payment_method' => ['nullable', 'in:bank_transfer,easypaisa,jazzcash,raast,cash,other'],
            'submitted_from' => ['nullable', 'date'],
            'submitted_to' => ['nullable', 'date', 'after_or_equal:submitted_from'],
            'search' => ['nullable', 'string', 'max:160'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $page = $this->paymentRead->adminPayments($data);

        return ApiResponse::success($page->items(), ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function payment(string $payment): JsonResponse
    {
        return ApiResponse::success($this->paymentRead->adminPayment($payment));
    }

    public function paymentProof(string $payment): StreamedResponse|JsonResponse
    {
        try {
            return $this->proofStorage->response($this->proofs->adminProof($payment));
        } catch (RuntimeException $exception) {
            return ApiResponse::error('COMMERCIAL_PAYMENT_PROOF_UNAVAILABLE', 'Payment proof file is unavailable.', 404);
        }
    }

    public function verifyPayment(Request $request, string $payment): JsonResponse
    {
        $data = $request->validate([
            'allocations' => ['required', 'array', 'min:1'],
            'allocations.*.statement_id' => ['required', 'uuid'],
            'allocations.*.amount_minor' => ['required', 'integer', 'min:1'],
        ]);
        try {
            $this->payments->verify($payment, $data['allocations'], (string) $request->user()->id);

            return ApiResponse::success($this->paymentRead->adminPayment($payment));
        } catch (InvalidArgumentException|LogicException|CommercialAccountingException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function rejectPayment(Request $request, string $payment): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        try {
            $this->payments->reject($payment, $data['reason'], (string) $request->user()->id);

            return ApiResponse::success($this->paymentRead->adminPayment($payment));
        } catch (InvalidArgumentException|LogicException|CommercialAccountingException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function reversePayment(Request $request, string $payment): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        try {
            $this->payments->reverse($payment, $data['reason'], (string) $request->user()->id);

            return ApiResponse::success($this->paymentRead->adminPayment($payment));
        } catch (InvalidArgumentException|LogicException|CommercialAccountingException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function generateStatement(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate(['period_start' => ['required', 'date'], 'period_end' => ['required', 'date', 'after:period_start']]);
        try {
            $statement = $this->statements->generateDraft($business->id, Carbon::parse($data['period_start'], $business->timezone), Carbon::parse($data['period_end'], $business->timezone), (string) $request->user()->id);

            return ApiResponse::success($this->read->statement($business, $statement->id), [], 201);
        } catch (InvalidArgumentException|LogicException|CommercialAccountingException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function statement(Business $business, string $statement): JsonResponse
    {
        return ApiResponse::success($this->read->statement($business, $statement));
    }

    public function statementPdf(Business $business, string $statement): Response|JsonResponse
    {
        $record = BusinessBillingStatement::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->whereKey($statement)
            ->first();

        if ($record === null) {
            return $this->pdfDownload->unavailableResponse();
        }

        return $this->pdfDownload->download($record);
    }

    public function adjustments(Request $request, Business $business): JsonResponse
    {
        $page = $this->read->adjustments($business, (int) $request->input('per_page', 20));

        return ApiResponse::success($page->items(), ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function addAdjustment(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate(['amount_minor' => ['required', 'integer', 'not_in:0'], 'reason' => ['required', 'string', 'max:500'], 'statement_id' => ['nullable', 'uuid'], 'order_billing_entry_id' => ['nullable', 'uuid'], 'adjustment_type' => ['nullable', 'in:refund,waiver,manual_adjustment,correction'], 'currency' => ['nullable', 'regex:/^[A-Za-z]{3}$/'], 'reference' => ['nullable', 'string', 'max:120'], 'idempotency_key' => ['nullable', 'string', 'max:160']]);
        try {
            $adjustment = $this->adjustments->add($business->id, array_merge($data, ['business_billing_statement_id' => $data['statement_id'] ?? null, 'recorded_by_type' => 'user', 'recorded_by_id' => (string) $request->user()->id]));

            return ApiResponse::success(['id' => $adjustment->id, 'amount_minor' => $adjustment->amount_minor, 'reason' => $adjustment->reason], [], 201);
        } catch (InvalidArgumentException|LogicException|CommercialAccountingException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function reverseAdjustment(Request $request, Business $business, string $adjustment): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500'], 'reference' => ['nullable', 'string', 'max:160'], 'idempotency_key' => ['nullable', 'string', 'max:160']]);
        try {
            $reversal = $this->adjustments->reverse($business->id, $adjustment, $data['reason'], array_merge($data, ['recorded_by_type' => 'user', 'recorded_by_id' => (string) $request->user()->id]));

            return ApiResponse::success(['id' => $reversal->id, 'amount_minor' => $reversal->amount_minor, 'reversal_of_id' => $reversal->reversal_of_id], [], 201);
        } catch (InvalidArgumentException|LogicException|CommercialAccountingException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function finalize(Request $request, Business $business, string $statement): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $record = BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->whereKey($statement)->firstOrFail();
        try {
            $final = $this->statements->finalize($record, (string) $request->user()->id, $data['reason']);

            return ApiResponse::success(['id' => $final->id, 'status' => $final->statement_status, 'finalized_at' => $final->finalized_at?->toIso8601String(), 'due_at' => $final->due_at?->toIso8601String()]);
        } catch (InvalidArgumentException|LogicException|CommercialAccountingException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function collections(Request $request, Business $business, string $statement): JsonResponse
    {
        $data = $request->validate(['amount_minor' => ['required', 'integer', 'min:1'], 'reference' => ['nullable', 'string', 'max:160'], 'notes' => ['nullable', 'string', 'max:500'], 'idempotency_key' => ['nullable', 'string', 'max:160'], 'collected_at' => ['nullable', 'date']]);
        try {
            $collection = $this->collections->record($business->id, $statement, (int) $data['amount_minor'], array_merge($data, ['recorded_by_type' => 'user', 'recorded_by_id' => (string) $request->user()->id]));

            return ApiResponse::success(['id' => $collection->id, 'amount_minor' => $collection->amount_minor, 'status' => $collection->status], [], 201);
        } catch (InvalidArgumentException|LogicException|CommercialAccountingException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function reverseCollection(Request $request, Business $business, string $collection): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500'], 'reference' => ['nullable', 'string', 'max:160'], 'idempotency_key' => ['nullable', 'string', 'max:160']]);
        try {
            $reversal = $this->collections->reverse($business->id, $collection, $data['reason'], array_merge($data, ['recorded_by_type' => 'user', 'recorded_by_id' => (string) $request->user()->id]));

            return ApiResponse::success(['id' => $reversal->id, 'status' => $reversal->status, 'amount_minor' => $reversal->amount_minor]);
        } catch (InvalidArgumentException|LogicException|CommercialAccountingException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function audit(Request $request, Business $business): JsonResponse
    {
        $page = $this->read->audit($business, (int) $request->input('per_page', 30));

        return ApiResponse::success($page->items(), ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function getPlatformPolicy(): JsonResponse
    {
        return ApiResponse::success($this->platformPolicy->getPolicyView());
    }

    public function updatePlatformPolicy(Request $request): JsonResponse
    {
        $forbidden = [
            'billing_frequency', 'frequency', 'week_start', 'billing_model', 'charge_trigger', 'billing_cycle',
            'pre_due_days', 'overdue_days', 'due_date', 'bill_ready', 'reminder_schedule', 'schedule', 'editable_schedule', 'automatic_reminders',
        ];
        foreach ($forbidden as $field) {
            if ($request->has($field)) {
                return response()->json([
                    'message' => "Field '{$field}' is a read-only V1 policy invariant and cannot be modified.",
                    'errors' => [$field => ["Field '{$field}' is a read-only V1 policy invariant and cannot be modified."]],
                ], 422);
            }
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'default_rate_basis_points' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'default_billable_sources' => ['nullable', 'array', 'min:1'],
            'default_billable_sources.*' => ['string', 'in:whatsapp_ai,table_qr,web'],
            'default_eligible_components' => ['nullable', 'array', 'min:1'],
            'default_eligible_components.*' => ['string', 'in:items,delivery,total'],
            'default_discount_treatment' => ['nullable', 'string', 'in:before_discount,after_discount'],
            'payment_terms_days' => ['nullable', 'integer', 'min:1', 'max:30'],
            'pdf_generation_enabled' => ['sometimes', 'boolean'],
            'reminders_enabled' => ['sometimes', 'boolean'],
        ]);

        $mutableFields = [
            'default_rate_basis_points',
            'default_billable_sources',
            'default_eligible_components',
            'default_discount_treatment',
            'payment_terms_days',
            'pdf_generation_enabled',
            'reminders_enabled',
        ];

        $hasMutableField = false;
        foreach ($mutableFields as $field) {
            if (array_key_exists($field, $data)) {
                $hasMutableField = true;
                break;
            }
        }

        if (! $hasMutableField) {
            return response()->json([
                'message' => 'COMMERCIAL_POLICY_EMPTY_MUTATION: At least one mutable policy field must be provided.',
                'errors' => ['policy' => ['At least one mutable policy field must be provided.']],
            ], 422);
        }

        if (isset($data['default_eligible_components']) && is_array($data['default_eligible_components'])) {
            $components = $data['default_eligible_components'];
            if (in_array('total', $components, true) && count($components) > 1) {
                return response()->json([
                    'message' => 'COMMERCIAL_PRICING_POLICY_INVALID: Total cannot be combined with items or delivery.',
                    'errors' => ['default_eligible_components' => ['Total cannot be combined with items or delivery.']],
                ], 422);
            }
        }

        try {
            $this->platformPolicy->updatePolicy($data, $data['reason'], (string) $request->user()?->id);

            return ApiResponse::success($this->platformPolicy->getPolicyView());
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    /** The prepaid PAYG terms: what is in force, what is scheduled, the limits and the full history. */
    public function getPaygPricing(): JsonResponse
    {
        return ApiResponse::success($this->paygPricing->view());
    }

    /** Saves a new immutable version of the PAYG terms. Every field and a reason are required; the effective time defaults to now. */
    public function updatePaygPricing(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'commission_basis_points' => ['required', 'integer', 'min:0', 'max:'.PaygPricingSettingsService::MAX_COMMISSION_BASIS_POINTS],
            // Always sent; null means "no per-order maximum" (Phase 3 terms), a number is a cap in paisa.
            'max_fee_minor' => ['present', 'nullable', 'integer', 'min:1', 'max:'.PaygPricingSettingsService::MAX_FEE_MINOR_LIMIT],
            'minimum_topup_minor' => ['required', 'integer', 'min:'.PaygPricingSettingsService::MIN_TOPUP_MINOR_LOW, 'max:'.PaygPricingSettingsService::MIN_TOPUP_MINOR_HIGH],
            'effective_from' => ['nullable', 'date'],
            // Which channels are charged commission and on what price. Left out, the terms in force keep theirs. An empty list
            // is valid: no channel is charged.
            'billable_channels' => ['sometimes', 'array'],
            'billable_channels.*' => ['string', 'distinct', 'in:'.implode(',', PaygChannels::keys())],
            'discount_basis' => ['sometimes', 'string', 'in:'.implode(',', PaygChannels::DISCOUNT_BASES)],
            // Required only when the change would move existing restaurants to another basis or remove their cap: the number
            // of affected restaurants the SuperAdmin was shown (preview / the 409 below). Any other number is refused.
            'confirmed_affected_restaurants' => ['nullable', 'integer', 'min:0'],
        ]);

        try {
            $this->paygPricing->update(
                ['commission_basis_points' => $data['commission_basis_points'], 'max_fee_minor' => $data['max_fee_minor'], 'minimum_topup_minor' => $data['minimum_topup_minor']]
                    + array_intersect_key($data, ['billable_channels' => 1, 'discount_basis' => 1]),
                $data['reason'],
                (string) $request->user()->id,
                ! empty($data['effective_from']) ? Carbon::parse($data['effective_from']) : null,
                isset($data['confirmed_affected_restaurants']) ? (int) $data['confirmed_affected_restaurants'] : null,
            );

            return ApiResponse::success($this->paygPricing->view());
        } catch (PaygPricingImpactException $exception) {
            [, $message] = $this->splitServiceMessage($exception->getMessage());

            return ApiResponse::error('PAYG_PRICING_IMPACT_CONFIRMATION_REQUIRED', $message, 409, ['impact' => $exception->impact]);
        } catch (InvalidArgumentException|CommercialAccountingException $exception) {
            [$code, $message] = $this->splitServiceMessage($exception->getMessage(), 'PAYG_PRICING_INVALID');

            return ApiResponse::error($code, $message, 422);
        }
    }

    /**
     * Services report "CODE: plain sentence". The API returns the code and the sentence separately (standard error envelope),
     * so the raw code never reaches a person.
     *
     * @return array{0: string, 1: string}
     */
    private function splitServiceMessage(string $raw, string $fallbackCode = 'REQUEST_FAILED'): array
    {
        return ServiceMessage::split($raw, $fallbackCode);
    }

    /**
     * SuperAdmin-only FULL refund of one order's wallet commission (billing contract §8, D6). The order status is not changed
     * and the order money is not refunded. A retry with the same idempotency key returns the first result.
     */
    public function refundOrderCommission(Request $request, string $business, string $order): JsonResponse
    {
        $data = $request->validate([
            'reason_code' => ['required', 'string', 'in:'.implode(',', CommissionRefundService::REASON_CODES)],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:160'],
        ]);

        try {
            $result = app(CommissionRefundService::class)
                ->refund($business, $order, $data['reason_code'], $data['reason'], $data['idempotency_key'], (string) $request->user()->id);
        } catch (CommissionRefundException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        }

        return ApiResponse::success($result->toArray());
    }

    /** What a proposed PAYG terms change would do to existing restaurants. Saves nothing. */
    public function previewPaygPricingImpact(Request $request): JsonResponse
    {
        $data = $request->validate([
            'max_fee_minor' => ['present', 'nullable', 'integer', 'min:1', 'max:'.PaygPricingSettingsService::MAX_FEE_MINOR_LIMIT],
            'effective_from' => ['nullable', 'date'],
            'billable_channels' => ['sometimes', 'array'],
            'billable_channels.*' => ['string', 'distinct', 'in:'.implode(',', PaygChannels::keys())],
            'discount_basis' => ['sometimes', 'string', 'in:'.implode(',', PaygChannels::DISCOUNT_BASES)],
        ]);

        try {
            return ApiResponse::success($this->paygPricing->previewImpact(
                ['max_fee_minor' => $data['max_fee_minor']] + array_intersect_key($data, ['billable_channels' => 1, 'discount_basis' => 1]), ! empty($data['effective_from']) ? Carbon::parse($data['effective_from']) : null,
            ));
        } catch (InvalidArgumentException|CommercialAccountingException $exception) {
            [$code, $message] = $this->splitServiceMessage($exception->getMessage(), 'PAYG_PRICING_INVALID');

            return ApiResponse::error($code, $message, 422);
        }
    }

    public function receivingAccounts(): JsonResponse
    {
        $accounts = $this->receivingAccounts->listAdminAccounts()
            ->map(fn (CommercialReceivingAccount $account) => $this->receivingAccounts->formatAdminAccount($account))
            ->values();

        return ApiResponse::success($accounts);
    }

    public function createReceivingAccount(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'method' => ['required', 'string', 'in:bank_transfer,raast,easypaisa,jazzcash'],
            'label' => ['required', 'string', 'max:100'],
            'provider_name' => ['nullable', 'string', 'max:100'],
            'account_title' => ['required', 'string', 'max:120'],
            'account_number' => ['nullable', 'string', 'max:50'],
            'iban' => ['nullable', 'string', 'max:50'],
            'raast_id' => ['nullable', 'string', 'max:50'],
            'instructions' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['nullable', 'boolean'],
            'display_order' => ['nullable', 'integer', 'min:0'],
        ]);

        try {
            $account = $this->receivingAccounts->create($data, $data['reason'], (string) $request->user()?->id);

            return ApiResponse::success($this->receivingAccounts->formatAdminAccount($account), [], 201);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function updateReceivingAccount(Request $request, string $account): JsonResponse
    {
        $record = CommercialReceivingAccount::query()->findOrFail($account);

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'method' => ['nullable', 'string', 'in:bank_transfer,raast,easypaisa,jazzcash'],
            'label' => ['nullable', 'string', 'max:100'],
            'provider_name' => ['nullable', 'string', 'max:100'],
            'account_title' => ['nullable', 'string', 'max:120'],
            'account_number' => ['nullable', 'string', 'max:50'],
            'iban' => ['nullable', 'string', 'max:50'],
            'raast_id' => ['nullable', 'string', 'max:50'],
            'instructions' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['nullable', 'boolean'],
            'display_order' => ['nullable', 'integer', 'min:0'],
        ]);

        try {
            $updated = $this->receivingAccounts->update($record, $data, $data['reason'], (string) $request->user()?->id);

            return ApiResponse::success($this->receivingAccounts->formatAdminAccount($updated));
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function setupAudit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $this->platformAudit->listPaginated($data);

        return ApiResponse::success($page->items(), [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ]);
    }

    public function reminders(Business $business): JsonResponse
    {
        return ApiResponse::success($this->reminderService->getDashboardReminderState($business));
    }

    public function accountLimit(Business $business): JsonResponse
    {
        return ApiResponse::success($this->exposureService->getAccountLimitPayload($business));
    }

    public function updateAccountLimit(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'account_limit_minor' => ['present', 'nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:1', 'max:500'],
        ]);

        try {
            $payload = $this->limitService->update(
                $business->id,
                $data,
                (string) $request->user()->id
            );

            return ApiResponse::success($payload);
        } catch (InvalidArgumentException|CommercialAccountingException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function updateRestriction(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'restricted' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:1', 'max:500'],
        ]);

        try {
            $payload = $this->restrictionService->update(
                $business->id,
                $data,
                (string) $request->user()->id
            );

            return ApiResponse::success($payload);
        } catch (InvalidArgumentException|CommercialAccountingException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }
}
