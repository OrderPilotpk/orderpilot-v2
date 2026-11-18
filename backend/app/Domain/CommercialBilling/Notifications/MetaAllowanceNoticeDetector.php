<?php

namespace App\Domain\CommercialBilling\Notifications;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\WhatsApp\Billing\WhatsAppBillingOwnershipService;
use App\Domain\WhatsApp\Billing\WhatsAppUsageLedger;
use App\Models\Business;
use App\Models\CommercialNotificationEvent;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppMessageBillingEvent;
use App\Models\WhatsAppNumberBillingOwner;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Meta service-message allowance notices at 80 % and 100 % (decision D9). READ ONLY: it reads the signed Meta status evidence
 * through WhatsAppUsageLedger and the effective-dated billing ownership; it never writes billing evidence, never changes capture,
 * wallet or pricing, and never sends or routes a WhatsApp message.
 *
 * Reference (Meta pricing docs, checked when this was written; reconfirm before activation): each business PHONE NUMBER has a free
 * tier of 1,000 delivered service messages per month, and it resets at 12am in the MESSAGING ACCOUNT TIMEZONE. The configured
 * allowance (services.meta.free_service_messages_per_number_month) is a reference, not Meta's invoice.
 *
 * FAIL CLOSED (no customer notice and no invented period) unless ALL of these are proven, both when the notice is recorded and again
 * when it is delivered or listed:
 *  - Meta billing capture is on and the period is covered by retained evidence;
 *  - the number maps to exactly one WABA, and that WABA has an operator-attested IANA timezone
 *    (commercial_notifications.meta.waba_timezones, empty by default). The repository stores NO WABA timezone and Meta documents
 *    `timezone_id` as an opaque id, so no timezone is ever derived from UTC, the restaurant or the server;
 *  - the effective-dated billing owner is `restaurant_direct` for the WHOLE billing period;
 *  - the service-message classification is reliable (nothing conflicting/unknown could change a threshold);
 *  - the restaurant is an approved, active PAYG restaurant (checked BEFORE any event is recorded).
 * `orderpilot`-billed numbers produce SuperAdmin-internal problems only; every evidence gap is a bounded, aggregated SuperAdmin
 * DIAGNOSTIC (never a Meta charge). Current-period usage is always incomplete. Wording is PROVISIONAL.
 *
 * Cost: the evidence is read once per restaurant and billing period (not once per number); connections, ownership and businesses are
 * loaded in one query each. A failure for one number is isolated and reported as a gap.
 */
final class MetaAllowanceNoticeDetector
{
    public const A80 = 'payg_meta_allowance_80';

    public const A100 = 'payg_meta_allowance_100';

    public const KINDS = [self::A80, self::A100];

    public const DIAGNOSTICS_CACHE_KEY = 'payg_meta_diagnostics_v1';

    private const WINDOW_DAYS = 35;

    private const SAMPLE = 5;

    public function __construct(
        private readonly WhatsAppUsageLedger $ledger,
        private readonly WhatsAppBillingOwnershipService $owners,
        private readonly BusinessAccessPolicy $access,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('commercial_notifications.meta.enabled');
    }

    /**
     * The WABA-local calendar month containing $now, as exact UTC instants, or null when the WABA timezone is not proven.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable, timezone: string}|null
     */
    public function period(string $wabaId, CarbonImmutable $now): ?array
    {
        $zone = ((array) config('commercial_notifications.meta.waba_timezones'))[$wabaId] ?? null;
        if (! is_string($zone) || $zone === '' || ! in_array($zone, DateTimeZone::listIdentifiers(), true)) {
            return null;
        }
        $localStart = $now->setTimezone($zone)->startOfMonth();

        return ['start' => $localStart->utc(), 'end' => $localStart->addMonth()->startOfMonth()->utc(), 'timezone' => $zone];
    }

    /** At or above the percent threshold of the allowance, by integer comparison only. */
    private static function met(int $count, int $allowance, int $percent): bool
    {
        return $count * 100 >= $allowance * $percent;
    }

