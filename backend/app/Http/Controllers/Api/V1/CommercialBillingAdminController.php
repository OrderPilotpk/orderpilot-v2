<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountExposureService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialAccountLimitService;
use App\Domain\CommercialBilling\CommercialAccountRestrictionService;
use App\Domain\CommercialBilling\CommercialAdminReadService;
use App\Domain\CommercialBilling\CommercialAuditService;
use App\Domain\CommercialBilling\CommercialPlatformPolicyAuditService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialReceivingAccountService;
use App\Domain\CommercialBilling\Payg\PaygPricingImpactException;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Domain\CommercialBilling\Wallet\CommissionRefundException;
use App\Domain\CommercialBilling\Wallet\CommissionRefundService;
use App\Models\Business;
use App\Models\CommercialReceivingAccount;
use App\Support\ApiResponse;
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
        private readonly CommercialAuditService $audit,
        private readonly CommercialPlatformPolicyAuditService $platformAudit,
        private readonly CommercialReceivingAccountService $receivingAccounts,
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

    public function audit(Request $request, Business $business): JsonResponse
    {
        $page = $this->read->audit($business, (int) $request->input('per_page', 30));

        return ApiResponse::success($page->items(), ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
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
            // Required only when the change would move existing restaurants to another basis or remove their cap: the number
            // of affected restaurants the SuperAdmin was shown (preview / the 409 below). Any other number is refused.
            'confirmed_affected_restaurants' => ['nullable', 'integer', 'min:0'],
        ]);

        try {
            $this->paygPricing->update(
                ['commission_basis_points' => $data['commission_basis_points'], 'max_fee_minor' => $data['max_fee_minor'], 'minimum_topup_minor' => $data['minimum_topup_minor']],
                $data['reason'],
                (string) $request->user()->id,
                ! empty($data['effective_from']) ? Carbon::parse($data['effective_from']) : null,
                isset($data['confirmed_affected_restaurants']) ? (int) $data['confirmed_affected_restaurants'] : null,
            );

            return ApiResponse::success($this->paygPricing->view());
        } catch (PaygPricingImpactException $exception) {
            return ApiResponse::error('PAYG_PRICING_IMPACT_CONFIRMATION_REQUIRED', $exception->getMessage(), 409, ['impact' => $exception->impact]);
        } catch (InvalidArgumentException|CommercialAccountingException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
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
        ]);

        return ApiResponse::success($this->paygPricing->previewImpact(
            ['max_fee_minor' => $data['max_fee_minor']], ! empty($data['effective_from']) ? Carbon::parse($data['effective_from']) : null,
        ));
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
