<?php

namespace App\Domain\WhatsApp\Billing;

use App\Domain\AI\Financial\FxRateSnapshotResolver;
use App\Domain\AI\Pricing\DecimalMath;
use App\Models\WhatsAppMessageBillingEvent;
use App\Models\WhatsAppNumberBillingOwner;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * WhatsApp usage and ESTIMATED Meta cost per restaurant and per WhatsApp BUSINESS NUMBER, built only from provider billing
 * EVIDENCE: the signed Meta status facts captured in whatsapp_message_billing_events (PR #101 + Phase 5). It never uses
 * send attempts, never writes, and never charges anyone (plan §6, contract M-1..M-5).
 *
 * Per message (one provider message id of one restaurant):
 * - delivered   it has a `delivered` or `read` status. Its time is the earliest of those, and that is the period it belongs
 *               to. Only delivered messages can cost anything; `sent`-only or `failed` messages never do.
 * - category    Meta's `pricing.category` (service, utility, marketing, authentication, …). It is taken from the delivered
 *               status, else the read, sent or failed one. If missing → `unknown`.
 * - billable    Meta's `pricing.billable` from the same status. false = free (the reason is `pricing.type`, e.g.
 *               free_customer_service, free_entry_point). true = billable. Missing = unknown pricing, never assumed free or
 *               billable.
 * - allowance   the first N delivered SERVICE messages of each number in each calendar month (UTC) are the free allowance
 *               (config, default 1,000; plan §6.1). It is counted from the start of the month, even when the report period
 *               starts later. It is shown for visibility and cross-checked against Meta's own billable flag; disagreements
 *               are reported as mismatches, never silently "fixed".
 * - cost        only for billable messages: the rate card rate for (recipient market, category) at the delivery time, in its
 *               currency, converted to PKR with the historical FX snapshot when the rate is in USD. No market / no rate / no
 *               FX → counted as unresolved, never 0.
 * - owner       who Meta bills for the number at the delivery time (WhatsAppBillingOwnershipService). Unknown is never an
 *               OrderPilot expense.
 *
 * Duplicate, delayed and out-of-order statuses are harmless: capture keeps one row per (message, status), and this
 * consolidates them per message. A status that arrives late changes a past period's estimate, which is why all figures are
 * estimates until reconciled with Meta's invoice.
 */
final class WhatsAppUsageLedger
{
    private const PRICING_PREFERENCE = ['delivered', 'read', 'sent', 'failed'];

    public function __construct(
        private readonly WhatsAppBillingOwnershipService $owners,
        private readonly WhatsAppRateCardService $rates,
        private readonly FxRateSnapshotResolver $fx,
    ) {}

    public function allowancePerNumberMonth(): int
    {
        return max(0, (int) config('services.meta.free_service_messages_per_number_month', 1000));
    }

    /** @return array<string, array<string, mixed>> keyed by business id */
    public function summarize(CarbonInterface $start, CarbonInterface $end, ?string $businessId = null): array
    {
        $start = CarbonImmutable::instance($start)->utc();
        $end = CarbonImmutable::instance($end)->utc();
        $windowStart = $start->startOfMonth(); // allowance counts from the start of the first month

        $messages = $this->messages($windowStart, $end, $businessId);
        $ownerAt = $this->owners->resolver(array_values(array_unique(array_column($messages, 'phone_number_id'))));
        $rateAt = $this->rates->resolver();
        $limit = $this->allowancePerNumberMonth();

        usort($messages, fn (array $a, array $b) => [$a['delivered_at'], $a['provider_message_id']] <=> [$b['delivered_at'], $b['provider_message_id']]);
        $serviceIndex = [];
        $out = [];
        foreach ($messages as $m) {
            $month = $m['delivered_at']->format('Y-m');
            $slot = $m['phone_number_id'].'|'.$month;
            $withinAllowance = null;
            if ($m['category'] === 'service') {
                $serviceIndex[$slot] = ($serviceIndex[$slot] ?? 0) + 1;
                $withinAllowance = $serviceIndex[$slot] <= $limit;
            }
            if ($m['delivered_at']->lessThan($start)) {
                continue; // counted for the month's allowance only
            }

            $b = $m['business_id'];
            $n = $m['phone_number_id'];
            $num = $out[$b]['numbers'][$n] ?? $this->emptyNumber($n);
            $owner = $ownerAt($n, $m['delivered_at']);
            $num['delivered']++;
            $num['delivered_by_category'][$m['category']] = ($num['delivered_by_category'][$m['category']] ?? 0) + 1;
            $num['owners_seen'][$owner] = true;
            $num['months'][$month] ??= ['allowance_limit' => $limit, 'service_delivered' => 0, 'allowance_used' => 0, 'allowance_remaining' => $limit];

            if ($m['billable'] === false) {
                $num['free']++;
                $reason = $m['pricing_type'] ?: 'meta_reported_free';
                $num['free_by_reason'][$reason] = ($num['free_by_reason'][$reason] ?? 0) + 1;
            } elseif ($m['billable'] === true) {
                $num['billable']++;
                $num['billable_by_category'][$m['category']] = ($num['billable_by_category'][$m['category']] ?? 0) + 1;
                $this->cost($num, $m, $owner, $rateAt);
            } else {
                $num['unknown_pricing']++;
            }
            if ($withinAllowance === true && $m['billable'] === true) {
                $num['mismatches']['billable_within_free_allowance']++;
            } elseif ($withinAllowance === false && $m['billable'] === false) {
                $num['mismatches']['free_beyond_allowance']++;
            }
            $out[$b]['numbers'][$n] = $num;
        }

        // Allowance use per number and month, from the whole month (including days before the period).
        foreach ($serviceIndex as $slot => $count) {
            [$n, $month] = explode('|', $slot);
            foreach ($out as $b => $row) {
                if (isset($row['numbers'][$n]['months'][$month])) {
                    $out[$b]['numbers'][$n]['months'][$month] = [
                        'allowance_limit' => $limit, 'service_delivered' => $count,
                        'allowance_used' => min($count, $limit), 'allowance_remaining' => max(0, $limit - $count),
                    ];
                }
            }
        }
        foreach ($this->failed($start, $end, $businessId) as $f) {
            $out[$f['business_id']]['numbers'][$f['phone_number_id']] ??= $this->emptyNumber($f['phone_number_id']);
            $out[$f['business_id']]['numbers'][$f['phone_number_id']]['failed_not_delivered']++;
        }

        foreach ($out as $b => $row) {
            $out[$b] = $this->finish($row);
        }

        return $out;
    }