    /**
     * One full evaluation: customer drafts, SuperAdmin-internal problems and bounded diagnostics (gaps, aggregated by reason).
     *
     * @return array{drafts: list<array<string, mixed>>, gaps: array<string, string>, internal: array<string, string>}
     */
    public function detect(CarbonImmutable $now): array
    {
        $out = ['drafts' => [], 'gaps' => [], 'internal' => []];
        $byReason = [];
        $note = function (string $reason, string $subject) use (&$byReason): void {
            $byReason[$reason][] = $subject;
        };

        if (! (bool) config('services.meta.billing_capture_enabled', false)) {
            $connected = $this->connectedNumbers();
            if ($connected > 0) {
                $note('capture_disabled', "{$connected} connected number(s)");
            }
            $this->aggregate($byReason, $out);

            return $out;
        }
        $allowance = $this->ledger->allowancePerNumberMonth();
        if ($allowance < 1) {
            return $out;
        }

        $since = $now->subDays(self::WINDOW_DAYS);
        $candidates = WhatsAppMessageBillingEvent::withoutGlobalScopes()->whereIn('status', ['delivered', 'read'])
            ->where(fn ($q) => $q->where('provider_status_at', '>=', $since)->orWhere(fn ($r) => $r->whereNull('provider_status_at')->where('received_at', '>=', $since)))
            ->distinct()->orderBy('business_id')->orderBy('phone_number_id')->get(['business_id', 'phone_number_id'])
            ->map(fn ($c) => [(string) $c->business_id, (string) $c->phone_number_id])->all();

        $assessments = $this->analyse($candidates, $now, $allowance);
        $businesses = Business::withoutGlobalScopes()->whereIn('id', array_unique(array_column($candidates, 0)) ?: ['-'])->get()->keyBy(fn ($b) => (string) $b->id);
        $internalGroups = [];
        foreach ($candidates as [$businessId, $phone]) {
            $a = $assessments[$businessId.'|'.$phone];
            if ($a['status'] === 'gap') {
                $note($a['reason'], $phone);

                continue;
            }
            $service = $a['service'];
            $crossed = array_filter([80 => self::met($service, $allowance, 80), 100 => self::met($service, $allowance, 100)]);
            if ($crossed === []) {
                continue;
            }
            $start = $a['period']['start'];
            if ($a['owner'] !== WhatsAppNumberBillingOwner::OWNER_RESTAURANT_DIRECT) {
                // OrderPilot-billed: SuperAdmin-internal only. Aggregated per billing period and threshold (never dropped, never one per number).
                foreach (array_keys($crossed) as $percent) {
                    // The group key is the EXACT billing period (UTC start AND end, which differ across DST rules) plus the threshold.
                    $internalGroups[$start->getTimestamp().'-'.$a['period']['end']->getTimestamp().'|'.$percent][] = $phone;
                }

                continue;
            }
            $business = $businesses[$businessId] ?? null;
            if ($business === null || ! $this->eligible($business)) {
                continue;   // ineligible restaurants never get a customer event (checked before the recorder is ever reached)
            }
            $label = "{$phone}|".$start->getTimestamp();
            $facts = [
                'phone_number_id' => $phone, 'billing_owner' => $a['owner'], 'period_start' => $start->toIso8601String(), 'period_end' => $a['period']['end']->toIso8601String(),
                'waba_timezone' => $a['period']['timezone'], 'timezone' => $a['period']['timezone'], 'allowance' => $allowance, 'observed_service_messages' => $service,
                'incomplete' => $a['coverage'] !== WhatsAppUsageLedger::COVERAGE_COMPLETE,
            ];
            foreach (array_keys($crossed) as $percent) {
                $draftFacts = $facts + ['threshold_percent' => $percent];
                // Both thresholds first seen together: one combined notification, as for the wallet thresholds.
                if ($percent === 80 && isset($crossed[100]) && ! CommercialNotificationEvent::query()->where(['business_id' => $businessId, 'kind' => self::A80, 'dedupe_key' => $label])->exists()) {
                    $draftFacts['combined_into'] = self::A100;
                }
                $out['drafts'][] = ['business_id' => $businessId, 'kind' => $percent === 100 ? self::A100 : self::A80, 'dedupe_key' => $label, 'facts' => $draftFacts, 'occurred_at' => $now];
            }
        }

        foreach ($internalGroups as $groupKey => $numbers) {
            [$span, $percent] = explode('|', $groupKey);
            [$periodStart, $periodEnd] = array_map('intval', explode('-', $span));
            $sample = array_slice($numbers, 0, self::SAMPLE);
            $more = count($numbers) - count($sample);
            $out['internal']["payg_meta_internal:{$periodStart}-{$periodEnd}:{$percent}"] = count($numbers)." OrderPilot-billed WhatsApp number(s) reached {$percent}% of the {$allowance}-message monthly reference in the Meta billing period ".CarbonImmutable::createFromTimestampUTC($periodStart)->toIso8601String().' to '.CarbonImmutable::createFromTimestampUTC($periodEnd)->toIso8601String().': '.implode(', ', $sample).($more > 0 ? " (+{$more} more)" : '').'. Figures are observed delivered service messages, incomplete until the period ends, and are not confirmed Meta charges; the Meta billing records are authoritative.';
        }

        // Connected numbers that have no delivered evidence at all in the window (bounded: a count and a short sample).
        [$silent, $sample] = $this->silentNumbers($since);
        if ($silent > 0) {
            $note('no_delivered_evidence', implode(', ', $sample).($silent > count($sample) ? ' (+'.($silent - count($sample)).' more)' : ''));
        }
        $this->aggregate($byReason, $out);

        return $out;
    }

