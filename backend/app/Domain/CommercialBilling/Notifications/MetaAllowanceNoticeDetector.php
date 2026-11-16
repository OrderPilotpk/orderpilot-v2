<?php

namespace App\Domain\CommercialBilling\Notifications;

use App\Domain\WhatsApp\Billing\WhatsAppBillingOwnershipService;
use App\Domain\WhatsApp\Billing\WhatsAppUsageLedger;
use App\Models\Business;
use App\Models\CommercialNotificationEvent;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppMessageBillingEvent;
use App\Models\WhatsAppNumberBillingOwner;
use Carbon\CarbonImmutable;
use DateTimeZone;

/**
 * Meta service-message allowance notices at 80 % and 100 % (decision D9). READ ONLY: it reads the signed Meta status evidence
 * through WhatsAppUsageLedger and the effective-dated billing ownership; it never writes billing evidence, never changes capture,
 * wallet or pricing, and never sends or routes a WhatsApp message.
 *
 * Reference (Meta pricing docs, checked when this was written; reconfirm before activation): each business PHONE NUMBER has a free
 * tier of 1,000 delivered service messages per month, and it resets at 12am in the MESSAGING ACCOUNT TIMEZONE. The configured
 * allowance (services.meta.free_service_messages_per_number_month) is a reference, not Meta's invoice.
 *
 * FAIL CLOSED (no customer notice and no invented period) unless ALL of these are proven:
 *  - Meta billing capture is on and the period is covered by retained evidence;
 *  - the number maps to exactly one WABA, and that WABA has an operator-attested IANA timezone
 *    (commercial_notifications.meta.waba_timezones). The repository stores NO WABA timezone, and Meta documents `timezone_id` as an
 *    opaque id (not an IANA name), so no timezone is ever derived from UTC, the restaurant or the server;
 *  - the effective-dated billing owner is `restaurant_direct` for the WHOLE billing period (no change inside it, no other
 *    restaurant ever recorded for the number);
 *  - the service-message classification is reliable (no conflicting/unknown category could change a threshold).
 * `orderpilot`-billed numbers produce SuperAdmin-internal problems only; `unknown` owners and any unresolved evidence produce a
 * SuperAdmin evidence-gap problem only. Current-period usage is always described as incomplete. Wording is PROVISIONAL.
 */
final class MetaAllowanceNoticeDetector
{
    public const A80 = 'payg_meta_allowance_80';

    public const A100 = 'payg_meta_allowance_100';

    public const KINDS = [self::A80, self::A100];

    private const WINDOW_DAYS = 35;

    public function __construct(private readonly WhatsAppUsageLedger $ledger, private readonly WhatsAppBillingOwnershipService $owners) {}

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

    /**
     * @return array{drafts: list<array<string, mixed>>, gaps: array<string, string>, internal: array<string, string>}
     */
    public function detect(CarbonImmutable $now): array
    {
        $out = ['drafts' => [], 'gaps' => [], 'internal' => []];
        if (! (bool) config('services.meta.billing_capture_enabled', false)) {
            return $out;   // capture off: nothing is eligible
        }
        $allowance = $this->ledger->allowancePerNumberMonth();
        if ($allowance < 1) {
            return $out;
        }
        $candidates = WhatsAppMessageBillingEvent::withoutGlobalScopes()->whereIn('status', ['delivered', 'read'])
            ->where(fn ($q) => $q->where('provider_status_at', '>=', $now->subDays(self::WINDOW_DAYS))->orWhere(fn ($r) => $r->whereNull('provider_status_at')->where('received_at', '>=', $now->subDays(self::WINDOW_DAYS))))
            ->distinct()->orderBy('business_id')->orderBy('phone_number_id')->get(['business_id', 'phone_number_id']);

        foreach ($candidates as $c) {
            $this->evaluate((string) $c->business_id, (string) $c->phone_number_id, $now, $allowance, $out);
        }

        return $out;
    }

