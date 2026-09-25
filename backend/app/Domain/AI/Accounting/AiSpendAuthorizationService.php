<?php

namespace App\Domain\AI\Accounting;

use App\Domain\AI\Financial\FxRateSnapshotResolver;
use App\Domain\AI\Financial\ManagedFeePolicyResolver;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Pricing\DecimalMath;
use App\Models\AiModel;
use App\Models\AiModelPricingVersion;
use App\Models\AiSpendReservation;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AiSpendAuthorizationService
{
    public function __construct(
        private readonly BusinessAiBillingAccountService $accounts,
        private readonly FxRateSnapshotResolver $fx,
        private readonly ManagedFeePolicyResolver $fees,
    ) {}

    public function authorize(AiProviderCallContext $context, string $requestedModel): AiSpendAuthorizationResult
    {
        $mode = $context->providerMode ?: BusinessAiSetting::PROVIDER_MODE_MANAGED;
        if ($mode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API) {
            return new AiSpendAuthorizationResult(true, null, 'business_api_bypass', null, '0.000000000000');
        }

        return DB::transaction(function () use ($context, $requestedModel, $mode) {
            $setting = BusinessAiBillingSetting::query()->where('business_id', $context->businessId)->lockForUpdate()->first();
            if (! $setting || ! $setting->isValidManagedConfiguration()) {
                Log::notice('Managed AI billing configuration is required before execution.', [
                    'business_id' => $context->businessId,
                    'provider_mode' => $mode,
                    'denial_code' => 'billing_configuration_required',
                ]);

                return $this->denied('billing_configuration_required', null);
            }

            $this->accounts->releaseExpired($context->businessId);
            $snapshot = $this->accounts->snapshot($context->businessId);
            $finite = $setting->billing_type === BusinessAiBillingSetting::BILLING_TYPE_PREPAID
                || $setting->postpaid_spend_limit_minor !== null;
            if ($finite && $setting->hard_stop_enabled) {
                $readiness = $this->financialReadiness($context->businessId, $requestedModel);
                if ($readiness !== null) {
                    return $this->denied($readiness, $snapshot['available_to_authorize'] ?? null);
                }
            }

            $available = $snapshot['available_to_authorize'];
            if ($finite && $setting->hard_stop_enabled && ($available === null || bccomp($available, '0', DecimalMath::SCALE) <= 0)) {
                return $this->denied('insufficient_available_budget', $available);
            }

            // No output-token bound exists in the current runtime. For hard-stop finite
            // accounts, reserve all available capacity, serializing one paid request.
            $reserved = $finite && $setting->hard_stop_enabled && $available !== null && bccomp($available, '0', DecimalMath::SCALE) > 0
                ? DecimalMath::normalize($available)
                : '0.000000000000';
            $reservation = AiSpendReservation::query()->create([
                'business_id' => $context->businessId,
                'ai_run_id' => $context->aiRunId,
                'conversation_id' => $context->conversationId,
                'provider' => 'gemini', 'provider_mode' => $context->providerMode ?: BusinessAiSetting::PROVIDER_MODE_MANAGED,
                'billing_type' => $setting->billing_type,
                'reserved_amount_pkr' => $reserved,
                'status' => AiSpendReservation::STATUS_ACTIVE,
                'expires_at' => Carbon::now()->addMinutes(10),
                'metadata' => ['authorization' => $finite && $setting->hard_stop_enabled ? 'capacity_serialization' : 'non_blocking'],
            ]);

            return new AiSpendAuthorizationResult(true, $reservation->id, $finite && $setting->hard_stop_enabled ? 'authorized_capacity_reserved' : 'authorized', $available, $reserved);
        });
    }

    private function financialReadiness(string $businessId, string $requestedModel): ?string
    {
        try {
            $this->fx->resolve('USD', 'PKR', Carbon::now());
        } catch (\Throwable) {
            return 'fx_rate_unavailable';
        }
        $fee = $this->fees->snapshot($businessId, BusinessAiSetting::PROVIDER_MODE_MANAGED);
        if ($fee['percent'] === null) {
            return 'managed_fee_unavailable';
        }
        $modelId = str_starts_with($requestedModel, 'models/') ? substr($requestedModel, 7) : $requestedModel;
        $model = AiModel::query()->where('provider', 'gemini')->where('provider_model_id', $modelId)->first();
        if (! $model) {
            return 'pricing_unavailable';
        }
        if (! AiModelPricingVersion::query()->where('ai_model_id', $model->id)->where('effective_from', '<=', Carbon::now())->where(function ($query) {
            $query->whereNull('effective_until')->orWhere('effective_until', '>', Carbon::now());
        })->exists()) {
            return 'pricing_unavailable';
        }

        return null;
    }

    private function denied(string $reason, ?string $available): AiSpendAuthorizationResult
    {
        return new AiSpendAuthorizationResult(false, null, $reason, $available, '0.000000000000');
    }
}
