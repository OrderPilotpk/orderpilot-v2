<?php

namespace App\Domain\WhatsApp\Billing;

use App\Models\WhatsAppMetaUsagePoint;
use App\Models\WhatsAppMetaUsageSync;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Meta's own counts (stored by MetaPricingAnalyticsSync) for a restaurant's numbers in a period, and their merge with the counts
 * OrderPilot built from Meta's delivery-report webhooks (WhatsAppUsageLedger).
 *
 * Neither source over-counts: Meta's analytics lag by a few hours and the webhooks start only when capture was switched on, so each
 * is at most the true number. Per category the larger of the two is therefore the best figure, and it never counts a message twice.
 * A Meta day belongs to the UTC period that contains its middle (Meta's days follow the Messaging account's timezone).
 * Cost: Meta's own approximate cost when Meta reports one; otherwise the existing estimate stays. Nothing is charged to anyone.
 */
final class MetaReportedUsage
{
    private const HALF_DAY_SECONDS = 43_200;

    /**
     * @return array<string, array{by_category: array<string, int>, billable_by_category: array<string, int>, billable: int, free: int,
     *   free_tier_service: int, free_entry_point: int, cost_by_currency: array<string, string>, cost_reported: bool, covered: bool,
     *   synced_at: ?string, data_until: ?string, failing: bool}>
     */
    public function forBusiness(string $businessId, CarbonInterface $start, CarbonInterface $end): array
    {
        $start = CarbonImmutable::instance($start)->utc();
        $end = CarbonImmutable::instance($end)->utc();
        $points = WhatsAppMetaUsagePoint::query()->where('business_id', $businessId)
            ->where('bucket_start', '>=', $start->subSeconds(self::HALF_DAY_SECONDS))
            ->where('bucket_start', '<', $end->subSeconds(self::HALF_DAY_SECONDS))
            ->get();
        $syncs = WhatsAppMetaUsageSync::query()->where('business_id', $businessId)->get()->keyBy('phone_number_id');

        $out = [];
        foreach ($syncs as $phoneId => $sync) {
            $out[$phoneId] = $this->empty($sync, $start);
        }
        foreach ($points as $p) {
            $phoneId = (string) $p->phone_number_id;
            $out[$phoneId] ??= $this->empty($syncs[$phoneId] ?? null, $start);
            $row = &$out[$phoneId];
            $category = match ($p->pricing_category) {
                'marketing_lite' => 'marketing',
                'referral_conversion' => 'free_entry_point',
                default => (string) $p->pricing_category,
            };
            $row['by_category'][$category] = ($row['by_category'][$category] ?? 0) + $p->volume;
            if ($p->pricing_type === 'regular') {
                $row['billable'] += $p->volume;
                $row['billable_by_category'][$category] = ($row['billable_by_category'][$category] ?? 0) + $p->volume;
            } else {
                $row['free'] += $p->volume;
                if ($p->pricing_type === 'free_customer_service' && $category === 'service') {
                    $row['free_tier_service'] += $p->volume;
                }
                if ($p->pricing_type === 'free_entry_point') {
                    $row['free_entry_point'] += $p->volume;
                }
            }
            if ($p->cost !== null && $p->currency) {
                $row['cost_reported'] = true;
                $row['cost_by_currency'][$p->currency] = number_format((float) ($row['cost_by_currency'][$p->currency] ?? 0) + (float) $p->cost, 6, '.', '');
            }
            $until = CarbonImmutable::instance($p->bucket_end)->utc()->toIso8601String();
            if ($row['data_until'] === null || $until > $row['data_until']) {
                $row['data_until'] = $until;
            }
            unset($row);
        }

        return $out;
    }