    /**
     * Evaluates many (business, phone) pairs with a bounded number of queries: businesses, connections and ownership history in one
     * query each, coverage once per period, and the evidence once per (restaurant, period). A failing number or period is isolated.
     *
     * @param  list<array{0: string, 1: string}>  $pairs
     * @return array<string, array<string, mixed>> keyed "business|phone": ['status' => 'gap', 'reason' => ...] or ['status' => 'ok', owner, period, coverage, service]
     */
    private function analyse(array $pairs, CarbonImmutable $now, int $allowance): array
    {
        $results = [];
        if ($pairs === []) {
            return $results;
        }
        $businessIds = array_values(array_unique(array_column($pairs, 0)));
        $phones = array_values(array_unique(array_column($pairs, 1)));
        $connections = WhatsAppConnection::withoutGlobalScopes()->whereIn('business_id', $businessIds)->get(['business_id', 'meta_phone_number_id', 'phone_number_id', 'meta_waba_id'])->groupBy('business_id');
        $history = WhatsAppNumberBillingOwner::query()->whereIn('phone_number_id', $phones)->orderBy('effective_from')->get()->groupBy('phone_number_id');
        $coverage = [];
        $groups = [];

        foreach ($pairs as [$businessId, $phone]) {
            $key = $businessId.'|'.$phone;
            try {
                if ($phone === '' || mb_strlen($phone) > 64) {
                    $results[$key] = ['status' => 'gap', 'reason' => 'malformed_phone_number_id'];

                    continue;
                }
                $wabas = ($connections[$businessId] ?? collect())->filter(fn ($c) => (string) $c->meta_phone_number_id === $phone || (string) $c->phone_number_id === $phone)
                    ->pluck('meta_waba_id')->filter()->unique()->values();
                if ($wabas->count() !== 1) {
                    $results[$key] = ['status' => 'gap', 'reason' => $wabas->isEmpty() ? 'waba_unresolved' : 'waba_ambiguous'];

                    continue;
                }
                $period = $this->period((string) $wabas[0], $now);
                if ($period === null) {
                    $results[$key] = ['status' => 'gap', 'reason' => 'waba_timezone_unresolved'];

                    continue;
                }
                $records = $history[$phone] ?? collect();
                if ($records->contains(fn (WhatsAppNumberBillingOwner $r) => (string) $r->business_id !== $businessId)) {
                    $results[$key] = ['status' => 'gap', 'reason' => 'owner_attribution_ambiguous'];

                    continue;
                }
                if ($records->contains(fn (WhatsAppNumberBillingOwner $r) => $r->effective_from->greaterThan($period['start']) && $r->effective_from->lessThanOrEqualTo($now))) {
                    $results[$key] = ['status' => 'gap', 'reason' => 'owner_changed_in_period'];

                    continue;
                }
                $owner = WhatsAppNumberBillingOwner::OWNER_UNKNOWN;
                foreach ($records as $r) {
                    if ($r->effective_from->lessThanOrEqualTo($period['start'])) {
                        $owner = $r->owner;
                    }
                }
                if ($owner === WhatsAppNumberBillingOwner::OWNER_UNKNOWN) {
                    $results[$key] = ['status' => 'gap', 'reason' => 'billing_owner_unknown'];

                    continue;
                }
                $span = $period['start']->getTimestamp().'-'.$period['end']->getTimestamp();
                $coverage[$span] ??= $this->ledger->coverage($period['start'], $period['end'])['status'];
                if (! in_array($coverage[$span], [WhatsAppUsageLedger::COVERAGE_PERIOD_IN_PROGRESS, WhatsAppUsageLedger::COVERAGE_COMPLETE], true)) {
                    $results[$key] = ['status' => 'gap', 'reason' => 'evidence_'.$coverage[$span]];

                    continue;
                }
                $groups[$businessId.'|'.$span]['period'] = $period;
                $groups[$businessId.'|'.$span]['business'] = $businessId;
                $groups[$businessId.'|'.$span]['pairs'][] = [$key, $phone, $owner, $coverage[$span]];
            } catch (Throwable $e) {
                $results[$key] = ['status' => 'gap', 'reason' => 'evaluation_failed'];
                Log::warning('Meta allowance evaluation failed for one number; the others are unaffected.', ['phone_number_id' => mb_substr($phone, 0, 64), 'error' => mb_substr($e->getMessage(), 0, 160)]);
            }
        }

        foreach ($groups as $g) {
            // Normal path: ONE evidence read per restaurant and period, split by number. If that grouped read fails, fall back to one
            // read per number (same read-only accessor, narrowed to the number), so a failure confined to one number's evidence
            // suppresses only that number (a diagnostic) and its siblings are still checked.
            try {
                $tally = $this->tally($this->ledger->deliveredMessages($g['period']['start'], $g['period']['end'], $g['business']));
            } catch (Throwable $e) {
                Log::warning('Meta allowance grouped evidence read failed; retrying per number.', ['business_id' => $g['business'], 'error' => mb_substr($e->getMessage(), 0, 160)]);
                $tally = [];
                foreach ($g['pairs'] as [$key, $phone]) {
                    try {
                        $tally += $this->tally($this->ledger->deliveredMessages($g['period']['start'], $g['period']['end'], $g['business'], $phone));
                    } catch (Throwable $inner) {
                        $results[$key] = ['status' => 'gap', 'reason' => 'evaluation_failed'];
                        Log::warning('Meta allowance evidence read failed for one number; its siblings are unaffected.', ['phone_number_id' => mb_substr($phone, 0, 64), 'error' => mb_substr($inner->getMessage(), 0, 160)]);
                    }
                }
            }
            foreach ($g['pairs'] as [$key, $phone, $owner, $coverageStatus]) {
                if (isset($results[$key])) {
                    continue;   // already a diagnostic (its own evidence read failed)
                }
                $service = $tally[$phone]['service'] ?? 0;
                $unreliable = $tally[$phone]['unreliable'] ?? 0;
                // Messages whose category is conflicting/unknown could be service messages: if they could change which threshold is
                // crossed, the classification is not reliable enough.
                $maybe80 = self::met($service + $unreliable, $allowance, 80) && ! self::met($service, $allowance, 80);
                $maybe100 = $service + $unreliable >= $allowance && $service < $allowance;
                $results[$key] = $unreliable > 0 && ($maybe80 || $maybe100)
                    ? ['status' => 'gap', 'reason' => 'service_classification_unreliable']
                    : ['status' => 'ok', 'owner' => $owner, 'period' => $g['period'], 'coverage' => $coverageStatus, 'service' => $service];
            }
        }

        return $results;
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @return array<string, array{service: int, unreliable: int}> per phone number
     */
    private function tally(array $messages): array
    {
        $tally = [];
        foreach ($messages as $m) {
            $slot = &$tally[$m['phone_number_id']];
            $slot ??= ['service' => 0, 'unreliable' => 0];
            if ($m['category'] === 'service') {
                $slot['service']++;
            } elseif (in_array($m['category'], ['conflicting', 'unknown'], true) || $m['conflicts'] !== []) {
                $slot['unreliable']++;
            }
            unset($slot);
        }

        return $tally;
    }

    private function eligible(Business $business): bool
    {
        return $this->access->isPrepaid($business) && ($business->approval_status ?? 'approved') === 'approved' && (bool) $business->is_active;
    }

    private function connectedNumbers(): int
    {
        return WhatsAppConnection::withoutGlobalScopes()->where('transport', 'meta_cloud')->whereNotNull('meta_phone_number_id')->count();
    }

    /** @return array{0: int, 1: list<string>} the count of connected numbers with no delivered evidence since $since, and a short sample */
    private function silentNumbers(CarbonImmutable $since): array
    {
        $q = WhatsAppConnection::withoutGlobalScopes()->where('transport', 'meta_cloud')->whereNotNull('meta_phone_number_id')
            ->whereNotExists(fn ($e) => $e->select(DB::raw(1))->from('whatsapp_message_billing_events as w')->whereColumn('w.phone_number_id', 'whatsapp_connections.meta_phone_number_id')
                ->whereIn('w.status', ['delivered', 'read'])->where(fn ($t) => $t->where('w.provider_status_at', '>=', $since)->orWhere(fn ($r) => $r->whereNull('w.provider_status_at')->where('w.received_at', '>=', $since))));

        return [(clone $q)->count(), (clone $q)->orderBy('meta_phone_number_id')->limit(self::SAMPLE)->pluck('meta_phone_number_id')->map(fn ($p) => (string) $p)->all()];
    }

    /**
     * One bounded SuperAdmin problem per reason (not per number), clearly marked as a diagnostic and not a Meta charge.
     *
     * @param  array<string, list<string>>  $byReason
     * @param  array{drafts: list<array<string, mixed>>, gaps: array<string, string>, internal: array<string, string>}  $out
     */
    private function aggregate(array $byReason, array &$out): void
    {
        foreach ($byReason as $reason => $subjects) {
            $sample = array_slice($subjects, 0, self::SAMPLE);
            $more = count($subjects) - count($sample);
            $out['gaps']["payg_meta_gap:{$reason}"] = "Meta allowance diagnostics ({$reason}): ".implode(', ', $sample).($more > 0 ? " (+{$more} more)" : '').'. No customer notice is sent for these numbers; this is a billing-evidence gap, not a Meta charge.';
        }
    }

    /** Whether a recorded notice still describes the present (a stale notice is cancelled, never sent late). */
    public function stillRelevant(CommercialNotificationEvent $event, Business $business, CarbonImmutable $now): bool
    {
        if (! (bool) config('services.meta.billing_capture_enabled', false) || ! $this->eligible($business)) {
            return false;
        }
        $facts = $event->facts;
        $phone = (string) ($facts['phone_number_id'] ?? '');
        $percent = (int) ($facts['threshold_percent'] ?? 0);
        $start = isset($facts['period_start']) ? CarbonImmutable::parse($facts['period_start']) : null;
        $end = isset($facts['period_end']) ? CarbonImmutable::parse($facts['period_end']) : null;
        if ($phone === '' || ! in_array($percent, [80, 100], true) || $start === null || $end === null || $now->greaterThanOrEqualTo($end) || $now->lessThan($start)) {
            return false;
        }
        // The allowance the notice quotes must still be the configured one.
        $allowance = $this->ledger->allowancePerNumberMonth();
        if ($allowance < 1 || $allowance !== (int) ($facts['allowance'] ?? 0)) {
            return false;
        }
        // Recompute EVERYTHING from the current evidence: WABA-local period, stable direct ownership, coverage, classification reliability
        // and the delivered SERVICE count. New legitimate usage only raises the count (the notice stays valid); contradictory evidence
        // that lowers it, or makes it unreliable, cancels the notice. Nothing historical is modified.
        $a = $this->analyse([[(string) $business->id, $phone]], $now, $allowance)[(string) $business->id.'|'.$phone] ?? ['status' => 'gap'];

        return $a['status'] === 'ok'
            && $a['owner'] === WhatsAppNumberBillingOwner::OWNER_RESTAURANT_DIRECT
            && $a['period']['start']->equalTo($start) && $a['period']['end']->equalTo($end)
            && self::met($a['service'], $allowance, $percent);
    }
}
