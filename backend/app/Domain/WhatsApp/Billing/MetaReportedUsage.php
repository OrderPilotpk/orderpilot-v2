<?php

namespace App\Domain\WhatsApp\Billing;

use App\Models\WhatsAppMessageSend;
use App\Models\WhatsAppMetaUsagePoint;
use App\Models\WhatsAppMetaUsageSync;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The usage figures of a restaurant's numbers from three sources, merged:
 *  - delivery-report webhooks (WhatsAppUsageLedger): exact, but only from when capture was switched on, and only as Meta sends them;
 *  - Meta's own analytics (WhatsAppMetaUsagePoint, read hourly): complete, but a few hours late;
 *  - the messages OrderPilot itself sent (WhatsAppMessageSend, written the moment Meta accepts one): instant, but "sent", not "delivered".
 *
 * Service messages (the bulk of a restaurant's traffic) are counted as follows, per number: Meta's figure is final for the days older
 * than 48 hours before its last read (the "boundary"); after the boundary the larger of Meta's own recent figure and OrderPilot's
 * sent count is used, so a reply counts the moment it is sent and the figure settles to Meta's number as Meta's days become final.
 * The larger of that and the webhook count is shown, so a figure never drops because a source is late. For the other categories the
 * larger of the webhook and Meta figures is used. A Meta day belongs to the UTC period that contains its middle (Meta's days follow
 * the Messaging account's timezone). Cost: Meta's own approximate cost when Meta reports one. Nothing is charged to anyone.
 */
final class MetaReportedUsage
{
    public function __construct(private readonly WhatsAppUsageLedger $ledger) {}

    private const HALF_DAY_SECONDS = 43_200;

    /** Meta's days are final this long before its last read; after that OrderPilot's own sent count fills the gap. */
    private const FINAL_AFTER_HOURS = 48;

    /**
     * @return array<string, array{by_category: array<string, int>, billable_by_category: array<string, int>, billable: int, free: int,
     *   free_tier_service: int, free_entry_point: int, cost_by_currency: array<string, string>, cost_reported: bool, covered: bool,
     *   synced_at: ?string, data_until: ?string, failing: bool, boundary: CarbonImmutable, service_final: int, service_recent: int}>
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
            if ($category === 'service') {
                if (CarbonImmutable::instance($p->bucket_end)->utc()->greaterThan($row['boundary'])) {
                    $row['service_recent'] += $p->volume;
                } else {
                    $row['service_final'] += $p->volume;
                }
            }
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
     * The provider ids of the service messages OrderPilot sent in [from, end) from a number, minus those Meta reported as failed.
     * Service (plain) messages only: a template's category (marketing, utility, authentication) is known only once Meta reports it.
     *
     * @return list<string>
     */
    private function sentServiceIds(string $businessId, string $phoneId, CarbonImmutable $from, CarbonImmutable $end): array
    {
        if (! $end->greaterThan($from)) {
            return [];
        }

        return WhatsAppMessageSend::query()->where('business_id', $businessId)->where('phone_number_id', $phoneId)
            ->where('kind', WhatsAppMessageSend::KIND_SERVICE)->where('sent_at', '>=', $from)->where('sent_at', '<', $end)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('whatsapp_message_billing_events as e')
                ->whereColumn('e.business_id', 'whatsapp_message_sends.business_id')
                ->whereColumn('e.provider_message_id', 'whatsapp_message_sends.provider_message_id')
                ->where('e.status', 'failed'))
            ->pluck('provider_message_id')->map(fn ($id) => (string) $id)->all();
    }

    /**
     * The provider ids of the service messages Meta's delivery reports (webhooks) already confirmed as delivered in [from, end).
     *
     * @return list<string>
     */
    private function reportedServiceIds(string $businessId, string $phoneId, CarbonImmutable $from, CarbonImmutable $end): array
    {
        if (! $end->greaterThan($from)) {
            return [];
        }
        $ids = [];
        foreach ($this->ledger->deliveredMessages($from, $end, $businessId, $phoneId) as $m) {
            if ($m['category'] === 'service') {
                $ids[] = (string) $m['provider_message_id'];
            }
        }

        return $ids;
    }

    /**
     * The restaurant-facing number rows (as WhatsAppUsageController builds them from the ledger) with Meta's figures and OrderPilot's
     * own sent count merged in, plus a `meta` block per number. Numbers that only Meta or the sent records know are added.
     *
     * @param  list<array<string, mixed>>  $numbers
     * @return list<array<string, mixed>>
     */
    public function merge(array $numbers, string $businessId, CarbonInterface $start, CarbonInterface $end, int $limit): array
    {
        $startUtc = CarbonImmutable::instance($start)->utc();
        $endUtc = CarbonImmutable::instance($end)->utc();
        $meta = $this->forBusiness($businessId, $start, $end);
        $byId = [];
        foreach ($numbers as $n) {
            $byId[(string) $n['phone_number_id']] = $n;
        }
        foreach (array_keys($meta) as $phoneId) {
            $byId[$phoneId] ??= $this->emptyNumber($phoneId);
        }
        $sendNumbers = WhatsAppMessageSend::query()->where('business_id', $businessId)->where('kind', WhatsAppMessageSend::KIND_SERVICE)
            ->where('sent_at', '>=', $startUtc)->where('sent_at', '<', $endUtc)->distinct()->pluck('phone_number_id');
        foreach ($sendNumbers as $phoneId) {
            $byId[(string) $phoneId] ??= $this->emptyNumber((string) $phoneId);
        }
        $singleMonth = $startUtc->startOfMonth()->equalTo($startUtc) && $startUtc->addMonthNoOverflow()->equalTo($endUtc);
        $monthKey = $startUtc->format('Y-m');
        $ended = ! $endUtc->greaterThan(CarbonImmutable::now('UTC'));

        $out = [];
        foreach ($byId as $phoneId => $n) {
            $m = $meta[$phoneId] ?? null;
            $boundary = $m['boundary'] ?? $startUtc;
            // After the boundary a message is counted once, by its id, whether OrderPilot only knows it was sent or Meta's delivery
            // report has already confirmed it. (Counting only the sends would lose every message sent before sends were recorded.)
            $sentIds = $this->sentServiceIds($businessId, (string) $phoneId, $boundary, $endUtc);
            $recentKnown = count(array_unique(array_merge($sentIds, $this->reportedServiceIds($businessId, (string) $phoneId, $boundary, $endUtc))));

            $categories = (array) $n['delivered_by_category'];
            if ($m !== null) {
                $categories = $this->maxPerKey($categories, $m['by_category']);
                $n['billable_by_category'] = $this->maxPerKey((array) $n['billable_by_category'], $m['billable_by_category']);
                $n['billable'] = max((int) $n['billable'], $m['billable']);
                $n['free'] = max((int) $n['free'], $m['free']);
            }
            // Service messages: Meta's final days, then the larger of Meta's recent figure and what OrderPilot sent since.
            $service = max((int) ($categories['service'] ?? 0), ($m['service_final'] ?? 0) + max($m['service_recent'] ?? 0, $recentKnown));
            if ($service > 0 || isset($categories['service'])) {
                $categories['service'] = $service;
            }
            ksort($categories);
            $n['delivered_by_category'] = $categories;
            $n['delivered'] = array_sum($categories);

            $covered = $m !== null && $m['covered'];
            if ($singleMonth && ($covered || $recentKnown > 0) && ($m !== null || $recentKnown > 0)) {
                $count = (int) ($categories['service'] ?? 0);
                $existing = $n['free_service_allowance'][$monthKey] ?? null;
                $n['free_service_allowance'][$monthKey] = [
                    'allowance_limit' => $limit, 'service_delivered' => $count, 'allowance_used' => min($count, $limit),
                    'allowance_remaining' => max(0, $limit - $count),
                    'evidence_complete' => $covered ? true : (bool) ($existing['evidence_complete'] ?? false),
                ];
            }
            if ($m !== null && $m['cost_reported']) {
                $n['estimated_meta_charges'] = $m['cost_by_currency'];
                $n['estimated_complete'] = $covered && $ended;
            }
            $n['meta'] = $m === null ? null : $this->metaBlock($m);
            // For display only: how many messages OrderPilot sent from this number in the whole period (not used in the figures).
            $n['sent_by_orderpilot'] = WhatsAppMessageSend::query()->where('business_id', $businessId)->where('phone_number_id', (string) $phoneId)
                ->where('kind', WhatsAppMessageSend::KIND_SERVICE)->where('sent_at', '>=', $startUtc)->where('sent_at', '<', $endUtc)->count();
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
        // Meta's days are final up to 48 hours before its last read; with no usable read the whole period is "recent".
        $boundary = $covered && $sync->covered_until !== null
            ? CarbonImmutable::instance($sync->covered_until)->utc()->subHours(self::FINAL_AFTER_HOURS)
            : $start;
        if ($boundary->lessThan($start)) {
            $boundary = $start;
        }

        return [
            'by_category' => [], 'billable_by_category' => [], 'billable' => 0, 'free' => 0, 'free_tier_service' => 0, 'free_entry_point' => 0,
            'cost_by_currency' => [], 'cost_reported' => false, 'covered' => $covered,
            'synced_at' => $sync?->synced_at ? CarbonImmutable::instance($sync->synced_at)->utc()->toIso8601String() : null,
            'data_until' => null,
            'failing' => $sync !== null && $sync->last_error !== null,
            'boundary' => $boundary, 'service_final' => 0, 'service_recent' => 0,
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