    /**
     * The restaurant-facing number rows (as WhatsAppUsageController builds them from the ledger) with Meta's figures merged in, plus
     * a `meta` block per number. Numbers Meta reports that the webhooks never saw are added.
     *
     * @param  list<array<string, mixed>>  $numbers
     * @return list<array<string, mixed>>
     */
    public function merge(array $numbers, string $businessId, CarbonInterface $start, CarbonInterface $end, int $limit): array
    {
        $meta = $this->forBusiness($businessId, $start, $end);
        $byId = [];
        foreach ($numbers as $n) {
            $byId[(string) $n['phone_number_id']] = $n;
        }
        foreach (array_keys($meta) as $phoneId) {
            $byId[$phoneId] ??= $this->emptyNumber($phoneId);
        }
        $singleMonth = CarbonImmutable::instance($start)->utc()->startOfMonth()->equalTo(CarbonImmutable::instance($start)->utc())
            && CarbonImmutable::instance($start)->utc()->addMonthNoOverflow()->equalTo(CarbonImmutable::instance($end)->utc());
        $monthKey = CarbonImmutable::instance($start)->utc()->format('Y-m');
        $ended = ! CarbonImmutable::instance($end)->greaterThan(CarbonImmutable::now('UTC'));

        $out = [];
        foreach ($byId as $phoneId => $n) {
            $m = $meta[$phoneId] ?? null;
            if ($m === null || ($m['by_category'] === [] && ! $m['covered'])) {
                $n['meta'] = $m === null ? null : $this->metaBlock($m);
                $out[] = $n;

                continue;
            }
            $categories = $this->maxPerKey((array) $n['delivered_by_category'], $m['by_category']);
            $n['delivered_by_category'] = $categories;
            $n['delivered'] = array_sum($categories);
            $n['billable_by_category'] = $this->maxPerKey((array) $n['billable_by_category'], $m['billable_by_category']);
            $n['billable'] = max((int) $n['billable'], $m['billable']);
            $n['free'] = max((int) $n['free'], $m['free']);
            if ($singleMonth && $m['covered']) {
                $service = (int) ($categories['service'] ?? 0);
                $n['free_service_allowance'][$monthKey] = [
                    'allowance_limit' => $limit, 'service_delivered' => $service, 'allowance_used' => min($service, $limit),
                    'allowance_remaining' => max(0, $limit - $service), 'evidence_complete' => true,
                ];
            }
            if ($m['cost_reported']) {
                $n['estimated_meta_charges'] = $m['cost_by_currency'];
                $n['estimated_complete'] = $m['covered'] && $ended;
            }
            $n['meta'] = $this->metaBlock($m);
            $out[] = $n;
        }

        return $out;
    }

    /** @param array<string, int> $a @param array<string, int> $b @return array<string, int> */
    private function maxPerKey(array $a, array $b): array
    {
        $out = [];
        foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $key) {
            $out[$key] = max((int) ($a[$key] ?? 0), (int) ($b[$key] ?? 0));
        }
        ksort($out);

        return $out;
    }

    /** @return array{covered: bool, synced_at: ?string, data_until: ?string, cost_reported: bool, failing: bool, free_tier_service: int, free_entry_point: int} */
    private function metaBlock(array $m): array
    {
        return [
            'covered' => $m['covered'], 'synced_at' => $m['synced_at'], 'data_until' => $m['data_until'], 'cost_reported' => $m['cost_reported'],
            'failing' => $m['failing'], 'free_tier_service' => $m['free_tier_service'], 'free_entry_point' => $m['free_entry_point'],
        ];
    }

    private function empty(?WhatsAppMetaUsageSync $sync, CarbonImmutable $start): array
    {
        $covered = $sync !== null && $sync->synced_at !== null && $sync->covered_from !== null
            && ! CarbonImmutable::instance($sync->covered_from)->utc()->greaterThan($start);

        return [
            'by_category' => [], 'billable_by_category' => [], 'billable' => 0, 'free' => 0, 'free_tier_service' => 0, 'free_entry_point' => 0,
            'cost_by_currency' => [], 'cost_reported' => false, 'covered' => $covered,
            'synced_at' => $sync?->synced_at ? CarbonImmutable::instance($sync->synced_at)->utc()->toIso8601String() : null,
            'data_until' => null,
            'failing' => $sync !== null && $sync->last_error !== null,
        ];
    }

    /** @return array<string, mixed> a restaurant-facing number row with nothing observed by the webhooks */
    private function emptyNumber(string $phoneId): array
    {
        return [
            'phone_number_id' => $phoneId, 'delivered' => 0, 'delivered_by_category' => [], 'free' => 0, 'free_by_reason' => [],
            'billable' => 0, 'billable_by_category' => [], 'unknown_pricing' => 0, 'conflicting_pricing' => 0, 'failed_not_delivered' => 0,
            'free_service_allowance' => [], 'estimated_meta_charges' => [], 'estimated_complete' => false, 'meta_bills' => 'not_confirmed',
        ];
    }
}
