<?php

namespace App\Domain\AI\Financial;

use App\Domain\AI\Pricing\DecimalMath;
use App\Models\AiProviderCall;
use App\Models\BusinessAiSetting;
use App\Services\SensitiveDataRedactor;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

class AiProviderCallFinancializer
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_CALCULATED = 'calculated';

    public const STATUS_UNRESOLVED_FX = 'unresolved_fx';

    public const STATUS_UNRESOLVED_FEE = 'unresolved_fee';

    public const STATUS_NOT_BILLABLE = 'not_billable';

    public const STATUS_NO_PROVIDER_COST = 'no_provider_cost';

    public const STATUS_INTERNAL_ONLY = 'internal_only';

    public function __construct(
        private readonly FxRateSnapshotResolver $fxResolver,
        private readonly ManagedFeePolicyResolver $feeResolver,
    ) {}

    public function financialize(AiProviderCall $call): AiProviderCall
    {
        if ($call->metering_state !== AiProviderCall::METERING_STATE_FINALIZED) {
            return $call;
        }

        if (in_array($call->financial_status, [self::STATUS_CALCULATED, self::STATUS_NOT_BILLABLE], true)) {
            return $call;
        }

        try {
            if ($call->cost_status !== 'calculated' || $call->provider_cost_usd === null) {
                return $this->update($call, [
                    'financial_status' => self::STATUS_NO_PROVIDER_COST,
                    'financialized_at' => now(),
                    'financial_error' => 'Provider USD cost is not calculated.',
                ]);
            }

            $callTime = $call->started_at ?: $call->created_at;
            if (! $callTime instanceof CarbonInterface) {
                throw new FxRateResolutionException('Provider call has no usable financial timestamp.');
            }

            $fx = $this->fxResolver->resolve('USD', 'PKR', $callTime);
            $providerCostPkr = DecimalMath::multiply((string) $call->provider_cost_usd, (string) $fx->rate);
            $mode = $call->provider_mode;

            if ($mode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API) {
                return $this->update($call, $this->values($call, $fx, $providerCostPkr, 'not_applicable', '0.000', '0.000000000000', '0.000000000000', self::STATUS_NOT_BILLABLE, false));
            }

            // Managed runtime execution is no longer contingent on the
            // deprecated restaurant managed-fee configuration. Keep the real
            // provider cost and FX snapshot for internal accounting, while
            // explicitly marking the call as internal-only when no fee
            // snapshot is available.
            if ($mode === BusinessAiSetting::PROVIDER_MODE_MANAGED
                && (! in_array($call->managed_fee_mode_snapshot, ['global', 'custom'], true)
                    || ! $this->feeResolver->validPercent($call->managed_fee_percent_snapshot))) {
                return $this->update($call, $this->values($call, $fx, $providerCostPkr, 'not_applicable', '0.000', '0.000000000000', '0.000000000000', self::STATUS_INTERNAL_ONLY, false));
            }

            if ($mode !== BusinessAiSetting::PROVIDER_MODE_MANAGED
                || $call->managed_fee_mode_snapshot !== 'global' && $call->managed_fee_mode_snapshot !== 'custom'
                || ! $this->feeResolver->validPercent($call->managed_fee_percent_snapshot)) {
                return $this->update($call, [
                    'fx_rate_snapshot_id' => $fx->id,
                    'provider_cost_pkr' => $providerCostPkr,
                    'financial_status' => self::STATUS_UNRESOLVED_FEE,
                    'financial_error' => 'Managed fee snapshot is unavailable or invalid.',
                ]);
            }

            $feePercent = (string) $call->managed_fee_percent_snapshot;
            $feePkr = DecimalMath::percentage($providerCostPkr, $feePercent);
            $totalPkr = DecimalMath::add($providerCostPkr, $feePkr);

            return $this->update($call, $this->values($call, $fx, $providerCostPkr, $call->managed_fee_mode_snapshot, $feePercent, $feePkr, $totalPkr, self::STATUS_CALCULATED, true));
        } catch (Throwable $e) {
            $message = mb_substr(SensitiveDataRedactor::redact($e->getMessage()), 0, 1000);
            $status = $e instanceof FxRateResolutionException ? self::STATUS_UNRESOLVED_FX : self::STATUS_UNRESOLVED_FEE;
            Log::warning('AI provider call financialization unresolved: '.$message, ['provider_call_id' => $call->id, 'business_id' => $call->business_id]);

            return $this->update($call, ['financial_status' => $status, 'financial_error' => $message]);
        }
    }

    /** @return array<string, mixed> */
    private function values(AiProviderCall $call, object $fx, string $providerCostPkr, string $mode, string $percent, string $feePkr, string $totalPkr, string $status, bool $billable): array
    {
        return [
            'fx_rate_snapshot_id' => $fx->id,
            'provider_cost_pkr' => $providerCostPkr,
            'managed_fee_mode_snapshot' => $mode,
            'managed_fee_percent_snapshot' => $percent,
            'managed_service_fee_pkr' => $feePkr,
            'billable_ai_total_pkr' => $totalPkr,
            'financial_status' => $status,
            'financial_breakdown' => [
                'provider_currency' => 'USD',
                'business_currency' => 'PKR',
                'provider_cost_usd' => (string) $call->provider_cost_usd,
                'fx' => [
                    'snapshot_id' => $fx->id,
                    'base' => $fx->base_currency,
                    'quote' => $fx->quote_currency,
                    'rate' => (string) $fx->rate,
                    'source' => $fx->source,
                    'source_reference' => $fx->source_reference,
                ],
                'provider_cost_pkr' => $providerCostPkr,
                'managed_fee' => ['mode' => $mode, 'percent' => $percent, 'amount_pkr' => $feePkr],
                'billable_ai_total_pkr' => $totalPkr,
                'orderpilot_billable' => $billable,
            ],
            'financialized_at' => now(),
            'financial_error' => null,
        ];
    }

    /** @param array<string, mixed> $values */
    private function update(AiProviderCall $call, array $values): AiProviderCall
    {
        $call->forceFill($values)->save();

        return $call->refresh();
    }
}
