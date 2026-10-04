<?php

namespace App\Domain\CommercialBilling;

use App\Models\BillingAdjustment;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialBillingAccountControl;
use App\Models\OrderBillingEntry;

final class CommercialAccountExposureService
{
    /**
     * Calculate exposure breakdown for a single currency.
     *
     * @return array{
     *     currency: string,
     *     finalized_outstanding_minor: int,
     *     unbilled_fee_minor: int,
     *     unbilled_adjustments_minor: int,
     *     unbilled_accrued_minor: int,
     *     exposure_minor: int
     * }
     */
    public function calculateExposure(Business $business, string $currency): array
    {
        $currency = strtoupper(trim($currency));

        $finalizedOutstandingMinor = (int) BusinessBillingStatement::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
            ->where('currency', $currency)
            ->where('outstanding_minor', '>', 0)
            ->sum('outstanding_minor');

        $unbilledFeeMinor = (int) OrderBillingEntry::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('billing_status', OrderBillingEntry::STATUS_CHARGED)
            ->where('currency', $currency)
            ->whereDoesntHave('statementItem')
            ->sum('fee_amount_minor');

        $unbilledAdjustmentsMinor = (int) BillingAdjustment::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('currency', $currency)
            ->where(function ($query) {
                $query->whereHas('statement', function ($stmt) {
                    $stmt->where('statement_status', BusinessBillingStatement::STATUS_OPEN);
                })->orWhereHas('entry', function ($entry) {
                    $entry->where('billing_status', OrderBillingEntry::STATUS_CHARGED)
                        ->whereDoesntHave('statementItem');
                });
            })
            ->sum('amount_minor');

        $unbilledAccruedMinor = max(0, $unbilledFeeMinor + $unbilledAdjustmentsMinor);
        $exposureMinor = $finalizedOutstandingMinor + $unbilledAccruedMinor;

        return [
            'currency' => $currency,
            'finalized_outstanding_minor' => $finalizedOutstandingMinor,
            'unbilled_fee_minor' => $unbilledFeeMinor,
            'unbilled_adjustments_minor' => $unbilledAdjustmentsMinor,
            'unbilled_accrued_minor' => $unbilledAccruedMinor,
            'exposure_minor' => $exposureMinor,
        ];
    }

    /**
     * Get authoritative SuperAdmin Account Limit & Exposure payload.
     *
     * @return array<string, mixed>
     */
    public function getAccountLimitPayload(Business $business): array
    {
        $control = CommercialBillingAccountControl::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->first();

        $configured = $control !== null && $control->account_limit_minor !== null;

        $primaryCurrency = $configured
            ? strtoupper(trim($control->currency))
            : strtoupper(trim((string) ($business->currency ?: 'PKR')));

        $primaryBreakdown = $this->calculateExposure($business, $primaryCurrency);
        $exposureMinor = $primaryBreakdown['exposure_minor'];

        if ($configured) {
            $limitMinor = (int) $control->account_limit_minor;
            $accountLimit = [
                'amount_minor' => $limitMinor,
                'currency' => $control->currency,
            ];

            if ($exposureMinor <= $limitMinor) {
                $state = 'within_limit';
                $remainingHeadroomMinor = max(0, $limitMinor - $exposureMinor);
                $overLimitMinor = 0;
            } else {
                $state = 'limit_exceeded';
                $remainingHeadroomMinor = 0;
                $overLimitMinor = $exposureMinor - $limitMinor;
            }
        } else {
            $accountLimit = null;
            $state = 'not_configured';
            $remainingHeadroomMinor = null;
            $overLimitMinor = null;
        }

        // Discover all currencies associated with this business across ledger sources
        $allCurrencies = collect([
            $primaryCurrency,
            $business->currency,
            $control?->currency,
        ])
            ->merge(BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->pluck('currency'))
            ->merge(OrderBillingEntry::withoutGlobalScopes()->where('business_id', $business->id)->pluck('currency'))
            ->merge(BillingAdjustment::withoutGlobalScopes()->where('business_id', $business->id)->pluck('currency'))
            ->filter()
            ->map(fn ($c) => strtoupper(trim((string) $c)))
            ->unique()
            ->values();

        $otherCurrencies = $allCurrencies->reject(fn ($c) => $c === $primaryCurrency);
        $otherCurrencyExposure = [];

        foreach ($otherCurrencies as $otherCurrency) {
            $breakdown = $this->calculateExposure($business, $otherCurrency);
            $otherCurrencyExposure[] = [
                'currency' => $otherCurrency,
                'amount_minor' => $breakdown['exposure_minor'],
                'exposure' => [
                    'amount_minor' => $breakdown['exposure_minor'],
                    'currency' => $otherCurrency,
                ],
                'breakdown' => [
                    'finalized_outstanding_minor' => $breakdown['finalized_outstanding_minor'],
                    'unbilled_fee_minor' => $breakdown['unbilled_fee_minor'],
                    'unbilled_adjustments_minor' => $breakdown['unbilled_adjustments_minor'],
                    'unbilled_accrued_minor' => $breakdown['unbilled_accrued_minor'],
                ],
                'exposure_minor' => $breakdown['exposure_minor'],
            ];
        }

        $isRestricted = (bool) ($control?->is_restricted ?? false);
        $restriction = [
            'state' => $isRestricted ? 'restricted' : 'unrestricted',
            'is_restricted' => $isRestricted,
            'new_billable_orders_allowed' => ! $isRestricted,
            'restricted_at' => $control?->restricted_at?->toIso8601String(),
            'reason' => $isRestricted ? $control?->restriction_reason : null,
            'restricted_by_id' => $isRestricted && $control?->restricted_by_id ? (string) $control->restricted_by_id : null,
        ];

        return [
            'configured' => $configured,
            'account_limit' => $accountLimit,
            'state' => $state,
            'restriction' => $restriction,
            'exposure' => [
                'amount_minor' => $exposureMinor,
                'currency' => $primaryCurrency,
            ],
            'breakdown' => [
                'finalized_outstanding_minor' => $primaryBreakdown['finalized_outstanding_minor'],
                'unbilled_fee_minor' => $primaryBreakdown['unbilled_fee_minor'],
                'unbilled_adjustments_minor' => $primaryBreakdown['unbilled_adjustments_minor'],
                'unbilled_accrued_minor' => $primaryBreakdown['unbilled_accrued_minor'],
            ],
            'remaining_headroom_minor' => $remainingHeadroomMinor,
            'over_limit_minor' => $overLimitMinor,
            'other_currency_exposure' => $otherCurrencyExposure,
        ];
    }

    /**
     * Get simple read-only Account Protection summary for tenant overview.
     *
     * @return array<string, mixed>
     */
    public function getAccountProtectionOverview(Business $business): array
    {
        $payload = $this->getAccountLimitPayload($business);

        return [
            'configured' => $payload['configured'],
            'state' => $payload['state'],
            'account_limit' => $payload['account_limit'],
            'exposure' => $payload['exposure'],
            'remaining_headroom_minor' => $payload['remaining_headroom_minor'],
            'over_limit_minor' => $payload['over_limit_minor'],
            'restriction' => [
                'state' => $payload['restriction']['state'],
                'is_restricted' => $payload['restriction']['is_restricted'],
                'new_billable_orders_allowed' => $payload['restriction']['new_billable_orders_allowed'],
                'restricted_at' => $payload['restriction']['restricted_at'],
            ],
        ];
    }
}
