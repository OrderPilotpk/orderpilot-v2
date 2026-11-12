<?php

namespace App\Domain\CommercialBilling\Contribution;

use App\Domain\AI\Pricing\DecimalMath;
use App\Domain\CommercialBilling\CommercialMoney;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\OrderBillingEntry;
use App\Models\WalletTransaction;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Per-restaurant contribution for a period (Phase 4, plan §5.5, contract §9). SuperAdmin-only and read-only: every figure is
 * derived from immutable source rows, and nothing is written.
 *
 *   gross commission      charged order billing entries whose order completed in the period (the same rule as the Finance
 *                         overview), weekly and prepaid alike
 *   commission refunded   SuperAdmin refunds (wallet reversals of order debits) posted in the period (contract R-4)
 *   net commission        gross − refunded
 *   AI provider cost      OrderPilot's ESTIMATED provider cost of the restaurant's managed AI calls in the period
 *                         (AiProviderCostLedger), unresolved calls counted separately, never as 0
 *   contribution          net commission − estimated, resolved AI provider cost
 *
 * It is "contribution after estimated AI provider cost": Meta messaging, other direct costs and overhead are not in it (not
 * tracked yet), and it is not profit. Wallet top-ups are reported beside it as restaurant money received; they are never
 * revenue and never enter it. AI cost is OrderPilot's expense and never a restaurant charge.
 *
 * Rounding: each restaurant's exact AI cost is rounded half-up to paisa once, and platform totals are the sums of the
 * rounded restaurant rows, so the table always adds up.
 */
final class RestaurantContributionService
{
    public const LABEL = 'Contribution after estimated AI provider cost (before Meta messaging, other direct costs and overhead)';

    public function __construct(private readonly AiProviderCostLedger $ai) {}

