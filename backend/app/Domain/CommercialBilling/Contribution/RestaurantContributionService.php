<?php

namespace App\Domain\CommercialBilling\Contribution;

use App\Domain\AI\Pricing\DecimalMath;
use App\Domain\CommercialBilling\BillingModeService;
use App\Models\BusinessCommercialModel;
use App\Domain\CommercialBilling\CommercialMoney;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\WhatsApp\Billing\WhatsAppUsageLedger;
use App\Models\BillingAdjustment;
use App\Models\Business;
use App\Models\OrderBillingEntry;
use App\Models\WalletReservation;
use App\Models\WalletTransaction;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Per-restaurant contribution for a period (Phase 4, plan §5.5, contract §9). SuperAdmin-only and read-only: every figure is
 * derived from immutable source rows, and nothing is written.
 *
 * Two accounting models are kept APART (Phase 4 review), because they settle commission differently:
 *
 *  PAYG (prepaid wallet; an order is on the wallet path when it has a wallet reservation, as in WalletService):
 *    gross       charged billing entries of wallet-path orders completed in the period
 *    refunded    SuperAdmin commission refunds = wallet reversals of order debits, posted in the period (contract R-4)
 *    net         gross − refunded: final for the wallet, nothing else settles it
 *    contribution  net − estimated, resolved AI provider cost
 *
 *  WEEKLY (legacy statements):
 *    accrued gross         charged billing entries of non-wallet orders completed in the period
 *    adjustments recorded  billing adjustments (waivers, refunds, corrections, manual, reversals; signed) recorded in the period
 *    These are shown as recorded, NOT reconciled. A weekly fee is settled through statements: statement adjustments,
 *    disputes and collections apply per statement period, not per order completion. A weekly (or mixed) restaurant
 *    therefore has NO contribution figure here; it is excluded with an explicit reason instead of being combined with the
 *    PAYG model.
 *
 * AI provider cost is OrderPilot's ESTIMATED expense (AiProviderCostLedger) and never a restaurant charge. It is shown for
 * every restaurant. `all_captured_managed_costs_resolved` means every captured managed call has a resolved PKR cost; it
 * never means "verified against a provider invoice" (`invoice_verified` is always false per restaurant).
 * Wallet top-ups are restaurant money received, reported beside the figures and never as revenue.
 *
 * Rounding: each restaurant's exact AI cost is rounded half-up to paisa once; totals are sums of the rounded rows.
 */
final class RestaurantContributionService
{
    public const LABEL = 'Contribution after estimated AI provider cost (PAYG only; before Meta messaging, other direct costs and overhead)';

    public const EXCLUDED_WEEKLY = 'WEEKLY_BILLING_NOT_RECONCILED';

    public const EXCLUDED_MIXED = 'MIXED_BILLING_IN_PERIOD';

    public function __construct(
        private readonly AiProviderCostLedger $ai,
        private readonly BillingModeService $modes,
        private readonly WhatsAppUsageLedger $meta,
    ) {}