    /** @param array<string, mixed> $num */
    private function cost(array &$num, array $m, string $owner, callable $rateAt): void
    {
        if ($m['country_code'] === null) {
            $num['cost']['unresolved_market']++;

            return;
        }
        $rate = $rateAt($m['country_code'], $m['category'], $m['delivered_at']);
        if ($rate === null) {
            $num['cost']['unresolved_rate']++;

            return;
        }
        $amount = (string) $rate->rate;
        $num['cost']['by_currency'][$rate->currency] = DecimalMath::add($num['cost']['by_currency'][$rate->currency] ?? '0', $amount);
        $num['cost']['rate_version_ids'][(string) $rate->id] = true;
        $pkr = null;
        if ($rate->currency === 'PKR') {
            $pkr = $amount;
        } elseif ($rate->currency === 'USD') {
            try {
                $pkr = DecimalMath::multiply($amount, (string) $this->fx->resolve('USD', 'PKR', $m['delivered_at'])->rate);
            } catch (Throwable) {
                $pkr = null;
            }
        }
        $byOwner = $num['cost']['by_owner'][$owner] ?? ['messages' => 0, 'pkr' => '0', 'unconverted_messages' => 0];
        $byOwner['messages']++;
        if ($pkr === null) {
            $byOwner['unconverted_messages']++;
        } else {
            $byOwner['pkr'] = DecimalMath::add($byOwner['pkr'], $pkr);
        }
        $num['cost']['by_owner'][$owner] = $byOwner;
    }

    /**
     * One consolidated record per delivered message whose delivery time is in [from, end).
     *
     * @return list<array{business_id: string, phone_number_id: string, provider_message_id: string, delivered_at: CarbonImmutable, category: string, billable: ?bool, pricing_type: ?string, country_code: ?string}>
     */
    private function messages(CarbonImmutable $from, CarbonImmutable $end, ?string $businessId): array
    {
        $deliveredRows = WhatsAppMessageBillingEvent::withoutGlobalScopes()
            ->whereIn('status', ['delivered', 'read'])
            ->where(fn ($q) => $q->where(fn ($p) => $p->whereNotNull('provider_status_at')->where('provider_status_at', '>=', $from->subDays(31))->where('provider_status_at', '<', $end))
                ->orWhere(fn ($r) => $r->whereNull('provider_status_at')->where('received_at', '>=', $from->subDays(31))->where('received_at', '<', $end)))
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
            ->get(['business_id', 'provider_message_id']);
        $keys = $deliveredRows->map(fn ($r) => $r->business_id.'|'.$r->provider_message_id)->unique()->values();

        $records = [];
        foreach ($keys->chunk(500) as $chunk) {
            $byBusiness = $chunk->map(fn ($k) => explode('|', $k, 2))->groupBy(0);
            foreach ($byBusiness as $b => $pairs) {
                $rows = WhatsAppMessageBillingEvent::withoutGlobalScopes()->where('business_id', $b)
                    ->whereIn('provider_message_id', $pairs->pluck(1)->all())->get()->groupBy('provider_message_id');
                foreach ($rows as $messageId => $statuses) {
                    $record = $this->consolidate((string) $b, (string) $messageId, $statuses);
                    if ($record !== null && ! $record['delivered_at']->lessThan($from) && $record['delivered_at']->lessThan($end)) {
                        $records[] = $record;
                    }
                }
            }
        }

        return $records;
    }