    /** @return array{period: array<string, string>, rows: list<array<string, mixed>>, totals: array<string, mixed>, notes: array<string, string>} */
    public function forPeriod(CarbonInterface $start, CarbonInterface $end, ?string $businessId = null): array
    {
        $gross = $this->grossCommission($start, $end, $businessId);
        $refunded = $this->refundedCommission($start, $end, $businessId);
        $topUps = $this->netTopUps($start, $end, $businessId);
        $ai = $this->ai->summarize($start, $end, $businessId);

        $ids = array_values(array_unique(array_merge(array_keys($gross), array_keys($refunded), array_keys($topUps), array_keys($ai))));
        $names = Business::withTrashed()->whereIn('id', $ids)->pluck('name', 'id')->all();

        $rows = [];
        foreach ($ids as $id) {
            $rows[] = $this->row($id, $names[$id] ?? null, $gross[$id] ?? 0, $refunded[$id] ?? 0, $topUps[$id] ?? 0, $ai[$id] ?? null);
        }
        usort($rows, fn (array $a, array $b) => $a['contribution']['minor'] <=> $b['contribution']['minor'] ?: strcmp((string) $a['business']['name'], (string) $b['business']['name']));

        return [
            'period' => ['start' => $start->toIso8601String(), 'end' => $end->toIso8601String(), 'semantics' => '[start,end)'],
            'rows' => $rows,
            'totals' => $this->totals($rows),
            'notes' => [
                'label' => self::LABEL,
                'ai_cost_basis' => 'estimated',
                'ai_cost_basis_detail' => 'Provider usage × provider price catalog × historical FX per call. Not reconciled to provider invoices per restaurant; provider invoices are platform-level (see ai-provider-invoices).',
                'commission_period' => 'Gross by order completion time; refunds by refund posting time.',
                'ai_period' => 'By the time of each AI call; a cost resolved later lands in the call\'s own period.',
                'wallet_topups' => 'Restaurant money received (a liability), never revenue; not part of contribution.',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function row(string $id, ?string $name, int $grossMinor, int $refundedMinor, int $topUpsMinor, ?array $ai): array
    {
        $ai ??= ['calls' => 0, 'failed_calls' => 0, 'resolved' => ['calls' => 0, 'cost_usd' => '0', 'cost_pkr' => '0'], 'unconverted' => ['calls' => 0, 'cost_usd' => '0'],
            'unpriced' => ['calls' => 0], 'no_usage' => ['calls' => 0], 'metering_incomplete' => ['calls' => 0], 'byok' => ['calls' => 0],
            'tokens' => ['input' => 0, 'output' => 0, 'total' => 0], 'by_model' => [], 'complete' => true];
        $aiMinor = DecimalMath::toMinorUnitsHalfUp($ai['resolved']['cost_pkr']);
        $netMinor = $grossMinor - $refundedMinor;

        return [
            'business' => ['id' => $id, 'name' => $name],
            'commission' => ['gross' => $this->money($grossMinor), 'refunded' => $this->money($refundedMinor), 'net' => $this->money($netMinor)],
            'ai_cost' => [
                'basis' => 'estimated',
                'estimated' => $this->money($aiMinor),
                'estimated_pkr_exact' => DecimalMath::normalize($ai['resolved']['cost_pkr']),
                'estimated_usd_exact' => DecimalMath::normalize($ai['resolved']['cost_usd']),
                'complete' => $ai['complete'],
                'calls' => [
                    'total' => $ai['calls'], 'resolved' => $ai['resolved']['calls'], 'unconverted' => $ai['unconverted']['calls'],
                    'unpriced' => $ai['unpriced']['calls'], 'no_usage' => $ai['no_usage']['calls'], 'metering_incomplete' => $ai['metering_incomplete']['calls'],
                    'restaurant_paid_byok' => $ai['byok']['calls'], 'failed' => $ai['failed_calls'],
                ],
                'unconverted_usd_exact' => DecimalMath::normalize($ai['unconverted']['cost_usd']),
                'tokens' => $ai['tokens'],
                'by_model' => array_map(fn (array $m) => $m + [
                    'resolved_cost' => $this->money(DecimalMath::toMinorUnitsHalfUp($m['resolved_cost_pkr'])),
                ], $ai['by_model']),
            ],
            'contribution' => $this->money($netMinor - $aiMinor) + ['complete' => $ai['complete'], 'label' => self::LABEL],
            'wallet_topups_received' => $this->money($topUpsMinor),
        ];
    }

    /** @param  list<array<string, mixed>>  $rows @return array<string, mixed> */
    private function totals(array $rows): array
    {
        $sum = fn (callable $pick): int => array_sum(array_map($pick, $rows));
        $calls = fn (string $k): int => $sum(fn ($r) => $r['ai_cost']['calls'][$k]);

        return [
            'restaurants' => count($rows),
            'commission' => [
                'gross' => $this->money($sum(fn ($r) => $r['commission']['gross']['minor'])),
                'refunded' => $this->money($sum(fn ($r) => $r['commission']['refunded']['minor'])),
                'net' => $this->money($sum(fn ($r) => $r['commission']['net']['minor'])),
            ],
            'ai_cost' => [
                'basis' => 'estimated',
                'estimated' => $this->money($sum(fn ($r) => $r['ai_cost']['estimated']['minor'])),
                'complete' => array_reduce($rows, fn (bool $c, array $r) => $c && $r['ai_cost']['complete'], true),
                'calls' => array_combine(
                    ['total', 'resolved', 'unconverted', 'unpriced', 'no_usage', 'metering_incomplete', 'restaurant_paid_byok', 'failed'],
                    array_map($calls, ['total', 'resolved', 'unconverted', 'unpriced', 'no_usage', 'metering_incomplete', 'restaurant_paid_byok', 'failed']),
                ),
            ],
            'contribution' => $this->money($sum(fn ($r) => $r['contribution']['minor'])) + [
                'complete' => array_reduce($rows, fn (bool $c, array $r) => $c && $r['contribution']['complete'], true), 'label' => self::LABEL,
            ],
            'wallet_topups_received' => $this->money($sum(fn ($r) => $r['wallet_topups_received']['minor'])),
        ];
    }

    /** @return array<string, int> */
    private function grossCommission(CarbonInterface $start, CarbonInterface $end, ?string $businessId): array
    {
        return OrderBillingEntry::withoutGlobalScopes()
            ->where('billing_status', OrderBillingEntry::STATUS_CHARGED)
            ->whereHas('order', fn ($q) => $q->where('completed_at', '>=', $start)->where('completed_at', '<', $end))
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
            ->groupBy('business_id')->selectRaw('business_id, SUM(fee_amount_minor) as minor')
            ->pluck('minor', 'business_id')->map(fn ($v) => (int) $v)->all();
    }

    /** SuperAdmin commission refunds: reversals of order debits, by posting time. @return array<string, int> */
    private function refundedCommission(CarbonInterface $start, CarbonInterface $end, ?string $businessId): array
    {
        return DB::table('wallet_transactions as r')
            ->join('wallet_transactions as d', 'd.id', '=', 'r.reverses_transaction_id')
            ->where('r.type', WalletTransaction::TYPE_REVERSAL)->where('d.type', WalletTransaction::TYPE_DEBIT)->where('d.source_type', WalletService::SOURCE_ORDER)
            ->whereColumn('r.business_id', 'd.business_id')
            ->where('r.created_at', '>=', $start)->where('r.created_at', '<', $end)
            ->when($businessId !== null, fn ($q) => $q->where('r.business_id', $businessId))
            ->groupBy('r.business_id')->selectRaw('r.business_id as business_id, SUM(r.amount_minor) as minor')
            ->pluck('minor', 'business_id')->map(fn ($v) => (int) $v)->all();
    }

    /** Verified top-up credits minus their reversals, by posting time: restaurant money, never revenue. @return array<string, int> */
    private function netTopUps(CarbonInterface $start, CarbonInterface $end, ?string $businessId): array
    {
        $credits = WalletTransaction::withoutGlobalScopes()
            ->where('type', WalletTransaction::TYPE_CREDIT)->where('source_type', WalletService::SOURCE_TOPUP)
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
            ->groupBy('business_id')->selectRaw('business_id, SUM(amount_minor) as minor')->pluck('minor', 'business_id')->map(fn ($v) => (int) $v)->all();
        $reversed = DB::table('wallet_transactions as r')
            ->join('wallet_transactions as c', 'c.id', '=', 'r.reverses_transaction_id')
            ->where('r.type', WalletTransaction::TYPE_REVERSAL)->where('c.type', WalletTransaction::TYPE_CREDIT)->where('c.source_type', WalletService::SOURCE_TOPUP)
            ->where('r.created_at', '>=', $start)->where('r.created_at', '<', $end)
            ->when($businessId !== null, fn ($q) => $q->where('r.business_id', $businessId))
            ->groupBy('r.business_id')->selectRaw('r.business_id as business_id, SUM(r.amount_minor) as minor')->pluck('minor', 'business_id')->map(fn ($v) => (int) $v)->all();

        foreach ($reversed as $id => $minor) {
            $credits[$id] = ($credits[$id] ?? 0) - $minor;
        }

        return $credits;
    }

    /** @return array{minor: int, formatted: string, currency: string} */
    private function money(int $minor): array
    {
        return ['minor' => $minor, 'formatted' => ($minor < 0 ? '-' : '').'Rs. '.CommercialMoney::decimal(abs($minor)), 'currency' => 'PKR'];
    }
}
