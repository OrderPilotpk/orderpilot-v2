<?php

namespace App\Domain\CommercialBilling\Contribution;

use App\Domain\AI\Pricing\DecimalMath;
use App\Models\AiProviderCall;
use App\Models\BusinessAiSetting;
use Carbon\CarbonInterface;

/**
 * OrderPilot's ESTIMATED AI provider cost, read from the per-call ledger (ai_provider_calls), per restaurant and per
 * provider/model, for a period. Read-only: it never prices, financializes or changes a call. (Phase 4, plan §5.5,
 * contract §9.)
 *
 * - The cost OrderPilot bears is `provider_cost_pkr` of MANAGED calls: provider USD price × the historical FX snapshot of the
 *   call. The legacy managed service fee and `billable_ai_total_pkr` (a retired customer mark-up) are never used here, and AI
 *   cost is never a restaurant charge (contract A-1).
 * - Restaurant-paid calls (BYOK, provider_mode `business_api`) cost OrderPilot nothing. They are counted, not costed.
 * - Every call is in exactly one bucket:
 *     resolved            USD and PKR known (status calculated / internal_only / unresolved_fee: the "fee" is the legacy mark-up,
 *                         the provider cost itself is known)
 *     unconverted         USD known, PKR not yet (no FX snapshot for the call time, or not financialized yet)
 *     unpriced            the provider price could not be calculated (cost unknown; never shown as 0)
 *     no_usage            the provider reported no billable usage (a genuine 0)
 *     metering_incomplete the call's usage was never finalized (cost unknown)
 *   Failed calls are costed like any other: a failed call with usage was still billed by the provider. Calls are attributed to
 *   the restaurant whether or not they led to an order.
 * - A call belongs to the period of its own time (started_at, else created_at), the same instant its FX snapshot is chosen
 *   for, so a cost resolved later lands in the call's original period, and figures for a past period change only while
 *   that period still has unresolved calls.
 * - Amounts are summed exactly (bcmath, 12 decimals) and rounded to paisa only by the caller.
 */
final class AiProviderCostLedger
{
    /** @return array<string, array<string, mixed>> keyed by business id */
    public function summarize(CarbonInterface $start, CarbonInterface $end, ?string $businessId = null, ?string $provider = null): array
    {
        $out = [];
        $query = AiProviderCall::withoutGlobalScopes()
            ->select(['id', 'business_id', 'provider', 'provider_mode', 'requested_model', 'actual_model', 'status', 'metering_state', 'cost_status',
                'financial_status', 'provider_cost_usd', 'provider_cost_pkr', 'input_tokens', 'output_tokens', 'total_tokens'])
            ->where(function ($q) use ($start, $end) {
                $q->where(fn ($s) => $s->whereNotNull('started_at')->where('started_at', '>=', $start)->where('started_at', '<', $end))
                    ->orWhere(fn ($c) => $c->whereNull('started_at')->where('created_at', '>=', $start)->where('created_at', '<', $end));
            })
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
            ->when($provider !== null, fn ($q) => $q->where('provider', $provider));

        foreach ($query->lazyById(1000) as $call) {
            $b = (string) $call->business_id;
            $row = $out[$b] ??= $this->emptyRow();
            $bucket = $this->bucketOf($call);
            $row['calls']++;
            if ($call->status === AiProviderCall::STATUS_FAILED) {
                $row['failed_calls']++;
            }

            if ($bucket === 'byok') {
                $row['byok']['calls']++;
                foreach (['input' => 'input_tokens', 'output' => 'output_tokens', 'total' => 'total_tokens'] as $key => $column) {
                    $row['restaurant_paid_tokens'][$key] += (int) ($call->{$column} ?? 0);
                }
                $out[$b] = $row;

                continue;
            }

            $row[$bucket]['calls']++;
            if ($bucket === 'resolved') {
                $row['resolved']['cost_usd'] = DecimalMath::add($row['resolved']['cost_usd'], (string) $call->provider_cost_usd);
                $row['resolved']['cost_pkr'] = DecimalMath::add($row['resolved']['cost_pkr'], (string) $call->provider_cost_pkr);
            } elseif ($bucket === 'unconverted') {
                $row['unconverted']['cost_usd'] = DecimalMath::add($row['unconverted']['cost_usd'], (string) $call->provider_cost_usd);
            }
            foreach (['input' => 'input_tokens', 'output' => 'output_tokens', 'total' => 'total_tokens'] as $key => $column) {
                $row['managed_tokens'][$key] += (int) ($call->{$column} ?? 0);
            }

            $model = (string) ($call->actual_model ?: $call->requested_model);
            $key = $call->provider.'|'.$model;
            $m = $row['by_model'][$key] ?? ['provider' => (string) $call->provider, 'model' => $model, 'calls' => 0, 'resolved_cost_pkr' => '0', 'resolved_cost_usd' => '0', 'unconverted_cost_usd' => '0', 'unresolved_calls' => 0];
            $m['calls']++;
            if ($bucket === 'resolved') {
                $m['resolved_cost_pkr'] = DecimalMath::add($m['resolved_cost_pkr'], (string) $call->provider_cost_pkr);
                $m['resolved_cost_usd'] = DecimalMath::add($m['resolved_cost_usd'], (string) $call->provider_cost_usd);
            } elseif ($bucket === 'unconverted') {
                $m['unconverted_cost_usd'] = DecimalMath::add($m['unconverted_cost_usd'], (string) $call->provider_cost_usd);
            }
            if (in_array($bucket, ['unconverted', 'unpriced', 'metering_incomplete'], true)) {
                $m['unresolved_calls']++;
            }
            $row['by_model'][$key] = $m;
            $out[$b] = $row;
        }

        foreach ($out as $b => $row) {
            $out[$b]['by_model'] = array_values($row['by_model']);
            // Every CAPTURED managed call has a resolved PKR cost (nothing unconverted, unpriced or unmetered). It says nothing about
            // provider invoices: per-restaurant costs are never invoice-verified (see AiProviderInvoiceService).
            $out[$b]['all_captured_managed_costs_resolved'] = $row['unconverted']['calls'] + $row['unpriced']['calls'] + $row['metering_incomplete']['calls'] === 0;
        }

        return $out;
    }

    /** The one bucket a call belongs to (see the class comment). */
    public function bucketOf(AiProviderCall $call): string
    {
        if ($call->provider_mode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API) {
            return 'byok';
        }
        if ($call->metering_state !== null && $call->metering_state !== AiProviderCall::METERING_STATE_FINALIZED) {
            return 'metering_incomplete';
        }
        if ($call->cost_status === 'no_usage') {
            return 'no_usage';
        }
        if ($call->cost_status !== 'calculated' || $call->provider_cost_usd === null) {
            return 'unpriced';
        }

        return $call->provider_cost_pkr === null ? 'unconverted' : 'resolved';
    }

    /** @return array<string, mixed> */
    private function emptyRow(): array
    {
        return [
            'calls' => 0, 'failed_calls' => 0,
            'resolved' => ['calls' => 0, 'cost_usd' => '0', 'cost_pkr' => '0'],
            'unconverted' => ['calls' => 0, 'cost_usd' => '0'],
            'unpriced' => ['calls' => 0], 'no_usage' => ['calls' => 0], 'metering_incomplete' => ['calls' => 0],
            'byok' => ['calls' => 0],
            'managed_tokens' => ['input' => 0, 'output' => 0, 'total' => 0],          // OrderPilot-paid calls only
            'restaurant_paid_tokens' => ['input' => 0, 'output' => 0, 'total' => 0],  // BYOK calls, informational
            'by_model' => [],
        ];
    }
}
