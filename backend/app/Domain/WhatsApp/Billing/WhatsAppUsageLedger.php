<?php

namespace App\Domain\WhatsApp\Billing;

use App\Domain\AI\Financial\FxRateSnapshotResolver;
use App\Domain\AI\Pricing\DecimalMath;
use App\Models\WhatsAppMessageBillingEvent;
use App\Models\WhatsAppNumberBillingOwner;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Throwable;

/**
 * WhatsApp usage and ESTIMATED Meta cost per restaurant and per WhatsApp BUSINESS NUMBER, built only from provider billing
 * EVIDENCE: the signed Meta status facts captured in whatsapp_message_billing_events (PR #101 + Phase 5). It never uses
 * send attempts, never writes, and never charges anyone (plan §6, contract M-1..M-9).
 *
 * Per message (one provider message id of one restaurant), from ALL its stored status rows:
 * - delivered   it has a `delivered` or `read` status. Its time is the earliest of those, and that is the period it belongs
 *               to. Only delivered messages can cost anything; `sent`-only or `failed` messages never do.
 * - evidence    each field is resolved on its own (field-aware): billable, category, pricing type and recipient market are
 *               each taken from the first row that HAS that field, in the order delivered → read → sent → failed, then
 *               earliest provider time, then earliest received time, then id (deterministic). A field missing on one
 *               status is therefore filled from another status of the same message.
 * - conflicts   if the rows of a message carry DIFFERENT non-null values for billable, category or market, that field is not
 *               guessed: billable → `conflicting` pricing (neither free nor billable), category → `conflicting`, market →
 *               unresolved. Each is counted (`evidence.conflicts`) and makes the estimate incomplete. A pricing-type
 *               disagreement is reported only (it does not change free/billable).
 * - billable    Meta's `pricing.billable`: false = free (the reason is `pricing.type`), true = billable, missing = unknown
 *               pricing, never assumed free or billable.
 * - allowance   the first N delivered SERVICE messages of each number in each calendar month (UTC) are the free allowance
 *               (config, default 1,000; plan §6.1), counted from the start of the month. Shown for visibility and
 *               cross-checked against Meta's own flag; disagreements are reported as mismatches, never "fixed".
 * - owner       who Meta bills for the number at the delivery time (WhatsAppBillingOwnershipService). It is classified for
 *               EVERY billable or undetermined message before, and independently of, price resolution. Unknown is never
 *               an OrderPilot expense.
 * - cost        only for billable messages: the rate for (market, category) at the delivery time, converted to PKR with the
 *               historical FX snapshot when in USD. No market / category / rate / FX → counted as unpriced, never 0.
 * - coverage    a period is only complete if captured evidence exists for all of it (capture on, not before the first
 *               retained fact, not older than the retention period). Otherwise every figure is flagged incomplete, so an
 *               old or uncaptured period can never look like a complete zero. A period that has not fully ended is
 *               `period_in_progress` (observed to date, never complete).
 */
final class WhatsAppUsageLedger
{
    private const STATUS_PRECEDENCE = ['delivered' => 0, 'read' => 1, 'sent' => 2, 'failed' => 3];

    public const COVERAGE_COMPLETE = 'complete';

    public const COVERAGE_CAPTURE_DISABLED = 'capture_disabled';

    public const COVERAGE_NO_EVIDENCE = 'no_evidence';

    public const COVERAGE_BEFORE_EVIDENCE = 'before_first_retained_evidence';

    public const COVERAGE_OUT_OF_RETENTION = 'out_of_retention';

    /** The period has not fully elapsed: its figures are observed to date, never final. */
    public const COVERAGE_PERIOD_IN_PROGRESS = 'period_in_progress';

    public function __construct(
        private readonly WhatsAppBillingOwnershipService $owners,
        private readonly WhatsAppRateCardService $rates,
        private readonly FxRateSnapshotResolver $fx,
    ) {}

    public function allowancePerNumberMonth(): int
    {
        return max(0, (int) config('services.meta.free_service_messages_per_number_month', 1000));
    }

    public function retentionDays(): int
    {
        return max(30, (int) config('services.meta.billing_capture_retention_days', 400));
    }