    /** @return array{period: array<string, string>, rows: list<array<string, mixed>>, totals: array<string, mixed>, notes: array<string, string>} */
    public function forPeriod(CarbonInterface $start, CarbonInterface $end, ?string $businessId = null): array
    {
        [$paygGross, $weeklyGross, $paygEntries, $weeklyEntries] = $this->grossByModel($start, $end, $businessId);
        $refunded = $this->refundedCommission($start, $end, $businessId);
        $adjustments = $this->weeklyAdjustments($start, $end, $businessId);
        $topUps = $this->netTopUps($start, $end, $businessId);
        $ai = $this->ai->summarize($start, $end, $businessId);
        $meta = $this->meta->summarize($start, $end, $businessId);
        $metaCoverage = $this->meta->coverage($start, $end);
        $metaEmpty = $this->meta->emptySummary($metaCoverage); // a restaurant with no captured usage

        $ids = array_values(array_unique(array_merge(
            array_keys($paygGross), array_keys($weeklyGross), array_keys($refunded), array_keys($adjustments), array_keys($topUps), array_keys($ai), array_keys($meta),
        )));
        $names = Business::withTrashed()->whereIn('id', $ids)->pluck('name', 'id')->all();

        $rows = [];
        foreach ($ids as $id) {
            $hasPayg = ($paygEntries[$id] ?? 0) > 0 || ($refunded[$id] ?? 0) !== 0;
            $hasWeekly = ($weeklyEntries[$id] ?? 0) > 0 || ($adjustments[$id]['count'] ?? 0) > 0;
            $model = match (true) {
                $hasPayg && $hasWeekly => 'mixed',
                $hasWeekly => 'weekly',
                $hasPayg => 'payg',
                default => match ($this->modes->modelOrNull($id)) {
                    BusinessCommercialModel::MODEL_PAYG => 'payg',
                    BusinessCommercialModel::MODEL_MONTHLY => 'monthly',
                    default => 'weekly',
                },
            };
            $rows[] = $this->row($id, $names[$id] ?? null, $model, $paygGross[$id] ?? 0, $refunded[$id] ?? 0, $weeklyGross[$id] ?? 0, $adjustments[$id] ?? null, $topUps[$id] ?? 0, $ai[$id] ?? null, $meta[$id] ?? $metaEmpty);
        }
        usort($rows, fn (array $a, array $b) => [$a['contribution']['minor'] === null ? 1 : 0, $a['contribution']['minor'] ?? 0, (string) $a['business']['name']]
            <=> [$b['contribution']['minor'] === null ? 1 : 0, $b['contribution']['minor'] ?? 0, (string) $b['business']['name']]);

        return [
            'period' => ['start' => $start->toIso8601String(), 'end' => $end->toIso8601String(), 'semantics' => '[start,end)'],
            'rows' => $rows,
            'totals' => $this->totals($rows, $metaCoverage['complete']),
            // Whether retained Meta evidence covers the whole period (never a silent, complete zero for an old period).
            'meta_evidence_coverage' => $metaCoverage,
            'notes' => [
                'label' => self::LABEL,
                'billing_models' => 'PAYG and weekly are reported separately. Contribution is computed for PAYG restaurants only. Weekly figures are accrued gross fees and adjustments as recorded, not reconciled with statements, disputes or collections, so weekly and mixed restaurants have no contribution here.',
                'ai_cost_basis' => 'estimated',
                'ai_cost_basis_detail' => 'Provider usage × provider price catalog × historical FX per call. "all_captured_managed_costs_resolved" means every captured OrderPilot-paid call has a PKR cost; it is not provider-invoice verification. Provider invoices are platform-level (see ai-provider-invoices) and are not allocated to restaurants.',
                'tokens' => 'managed_tokens: OrderPilot-paid calls only. restaurant_paid_tokens: BYOK calls (no OrderPilot cost).',
                'meta_cost' => 'Estimated Meta cost of delivered, Meta-billable messages on numbers Meta bills ORDERPILOT for (rate card × recipient market × category; PKR via historical FX). Direct-billed numbers are never an OrderPilot cost; unknown-owner numbers are counted, never attributed. Complete only when the period is covered by retained Meta evidence (evidence_coverage) and every possibly-OrderPilot message is priced. Not invoice-verified. Never charged to a restaurant.',
                'commission_period' => 'Gross by order completion time; refunds and weekly adjustments by the time they were recorded.',
                'ai_period' => 'By the time of each AI call; a cost resolved later lands in the call\'s own period.',
                'wallet_topups' => 'Restaurant money received (a liability), never revenue; not part of contribution.',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function row(string $id, ?string $name, string $model, int $paygGrossMinor, int $refundedMinor, int $weeklyGrossMinor, ?array $adjustments, int $topUpsMinor, ?array $ai, ?array $meta = null): array
    {
        $ai ??= ['calls' => 0, 'failed_calls' => 0, 'resolved' => ['calls' => 0, 'cost_usd' => '0', 'cost_pkr' => '0'], 'unconverted' => ['calls' => 0, 'cost_usd' => '0'],
            'unpriced' => ['calls' => 0], 'no_usage' => ['calls' => 0], 'metering_incomplete' => ['calls' => 0], 'byok' => ['calls' => 0],
            'managed_tokens' => ['input' => 0, 'output' => 0, 'total' => 0], 'restaurant_paid_tokens' => ['input' => 0, 'output' => 0, 'total' => 0],
            'by_model' => [], 'all_captured_managed_costs_resolved' => true];
        $aiMinor = DecimalMath::toMinorUnitsHalfUp($ai['resolved']['cost_pkr']);
        $paygNetMinor = $paygGrossMinor - $refundedMinor;
        $adjustmentMinor = (int) ($adjustments['minor'] ?? 0);
        $resolved = $ai['all_captured_managed_costs_resolved'];
        // Phase 5: Meta cost is OrderPilot's expense ONLY for numbers Meta bills OrderPilot for. Direct-billed numbers never are;
        // unknown-owner numbers are counted, never attributed (fail closed). Estimated from captured evidence and rate cards.
        // Complete only when the period is covered by retained evidence and every possibly-OrderPilot message is priced.
        $meta ??= $this->meta->emptySummary(['status' => 'not_computed', 'complete' => false]);
        $metaMinor = DecimalMath::toMinorUnitsHalfUp($meta['orderpilot_borne']['estimated_pkr']);
        $metaResolved = $meta['orderpilot_borne']['complete'];

        $contribution = $model === 'payg'
            ? $this->money($paygNetMinor - $aiMinor) + ['excluded' => false, 'exclusion_reason' => null, 'ai_costs_resolved' => $resolved, 'label' => self::LABEL]
            : ['minor' => null, 'formatted' => null, 'currency' => 'PKR', 'excluded' => true,
                'exclusion_reason' => $model === 'mixed' ? self::EXCLUDED_MIXED : self::EXCLUDED_WEEKLY, 'ai_costs_resolved' => $resolved, 'label' => self::LABEL];

        return [
            'business' => ['id' => $id, 'name' => $name],
            'billing_model' => $model,
            'commission' => [
                'payg' => ['gross' => $this->money($paygGrossMinor), 'refunded' => $this->money($refundedMinor), 'net' => $this->money($paygNetMinor)],
                'weekly' => [
                    'accrued_gross' => $this->money($weeklyGrossMinor),
                    'adjustments_recorded' => $this->money($adjustmentMinor),
                    'adjustments_by_type' => $adjustments['by_type'] ?? [],
                    'accrued_after_recorded_adjustments' => $this->money($weeklyGrossMinor + $adjustmentMinor),
                    'statement_reconciled' => false,
                ],
            ],
            'ai_cost' => [
                'basis' => 'estimated',
                'invoice_verified' => false,
                'all_captured_managed_costs_resolved' => $resolved,
                'estimated' => $this->money($aiMinor),
                'estimated_pkr_exact' => DecimalMath::normalize($ai['resolved']['cost_pkr']),
                'estimated_usd_exact' => DecimalMath::normalize($ai['resolved']['cost_usd']),
                'calls' => [
                    'total' => $ai['calls'], 'resolved' => $ai['resolved']['calls'], 'unconverted' => $ai['unconverted']['calls'],
                    'unpriced' => $ai['unpriced']['calls'], 'no_usage' => $ai['no_usage']['calls'], 'metering_incomplete' => $ai['metering_incomplete']['calls'],
                    'restaurant_paid_byok' => $ai['byok']['calls'], 'failed' => $ai['failed_calls'],
                ],
                'unconverted_usd_exact' => DecimalMath::normalize($ai['unconverted']['cost_usd']),
                'managed_tokens' => $ai['managed_tokens'],
                'restaurant_paid_tokens' => $ai['restaurant_paid_tokens'],
                'by_model' => array_map(fn (array $m) => $m + ['resolved_cost' => $this->money(DecimalMath::toMinorUnitsHalfUp($m['resolved_cost_pkr']))], $ai['by_model']),
            ],
            'contribution' => $contribution,
            'meta_cost' => [
                'basis' => 'estimated', 'invoice_verified' => false,
                'orderpilot_borne_estimated' => $this->money($metaMinor),
                'orderpilot_borne_pkr_exact' => DecimalMath::normalize($meta['orderpilot_borne']['estimated_pkr']),
                'orderpilot_borne_unconverted_messages' => $meta['orderpilot_borne']['unconverted_messages'],
                'orderpilot_borne_unpriced_messages' => $meta['orderpilot_borne']['unpriced_messages'],
                'orderpilot_borne_undetermined_messages' => $meta['orderpilot_borne']['undetermined_messages'],
                'unknown_owner_billable_messages' => $meta['unknown_owner_billable_messages'],
                'unknown_owner_undetermined_messages' => $meta['unknown_owner_undetermined_messages'],
                'evidence_coverage' => $meta['evidence_coverage']['status'],
                'unresolved_messages' => $meta['unresolved_messages'],
                'numbers' => count($meta['numbers']),
                'all_evidence_resolved' => $metaResolved,
            ],
            'contribution_after_ai_and_meta' => $model === 'payg'
                ? $this->money($paygNetMinor - $aiMinor - $metaMinor) + ['excluded' => false, 'exclusion_reason' => null, 'costs_resolved' => $resolved && $metaResolved]
                : ['minor' => null, 'formatted' => null, 'currency' => 'PKR', 'excluded' => true, 'exclusion_reason' => $contribution['exclusion_reason'], 'costs_resolved' => $resolved && $metaResolved],
            'wallet_topups_received' => $this->money($topUpsMinor),
        ];
    }

    /** @param  list<array<string, mixed>>  $rows @return array<string, mixed> */
    private function totals(array $rows, bool $metaCovered): array
    {
        $of = fn (string $model) => array_values(array_filter($rows, fn (array $r) => $r['billing_model'] === $model));
        $sum = fn (array $set, callable $pick): int => array_sum(array_map($pick, $set));
        $allResolved = fn (array $set): bool => array_reduce($set, fn (bool $c, array $r) => $c && $r['ai_cost']['all_captured_managed_costs_resolved'], true);
        [$payg, $weekly, $mixed] = [$of('payg'), $of('weekly'), $of('mixed')];
        $callKeys = ['total', 'resolved', 'unconverted', 'unpriced', 'no_usage', 'metering_incomplete', 'restaurant_paid_byok', 'failed'];

        return [
            'restaurants' => count($rows),
            'payg' => [
                'restaurants' => count($payg),
                'gross' => $this->money($sum($payg, fn ($r) => $r['commission']['payg']['gross']['minor'])),
                'refunded' => $this->money($sum($payg, fn ($r) => $r['commission']['payg']['refunded']['minor'])),
                'net' => $this->money($sum($payg, fn ($r) => $r['commission']['payg']['net']['minor'])),
                'ai_cost_estimated' => $this->money($sum($payg, fn ($r) => $r['ai_cost']['estimated']['minor'])),
                'contribution' => $this->money($sum($payg, fn ($r) => $r['contribution']['minor'])) + ['ai_costs_resolved' => $allResolved($payg), 'label' => self::LABEL],
                'meta_cost_orderpilot_borne_estimated' => $this->money($sum($payg, fn ($r) => $r['meta_cost']['orderpilot_borne_estimated']['minor'])),
                'contribution_after_ai_and_meta' => $this->money($sum($payg, fn ($r) => $r['contribution_after_ai_and_meta']['minor'])) + [
                    'costs_resolved' => $metaCovered && array_reduce($payg, fn (bool $c, array $r) => $c && $r['contribution_after_ai_and_meta']['costs_resolved'], true),
                ],
            ],
            'weekly' => [
                'restaurants' => count($weekly),
                'accrued_gross' => $this->money($sum($weekly, fn ($r) => $r['commission']['weekly']['accrued_gross']['minor'])),
                'adjustments_recorded' => $this->money($sum($weekly, fn ($r) => $r['commission']['weekly']['adjustments_recorded']['minor'])),
                'accrued_after_recorded_adjustments' => $this->money($sum($weekly, fn ($r) => $r['commission']['weekly']['accrued_after_recorded_adjustments']['minor'])),
                'ai_cost_estimated' => $this->money($sum($weekly, fn ($r) => $r['ai_cost']['estimated']['minor'])),
                'statement_reconciled' => false,
                'contribution' => ['excluded' => true, 'exclusion_reason' => self::EXCLUDED_WEEKLY],
            ],
            'mixed' => [
                'restaurants' => count($mixed),
                'ai_cost_estimated' => $this->money($sum($mixed, fn ($r) => $r['ai_cost']['estimated']['minor'])),
                'contribution' => ['excluded' => true, 'exclusion_reason' => self::EXCLUDED_MIXED],
            ],
            'ai_cost' => [
                'basis' => 'estimated',
                'invoice_verified' => false,
                'estimated' => $this->money($sum($rows, fn ($r) => $r['ai_cost']['estimated']['minor'])),
                'all_captured_managed_costs_resolved' => $allResolved($rows),
                'calls' => array_combine($callKeys, array_map(fn (string $k) => $sum($rows, fn ($r) => $r['ai_cost']['calls'][$k]), $callKeys)),
            ],
            'wallet_topups_received' => $this->money($sum($rows, fn ($r) => $r['wallet_topups_received']['minor'])),
        ];
    }

    /**
     * Charged entries of orders completed in the period, split by model: an order with a wallet reservation is on the PAYG
     * wallet path (WalletService::orderIsOnWalletPath), every other charged entry is weekly.
     *
     * @return array{0: array<string, int>, 1: array<string, int>, 2: array<string, int>, 3: array<string, int>}
     */
    private function grossByModel(CarbonInterface $start, CarbonInterface $end, ?string $businessId): array
    {
        $entries = OrderBillingEntry::withoutGlobalScopes()
            ->where('billing_status', OrderBillingEntry::STATUS_CHARGED)
            ->whereHas('order', fn ($q) => $q->where('completed_at', '>=', $start)->where('completed_at', '<', $end))
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
            ->get(['business_id', 'restaurant_order_id', 'fee_amount_minor']);

        $walletPath = [];
        foreach ($entries->pluck('restaurant_order_id')->map(fn ($id) => (string) $id)->chunk(500) as $chunk) {
            WalletReservation::withoutGlobalScopes()->where('source_type', WalletService::SOURCE_ORDER)->whereIn('source_id', $chunk->values()->all())
                ->pluck('source_id')->each(function ($id) use (&$walletPath) {
                    $walletPath[(string) $id] = true;
                });
        }

        $paygGross = $weeklyGross = $paygCount = $weeklyCount = [];
        foreach ($entries as $entry) {
            $b = (string) $entry->business_id;
            if (isset($walletPath[(string) $entry->restaurant_order_id])) {
                $paygGross[$b] = ($paygGross[$b] ?? 0) + (int) $entry->fee_amount_minor;
                $paygCount[$b] = ($paygCount[$b] ?? 0) + 1;
            } else {
                $weeklyGross[$b] = ($weeklyGross[$b] ?? 0) + (int) $entry->fee_amount_minor;
                $weeklyCount[$b] = ($weeklyCount[$b] ?? 0) + 1;
            }
        }

        return [$paygGross, $weeklyGross, $paygCount, $weeklyCount];
    }

    /** Weekly billing adjustments recorded in the period (signed: waivers and refunds are negative). @return array<string, array{minor: int, count: int, by_type: array<string, int>}> */
    private function weeklyAdjustments(CarbonInterface $start, CarbonInterface $end, ?string $businessId): array
    {
        $out = [];
        BillingAdjustment::withoutGlobalScopes()
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
            ->groupBy('business_id', 'adjustment_type')->selectRaw('business_id, adjustment_type, SUM(amount_minor) as minor, COUNT(*) as n')
            ->get()->each(function ($row) use (&$out) {
                $b = (string) $row->business_id;
                $out[$b] ??= ['minor' => 0, 'count' => 0, 'by_type' => []];
                $out[$b]['minor'] += (int) $row->minor;
                $out[$b]['count'] += (int) $row->n;
                $out[$b]['by_type'][(string) $row->adjustment_type] = (int) $row->minor;
            });

        return $out;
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