    private function consolidate(string $businessId, string $messageId, $statuses): ?array
    {
        $time = fn (WhatsAppMessageBillingEvent $e) => CarbonImmutable::instance($e->provider_status_at ?? $e->received_at)->utc();
        $delivered = $statuses->filter(fn ($e) => in_array($e->status, ['delivered', 'read'], true));
        if ($delivered->isEmpty()) {
            return null;
        }
        $pricing = null;
        foreach (self::PRICING_PREFERENCE as $status) {
            $pricing = $statuses->first(fn ($e) => $e->status === $status && ($e->pricing_category !== null || $e->billable !== null));
            if ($pricing) {
                break;
            }
        }

        return [
            'business_id' => $businessId,
            'phone_number_id' => (string) $statuses->first()->phone_number_id,
            'provider_message_id' => $messageId,
            'delivered_at' => $delivered->map($time)->sort()->first(),
            'category' => $pricing?->pricing_category ? strtolower((string) $pricing->pricing_category) : 'unknown',
            'billable' => $pricing?->billable,
            'pricing_type' => $pricing?->pricing_type,
            'country_code' => $statuses->first(fn ($e) => $e->recipient_country_code !== null)?->recipient_country_code,
        ];
    }

    /** Failed statuses in the period of messages that were never delivered. @return list<array{business_id: string, phone_number_id: string}> */
    private function failed(CarbonImmutable $start, CarbonImmutable $end, ?string $businessId): array
    {
        return WhatsAppMessageBillingEvent::withoutGlobalScopes()->where('status', 'failed')
            ->where(fn ($q) => $q->where(fn ($p) => $p->whereNotNull('provider_status_at')->where('provider_status_at', '>=', $start)->where('provider_status_at', '<', $end))
                ->orWhere(fn ($r) => $r->whereNull('provider_status_at')->where('received_at', '>=', $start)->where('received_at', '<', $end)))
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('whatsapp_message_billing_events as d')
                ->whereColumn('d.business_id', 'whatsapp_message_billing_events.business_id')
                ->whereColumn('d.provider_message_id', 'whatsapp_message_billing_events.provider_message_id')
                ->whereIn('d.status', ['delivered', 'read']))
            ->get(['business_id', 'phone_number_id'])
            ->map(fn ($r) => ['business_id' => (string) $r->business_id, 'phone_number_id' => (string) $r->phone_number_id])->all();
    }

    /** @return array<string, mixed> */
    private function emptyNumber(string $phoneNumberId): array
    {
        return [
            'phone_number_id' => $phoneNumberId, 'delivered' => 0, 'delivered_by_category' => [], 'free' => 0, 'free_by_reason' => [],
            'billable' => 0, 'billable_by_category' => [], 'unknown_pricing' => 0, 'failed_not_delivered' => 0, 'owners_seen' => [], 'months' => [],
            'mismatches' => ['billable_within_free_allowance' => 0, 'free_beyond_allowance' => 0],
            'cost' => ['by_currency' => [], 'by_owner' => [], 'unresolved_market' => 0, 'unresolved_rate' => 0, 'rate_version_ids' => []],
        ];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function finish(array $row): array
    {
        $numbers = [];
        $orderpilotPkr = '0';
        $orderpilotUnconverted = 0;
        $unknownOwnerBillable = 0;
        $unresolved = 0;
        foreach ($row['numbers'] as $n) {
            $n['owners_seen'] = array_keys($n['owners_seen']);
            $n['cost']['rate_version_ids'] = array_keys($n['cost']['rate_version_ids']);
            $n['cost']['estimated_complete'] = $n['unknown_pricing'] === 0 && $n['cost']['unresolved_market'] === 0 && $n['cost']['unresolved_rate'] === 0
                && array_sum(array_column($n['cost']['by_owner'], 'unconverted_messages')) === 0;
            $op = $n['cost']['by_owner'][WhatsAppNumberBillingOwner::OWNER_ORDERPILOT] ?? null;
            if ($op) {
                $orderpilotPkr = DecimalMath::add($orderpilotPkr, $op['pkr']);
                $orderpilotUnconverted += $op['unconverted_messages'];
            }
            $unknownOwnerBillable += $n['cost']['by_owner'][WhatsAppNumberBillingOwner::OWNER_UNKNOWN]['messages'] ?? 0;
            $unresolved += $n['unknown_pricing'] + $n['cost']['unresolved_market'] + $n['cost']['unresolved_rate'];
            ksort($n['months']);
            $numbers[] = $n;
        }

        return [
            'numbers' => $numbers,
            'orderpilot_borne' => [
                'estimated_pkr' => DecimalMath::normalize($orderpilotPkr),
                'unconverted_messages' => $orderpilotUnconverted,
            ],
            'unknown_owner_billable_messages' => $unknownOwnerBillable,
            'unresolved_messages' => $unresolved,
        ];
    }
}