    /**
     * Whether captured evidence covers [start, end). Evidence starts at the oldest retained fact (capture start, or what
     * pruning left) and never reaches further back than the retention period.
     *
     * @return array{status: string, complete: bool, evidence_from: ?string, retention_days: int, retention_floor: string, capture_enabled: bool, note: ?string, period_elapsed: bool, observed_until: string}
     */
    public function coverage(CarbonInterface $start, CarbonInterface $end): array
    {
        $start = CarbonImmutable::instance($start)->utc();
        $end = CarbonImmutable::instance($end)->utc();
        $now = CarbonImmutable::now('UTC');
        $enabled = (bool) config('services.meta.billing_capture_enabled', false);
        $from = WhatsAppMessageBillingEvent::withoutGlobalScopes()->min('received_at');
        $from = $from === null ? null : CarbonImmutable::parse($from, 'UTC');
        $floor = $now->subDays($this->retentionDays());

        [$status, $note] = match (true) {
            ! $enabled => [self::COVERAGE_CAPTURE_DISABLED, 'Meta billing capture is off, so usage cannot be complete.'],
            $start->lessThan($floor) => [self::COVERAGE_OUT_OF_RETENTION, 'The period starts before the retention period; its evidence may have been pruned.'],
            $from === null => [self::COVERAGE_NO_EVIDENCE, 'No Meta billing evidence has been captured yet.'],
            $start->lessThan($from) => [self::COVERAGE_BEFORE_EVIDENCE, 'The period starts before the oldest retained Meta billing evidence.'],
            // Statuses of messages delivered before now can still arrive, and later deliveries will add usage.
            $end->greaterThan($now) => [self::COVERAGE_PERIOD_IN_PROGRESS, 'The period has not ended yet: figures are observed to date and will change.'],
            default => [self::COVERAGE_COMPLETE, null],
        };

        return [
            'status' => $status, 'complete' => $status === self::COVERAGE_COMPLETE,
            'evidence_from' => $from?->toIso8601String(), 'retention_days' => $this->retentionDays(),
            'retention_floor' => $floor->toIso8601String(), 'capture_enabled' => $enabled, 'note' => $note,
            'period_elapsed' => ! $end->greaterThan($now), 'observed_until' => ($end->greaterThan($now) ? $now : $end)->toIso8601String(),
        ];
    }

