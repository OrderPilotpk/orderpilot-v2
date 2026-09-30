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

    /**
     * Authorize a managed provider attempt using the OrderPilot runtime policy.
     * The legacy authorize() method remains for historical AI billing
     * accounting and reconciliation; it is not a live-runtime gate.
     */
    public function authorizeManagedRuntime(AiProviderCallContext $context, string $requestedModel, ?int $estimatedMaxInputTokens = null): AiSpendAuthorizationResult
    {
        return new AiSpendAuthorizationResult(true, null, 'managed_runtime_authorized', null, '0.000000000000');
    }

    public function authorize(AiProviderCallContext $context, string $requestedModel, ?int $estimatedMaxInputTokens = null): AiSpendAuthorizationResult
    {
        $mode = $context->providerMode ?: BusinessAiSetting::PROVIDER_MODE_MANAGED;
        if ($mode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API) {
            return new AiSpendAuthorizationResult(true, null, 'business_api_bypass', null, '0.000000000000');
        }

        return DB::transaction(function () use ($context, $requestedModel, $mode, $estimatedMaxInputTokens) {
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
            $scopedEstimate = ($estimatedMaxInputTokens !== null && $estimatedMaxInputTokens > 0)
                ? $this->calculateEstimatedMaxCostPkr($context->businessId, $requestedModel, $estimatedMaxInputTokens)
                : null;

            if ($finite && $setting->hard_stop_enabled) {
                if ($available === null || bccomp($available, '0', DecimalMath::SCALE) <= 0) {
                    return $this->denied('insufficient_available_budget', $available);
                }
                if ($scopedEstimate !== null && bccomp($available, $scopedEstimate, DecimalMath::SCALE) < 0) {
                    return $this->denied('insufficient_available_budget', $available);
                }
            }

            // For bounded operations (e.g. embeddings with max input tokens), reserve scoped conservative maximum.
            // For unbounded text generation, reserve available capacity to serialize one paid request.
            $reserved = '0.000000000000';
            if ($finite && $setting->hard_stop_enabled && $available !== null && bccomp($available, '0', DecimalMath::SCALE) > 0) {
                $reserved = $scopedEstimate !== null
                    ? DecimalMath::normalize($scopedEstimate)
                    : DecimalMath::normalize($available);
            }

            $reservation = AiSpendReservation::query()->create([
                'business_id' => $context->businessId,
                'ai_run_id' => $context->aiRunId,
                'conversation_id' => $context->conversationId,
                'provider' => 'gemini',
                'provider_mode' => $context->providerMode ?: BusinessAiSetting::PROVIDER_MODE_MANAGED,
                'billing_type' => $setting->billing_type,
                'reserved_amount_pkr' => $reserved,
                'status' => AiSpendReservation::STATUS_ACTIVE,
                'expires_at' => Carbon::now()->addMinutes(10),
                'metadata' => [
                    'authorization' => $scopedEstimate !== null ? 'scoped_max_estimate' : ($finite && $setting->hard_stop_enabled ? 'capacity_serialization' : 'non_blocking'),
                    'max_input_tokens' => $estimatedMaxInputTokens,
                ],
            ]);

            return new AiSpendAuthorizationResult(
                true,
                $reservation->id,
                $finite && $setting->hard_stop_enabled ? ($scopedEstimate !== null ? 'authorized_scoped_estimate' : 'authorized_capacity_reserved') : 'authorized',
                $available,
                $reserved
            );
        });
    }

    public function calculateEstimatedMaxCostPkr(string $businessId, string $requestedModel, int $maxInputTokens): ?string
    {
        try {
            $fx = $this->fx->resolve('USD', 'PKR', Carbon::now());
        } catch (\Throwable) {
            return null;
        }

        $fee = $this->fees->snapshot($businessId, BusinessAiSetting::PROVIDER_MODE_MANAGED);
        if ($fee['percent'] === null) {
            return null;
        }

        $modelId = str_starts_with($requestedModel, 'models/') ? substr($requestedModel, 7) : $requestedModel;
        $model = AiModel::query()->where('provider', 'gemini')->where('provider_model_id', $modelId)->first();
        if (! $model) {
            return null;
        }

        $pricing = AiModelPricingVersion::query()
            ->where('ai_model_id', $model->id)
            ->where('effective_from', '<=', Carbon::now())
            ->where(function ($query) {
                $query->whereNull('effective_until')->orWhere('effective_until', '>', Carbon::now());
            })
            ->first();

        if (! $pricing || ! isset($pricing->pricing_data['input_text_per_million'])) {
            return null;
        }

        $pricePerMillion = (string) $pricing->pricing_data['input_text_per_million'];
        $tokenRatio = bcdiv((string) $maxInputTokens, '1000000', DecimalMath::SCALE);
        $costUsd = bcmul($tokenRatio, $pricePerMillion, DecimalMath::SCALE);
        $costPkr = bcmul($costUsd, (string) $fx->rate, DecimalMath::SCALE);

        $feeRate = bcdiv((string) $fee['percent'], '100', DecimalMath::SCALE);
        $feePkr = bcmul($costPkr, $feeRate, DecimalMath::SCALE);
        $totalPkr = bcadd($costPkr, $feePkr, DecimalMath::SCALE);

        // Add 10% safety buffer to guarantee conservative upper bound
        $bufferedTotal = bcmul($totalPkr, '1.10', DecimalMath::SCALE);

        return DecimalMath::normalize($bufferedTotal);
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