    /** @param  array{drafts: list<array<string, mixed>>, gaps: array<string, string>, internal: array<string, string>}  $out */
    private function evaluate(string $businessId, string $phone, CarbonImmutable $now, int $allowance, array &$out): void
    {
        $gap = function (string $reason) use (&$out, $businessId, $phone): void {
            $out['gaps']["payg_meta_gap:{$phone}:{$reason}"] = "Meta allowance notice suppressed for WhatsApp number {$phone} of restaurant {$businessId}: {$reason}.";
        };

        $wabas = WhatsAppConnection::withoutGlobalScopes()->where('business_id', $businessId)
            ->where(fn ($q) => $q->where('meta_phone_number_id', $phone)->orWhere('phone_number_id', $phone))->pluck('meta_waba_id')->filter()->unique()->values();
        if ($wabas->count() !== 1) {
            $gap($wabas->isEmpty() ? 'waba_unresolved' : 'waba_ambiguous');

            return;
        }
        $period = $this->period((string) $wabas[0], $now);
        if ($period === null) {
            $gap('waba_timezone_unresolved');

            return;
        }
        [$start, $end] = [$period['start'], $period['end']];

        $history = $this->owners->history($phone);
        if ($history->contains(fn (WhatsAppNumberBillingOwner $r) => (string) $r->business_id !== $businessId)) {
            $gap('owner_attribution_ambiguous');

            return;
        }
        if ($history->contains(fn (WhatsAppNumberBillingOwner $r) => $r->effective_from->greaterThan($start) && $r->effective_from->lessThanOrEqualTo($now))) {
            $gap('owner_changed_in_period');

            return;
        }
        $owner = $this->owners->resolver([$phone])($phone, $start);
        if ($owner === WhatsAppNumberBillingOwner::OWNER_UNKNOWN) {
            $gap('billing_owner_unknown');

            return;
        }
        $coverage = $this->ledger->coverage($start, $end);
        if (! in_array($coverage['status'], [WhatsAppUsageLedger::COVERAGE_PERIOD_IN_PROGRESS, WhatsAppUsageLedger::COVERAGE_COMPLETE], true)) {
            $gap('evidence_'.$coverage['status']);

            return;
        }

        $service = 0;
        $unreliable = 0;
        foreach ($this->ledger->deliveredMessages($start, $end, $businessId) as $m) {
            if ($m['phone_number_id'] !== $phone) {
                continue;
            }
            if ($m['category'] === 'service') {
                $service++;
            } elseif (in_array($m['category'], ['conflicting', 'unknown'], true) || $m['conflicts'] !== []) {
                $unreliable++;
            }
        }
        $at80 = fn (int $n) => $n * 100 >= $allowance * 80;
        // Messages whose category is conflicting/unknown could be service messages: if they could change which threshold is crossed,
        // the classification is not reliable enough for a customer notice.
        $maybe80 = $at80($service + $unreliable) && ! $at80($service);
        $maybe100 = $service + $unreliable >= $allowance && $service < $allowance;
        if ($unreliable > 0 && ($maybe80 || $maybe100)) {
            $gap('service_classification_unreliable');

            return;
        }

        $crossed = array_filter([80 => $at80($service), 100 => $service >= $allowance]);
        if ($crossed === []) {
            return;
        }
        $label = "{$phone}|".$start->getTimestamp();
        if ($owner !== WhatsAppNumberBillingOwner::OWNER_RESTAURANT_DIRECT) {
            // orderpilot-billed: SuperAdmin-internal only, one problem per number, period and threshold.
            foreach (array_keys($crossed) as $percent) {
                $out['internal']["payg_meta_internal:{$phone}:{$start->getTimestamp()}:{$percent}"] = "OrderPilot-billed WhatsApp number {$phone} (restaurant {$businessId}) has {$service} delivered service messages in the current Meta billing month (reference {$percent}% of {$allowance}). Evidence is incomplete until the month ends; Meta's own billing is authoritative.";
            }

            return;
        }

        $facts = [
            'phone_number_id' => $phone, 'billing_owner' => $owner, 'period_start' => $start->toIso8601String(), 'period_end' => $end->toIso8601String(),
            'waba_timezone' => $period['timezone'], 'timezone' => $period['timezone'], 'allowance' => $allowance, 'observed_service_messages' => $service,
            'incomplete' => $coverage['status'] !== WhatsAppUsageLedger::COVERAGE_COMPLETE,
        ];
        $existing100 = isset($crossed[100]);
        foreach (array_keys($crossed) as $percent) {
            $kind = $percent === 100 ? self::A100 : self::A80;
            $draftFacts = $facts + ['threshold_percent' => $percent];
            // Both thresholds first seen together: one combined notification, as for the wallet thresholds.
            if ($percent === 80 && $existing100 && ! CommercialNotificationEvent::query()->where(['business_id' => $businessId, 'kind' => self::A80, 'dedupe_key' => $label])->exists()) {
                $draftFacts['combined_into'] = self::A100;
            }
            $out['drafts'][] = ['business_id' => $businessId, 'kind' => $kind, 'dedupe_key' => $label, 'facts' => $draftFacts, 'occurred_at' => $now];
        }
    }

    /** Whether a recorded notice still describes the present (a stale notice is cancelled, never sent late). */
    public function stillRelevant(CommercialNotificationEvent $event, Business $business, CarbonImmutable $now): bool
    {
        if (! (bool) config('services.meta.billing_capture_enabled', false)) {
            return false;
        }
        $facts = $event->facts;
        $phone = (string) ($facts['phone_number_id'] ?? '');
        $start = isset($facts['period_start']) ? CarbonImmutable::parse($facts['period_start']) : null;
        $end = isset($facts['period_end']) ? CarbonImmutable::parse($facts['period_end']) : null;
        if ($phone === '' || $start === null || $end === null || $now->greaterThanOrEqualTo($end) || $now->lessThan($start)) {
            return false;
        }
        $wabas = WhatsAppConnection::withoutGlobalScopes()->where('business_id', $business->id)
            ->where(fn ($q) => $q->where('meta_phone_number_id', $phone)->orWhere('phone_number_id', $phone))->pluck('meta_waba_id')->filter()->unique()->values();
        $period = $wabas->count() === 1 ? $this->period((string) $wabas[0], $now) : null;
        if ($period === null || ! $period['start']->equalTo($start) || ! $period['end']->equalTo($end)) {
            return false;   // the timezone proof or the billing month changed
        }
        $history = $this->owners->history($phone);

        return ! $history->contains(fn (WhatsAppNumberBillingOwner $r) => (string) $r->business_id !== (string) $business->id)
            && ! $history->contains(fn (WhatsAppNumberBillingOwner $r) => $r->effective_from->greaterThan($start) && $r->effective_from->lessThanOrEqualTo($now))
            && $this->owners->resolver([$phone])($phone, $now) === WhatsAppNumberBillingOwner::OWNER_RESTAURANT_DIRECT;
    }
}