    /** @return array<string, array<string, mixed>> keyed by business id */
    public function summarize(CarbonInterface $start, CarbonInterface $end, ?string $businessId = null): array
    {
        $start = CarbonImmutable::instance($start)->utc();
        $end = CarbonImmutable::instance($end)->utc();
        $windowStart = $start->startOfMonth(); // allowance counts from the start of the first month
        $coverage = $this->coverage($start, $end);
        $evidenceFrom = $coverage['evidence_from'] === null ? null : CarbonImmutable::parse($coverage['evidence_from']);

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
            $monthStart = $m['delivered_at']->startOfMonth();
            $num['months'][$month] ??= $this->month($limit, 0, $evidenceFrom !== null && ! $monthStart->lessThan($evidenceFrom));
            foreach ($m['conflicts'] as $field) {
                $num['evidence']['conflicts'][$field]++;
            }
            $num['evidence']['conflicting_messages'] += $m['conflicts'] === [] ? 0 : 1;
            $num['evidence']['fields_from_several_statuses'] += $m['merged'] ? 1 : 0;

            // Ownership is classified for every message that is or may be billable, before and independently of pricing.
            if ($m['billable'] !== false) {
                $num['cost']['by_owner'][$owner] ??= $this->emptyOwner();
            }
            if ($m['billable'] === false) {
                $num['free']++;
                $reason = $m['pricing_type'] ?: 'meta_reported_free';
                $num['free_by_reason'][$reason] = ($num['free_by_reason'][$reason] ?? 0) + 1;
            } elseif ($m['billable'] === true) {
                $num['billable']++;
                $num['billable_by_category'][$m['category']] = ($num['billable_by_category'][$m['category']] ?? 0) + 1;
                $num['cost']['by_owner'][$owner]['billable_messages']++;
                $this->price($num, $m, $owner, $rateAt);
            } else {
                $m['pricing_conflict'] ? $num['conflicting_pricing']++ : $num['unknown_pricing']++;
                $num['cost']['by_owner'][$owner]['undetermined_messages']++;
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
                    $out[$b]['numbers'][$n]['months'][$month] = $this->month($limit, $count, $row['numbers'][$n]['months'][$month]['evidence_complete']);
                }
            }
        }
        foreach ($this->failed($start, $end, $businessId) as $f) {
            $out[$f['business_id']]['numbers'][$f['phone_number_id']] ??= $this->emptyNumber($f['phone_number_id']);
            $out[$f['business_id']]['numbers'][$f['phone_number_id']]['failed_not_delivered']++;
        }

        foreach ($out as $b => $row) {
            $out[$b] = $this->finish($row, $coverage);
        }

        return $out;
    }

    /** The figures of a restaurant with no captured Meta usage in the period (still carrying the period's coverage). */
    public function emptySummary(array $coverage): array
    {
        return $this->finish(['numbers' => []], $coverage);
    }

    /** @return array{allowance_limit: int, service_delivered: int, allowance_used: int, allowance_remaining: int, evidence_complete: bool} */
    private function month(int $limit, int $count, bool $evidenceComplete): array
    {
        return ['allowance_limit' => $limit, 'service_delivered' => $count, 'allowance_used' => min($count, $limit), 'allowance_remaining' => max(0, $limit - $count), 'evidence_complete' => $evidenceComplete];
    }

    /** Price one billable message (its owner is already counted). @param array<string, mixed> $num */
    private function price(array &$num, array $m, string $owner, callable $rateAt): void
    {
        $unpriced = function (string $reason) use (&$num, $owner): void {
            $num['cost'][$reason]++;
            $num['cost']['by_owner'][$owner]['unpriced_messages']++;
        };
        if ($m['country_code'] === null) {
            $unpriced('unresolved_market');

            return;
        }
        if (in_array($m['category'], ['unknown', 'conflicting'], true)) {
            $unpriced('unresolved_category');

            return;
        }
        $rate = $rateAt($m['country_code'], $m['category'], $m['delivered_at']);
        if ($rate === null) {
            $unpriced('unresolved_rate');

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
        $byOwner = &$num['cost']['by_owner'][$owner];
        $byOwner['priced_messages']++;
        if ($pkr === null) {
            $byOwner['unconverted_messages']++;
        } else {
            $byOwner['pkr'] = DecimalMath::add($byOwner['pkr'], $pkr);
        }
    }

    /**
     * One consolidated record per delivered message whose delivery time is in [from, end).
     *
     * @return list<array<string, mixed>>
     */
    private function messages(CarbonImmutable $from, CarbonImmutable $end, ?string $businessId, ?string $phoneNumberId = null): array
    {
        $deliveredRows = WhatsAppMessageBillingEvent::withoutGlobalScopes()
            ->whereIn('status', ['delivered', 'read'])
            ->where(fn ($q) => $q->where(fn ($p) => $p->whereNotNull('provider_status_at')->where('provider_status_at', '>=', $from->subDays(31))->where('provider_status_at', '<', $end))
                ->orWhere(fn ($r) => $r->whereNull('provider_status_at')->where('received_at', '>=', $from->subDays(31))->where('received_at', '<', $end)))
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
            ->when($phoneNumberId !== null, fn ($q) => $q->where('phone_number_id', $phoneNumberId))   // read-only narrowing for per-number callers; null = unchanged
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

    /**
     * Field-aware consolidation of all stored rows of one message (see the class comment).
     *
     * @param  Collection<int, WhatsAppMessageBillingEvent>  $statuses
     */
    private function consolidate(string $businessId, string $messageId, Collection $statuses): ?array
    {
        $time = fn (WhatsAppMessageBillingEvent $e) => CarbonImmutable::instance($e->provider_status_at ?? $e->received_at)->utc();
        $delivered = $statuses->filter(fn ($e) => in_array($e->status, ['delivered', 'read'], true));
        if ($delivered->isEmpty()) {
            return null;
        }
        // Deterministic precedence: status, then provider time, then received time, then id.
        $ordered = $statuses->sortBy([
            fn ($a, $b) => (self::STATUS_PRECEDENCE[$a->status] ?? 9) <=> (self::STATUS_PRECEDENCE[$b->status] ?? 9),
            fn ($a, $b) => $time($a) <=> $time($b),
            fn ($a, $b) => CarbonImmutable::instance($a->received_at) <=> CarbonImmutable::instance($b->received_at),
            fn ($a, $b) => strcmp((string) $a->id, (string) $b->id),
        ])->values();

        $conflicts = [];
        $sources = [];
        $resolve = function (string $field, callable $read) use ($ordered, &$conflicts, &$sources) {
            $values = [];
            $first = null;
            foreach ($ordered as $row) {
                $value = $read($row);
                if ($value === null) {
                    continue;
                }
                $values[var_export($value, true)] = true;
                if ($first === null) {
                    $first = ['value' => $value, 'row' => (string) $row->id];
                }
            }
            if (count($values) > 1) {
                $conflicts[] = $field;

                return ['value' => null, 'conflict' => true];
            }
            if ($first !== null) {
                $sources[$field] = $first['row'];
            }

            return ['value' => $first['value'] ?? null, 'conflict' => false];
        };

        $billable = $resolve('billable', fn ($e) => $e->billable);
        $category = $resolve('category', fn ($e) => $e->pricing_category === null ? null : strtolower((string) $e->pricing_category));
        $market = $resolve('country_code', fn ($e) => $e->recipient_country_code);
        $type = $resolve('pricing_type', fn ($e) => $e->pricing_type);
        if ($type['conflict']) {
            // Informational only: take the value of the highest-precedence row that has one, and keep the conflict visible.
            $type['value'] = $ordered->first(fn ($e) => $e->pricing_type !== null)?->pricing_type;
        }

        return [
            'business_id' => $businessId,
            'phone_number_id' => (string) $statuses->first()->phone_number_id,
            'provider_message_id' => $messageId,
            'delivered_at' => $delivered->map($time)->sort()->first(),
            'category' => $category['conflict'] ? 'conflicting' : ($category['value'] ?? 'unknown'),
            'billable' => $billable['value'],
            'pricing_conflict' => $billable['conflict'],
            'pricing_type' => $type['value'],
            'country_code' => $market['value'],
            'conflicts' => $conflicts,
            'merged' => count(array_unique(array_intersect_key($sources, ['billable' => 1, 'category' => 1, 'country_code' => 1]))) > 1,
        ];
    }

    /**
     * READ-ONLY additive accessor: every DELIVERED message (consolidated exactly as summarize() does) whose first delivered/read time
     * lies in [start, end), with its resolved category and any evidence conflicts. It applies no calendar-month or allowance
     * logic, so a caller can count in ANY exact UTC window (for example a WABA-local month). summarize() is unchanged.
     *
     * @return list<array{business_id: string, phone_number_id: string, provider_message_id: string, delivered_at: CarbonImmutable, category: string, conflicts: list<string>}>
     */
    public function deliveredMessages(CarbonInterface $start, CarbonInterface $end, ?string $businessId = null, ?string $phoneNumberId = null): array
    {
        return array_map(fn (array $m) => array_intersect_key($m, array_flip(['business_id', 'phone_number_id', 'provider_message_id', 'delivered_at', 'category', 'conflicts'])),
            $this->messages(CarbonImmutable::instance($start)->utc(), CarbonImmutable::instance($end)->utc(), $businessId, $phoneNumberId));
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
            ->get(['business_id', 'phone_number_id', 'provider_message_id'])
            ->unique(fn ($r) => $r->business_id.'|'.$r->provider_message_id) // several failed variants are still one message
            ->map(fn ($r) => ['business_id' => (string) $r->business_id, 'phone_number_id' => (string) $r->phone_number_id])->values()->all();
    }

    /** @return array<string, mixed> */
    private function emptyNumber(string $phoneNumberId): array
    {
        return [
            'phone_number_id' => $phoneNumberId, 'delivered' => 0, 'delivered_by_category' => [], 'free' => 0, 'free_by_reason' => [],
            'billable' => 0, 'billable_by_category' => [], 'unknown_pricing' => 0, 'conflicting_pricing' => 0, 'failed_not_delivered' => 0,
            'owners_seen' => [], 'months' => [],
            'mismatches' => ['billable_within_free_allowance' => 0, 'free_beyond_allowance' => 0],
            'evidence' => ['conflicting_messages' => 0, 'conflicts' => ['billable' => 0, 'category' => 0, 'country_code' => 0, 'pricing_type' => 0], 'fields_from_several_statuses' => 0],
            'cost' => ['by_currency' => [], 'by_owner' => [], 'unresolved_market' => 0, 'unresolved_category' => 0, 'unresolved_rate' => 0, 'rate_version_ids' => []],
        ];
    }

    /** @return array{billable_messages: int, undetermined_messages: int, priced_messages: int, unpriced_messages: int, unconverted_messages: int, pkr: string} */
    private function emptyOwner(): array
    {
        return ['billable_messages' => 0, 'undetermined_messages' => 0, 'priced_messages' => 0, 'unpriced_messages' => 0, 'unconverted_messages' => 0, 'pkr' => '0'];
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $coverage @return array<string, mixed> */
    private function finish(array $row, array $coverage): array
    {
        $numbers = [];
        $orderpilot = $this->emptyOwner();
        $unknown = $this->emptyOwner();
        $unresolved = 0;
        foreach ($row['numbers'] as $n) {
            $n['owners_seen'] = array_keys($n['owners_seen']);
            $n['cost']['rate_version_ids'] = array_keys($n['cost']['rate_version_ids']);
            $n['cost']['estimated_complete'] = $coverage['complete'] && $n['unknown_pricing'] === 0 && $n['conflicting_pricing'] === 0
                && $n['cost']['unresolved_market'] === 0 && $n['cost']['unresolved_category'] === 0 && $n['cost']['unresolved_rate'] === 0
                && array_sum(array_column($n['cost']['by_owner'], 'unconverted_messages')) === 0;
            foreach ([WhatsAppNumberBillingOwner::OWNER_ORDERPILOT => &$orderpilot, WhatsAppNumberBillingOwner::OWNER_UNKNOWN => &$unknown] as $owner => &$total) {
                foreach ($n['cost']['by_owner'][$owner] ?? [] as $key => $value) {
                    $total[$key] = $key === 'pkr' ? DecimalMath::add($total[$key], $value) : $total[$key] + $value;
                }
            }
            unset($total);
            foreach ($n['cost']['by_owner'] as $owner => $o) {
                $n['cost']['by_owner'][$owner]['pkr'] = DecimalMath::normalize($o['pkr']);
            }
            $unresolved += $n['unknown_pricing'] + $n['conflicting_pricing'] + $n['cost']['unresolved_market'] + $n['cost']['unresolved_category'] + $n['cost']['unresolved_rate'];
            ksort($n['months']);
            $numbers[] = $n;
        }

        // OrderPilot's own cost is complete only if the period is covered by evidence, every OrderPilot-billed message is
        // priced and converted and determined, and no message of an unknown owner could be OrderPilot's (fail closed).
        $complete = $coverage['complete'] && $orderpilot['unpriced_messages'] === 0 && $orderpilot['unconverted_messages'] === 0
            && $orderpilot['undetermined_messages'] === 0 && $unknown['billable_messages'] === 0 && $unknown['undetermined_messages'] === 0;

        return [
            'numbers' => $numbers,
            'evidence_coverage' => $coverage,
            'orderpilot_borne' => [
                'estimated_pkr' => DecimalMath::normalize($orderpilot['pkr']),
                'billable_messages' => $orderpilot['billable_messages'],
                'priced_messages' => $orderpilot['priced_messages'],
                'unpriced_messages' => $orderpilot['unpriced_messages'],
                'unconverted_messages' => $orderpilot['unconverted_messages'],
                'undetermined_messages' => $orderpilot['undetermined_messages'],
                'complete' => $complete,
            ],
            'unknown_owner_billable_messages' => $unknown['billable_messages'],
            'unknown_owner_undetermined_messages' => $unknown['undetermined_messages'],
            'unresolved_messages' => $unresolved,
        ];
    }
}
