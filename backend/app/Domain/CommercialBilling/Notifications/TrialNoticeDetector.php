<?php

namespace App\Domain\CommercialBilling\Notifications;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use Carbon\CarbonImmutable;

/**
 * Trial D-4 / D-2 / ended notices (QA T35) for PAYG restaurants. READ ONLY: it reads `trial_ends_at` (an exact instant fixed at
 * approval + 14 days) and, for the funded / needs-top-up facts, the wallet summary and the admission floor. It never writes.
 *
 * Instant-based (not local-calendar-day) per the plan's recommendation, which is still awaiting approval (D5): D-4 fires from
 * ends-96h until ends-48h, D-2 from ends-48h until the end, "ended" from the end for a bounded relevance window. A notice whose
 * window has passed is NEVER produced late (a D-4 after D-2 became due is skipped). One event per (restaurant, kind, trial end):
 * the dedupe key is the trial end, so any number of scheduler runs yield exactly one logical notice of each kind.
 */
final class TrialNoticeDetector
{
    public const D4 = 'payg_trial_d4';

    public const D2 = 'payg_trial_d2';

    public const ENDED = 'payg_trial_ended';

    public const KINDS = [self::D4, self::D2, self::ENDED];

    public function __construct(private readonly BusinessAccessPolicy $access, private readonly WalletService $wallet) {}

    /** The kind that applies at $now, or null. Pure: used by the detector and by the sender's relevance check. */
    public static function kindAt(CarbonImmutable $endsAt, CarbonImmutable $now): ?string
    {
        $cfg = (array) config('commercial_notifications.trial');
        $d4 = $endsAt->subHours((int) $cfg['d4_hours']);
        $d2 = $endsAt->subHours((int) $cfg['d2_hours']);

        return match (true) {
            $now->lessThan($d4) => null,
            $now->lessThan($d2) => self::D4,
            $now->lessThan($endsAt) => self::D2,
            $now->lessThan($endsAt->addHours((int) $cfg['ended_relevant_hours'])) => self::ENDED,
            default => null,
        };
    }

    /** Whether an event of $kind for this trial end is still relevant at $now (never send a stale notice). */
    public static function stillRelevant(string $kind, CarbonImmutable $endsAt, CarbonImmutable $now): bool
    {
        return self::kindAt($endsAt, $now) === $kind;
    }

    /** @return array{business_id: string, kind: string, dedupe_key: string, facts: array<string, mixed>, occurred_at: CarbonImmutable}|null */
    public function detect(Business $business, CarbonImmutable $now): ?array
    {
        // Never for legacy weekly, pending/rejected, suspended restaurants or a restaurant without a recorded trial.
        if (! $this->access->isPrepaid($business) || ($business->approval_status ?? 'approved') !== 'approved' || ! $business->is_active
            || $business->trial_started_at === null || $business->trial_ends_at === null) {
            return null;
        }
        $endsAt = CarbonImmutable::instance($business->trial_ends_at);
        $kind = self::kindAt($endsAt, $now);
        if ($kind === null) {
            return null;
        }

        $cfg = (array) config('commercial_notifications.trial');
        $summary = $this->wallet->summary((string) $business->id);
        $floor = $this->access->admissionFloorMinor($business);
        $occurred = match ($kind) {
            self::D4 => $endsAt->subHours((int) $cfg['d4_hours']),
            self::D2 => $endsAt->subHours((int) $cfg['d2_hours']),
            default => $endsAt,
        };

        return [
            'business_id' => (string) $business->id, 'kind' => $kind, 'dedupe_key' => (string) $endsAt->getTimestamp(), 'occurred_at' => $occurred,
            'facts' => [
                'trial_ends_at' => $endsAt->toIso8601String(), 'timezone' => $business->timezone ?: 'Asia/Karachi',
                // Facts for the funded / needs-top-up wording variants (amounts are integer paisa; wording is not approved yet).
                'available_minor' => (int) $summary['available_minor'], 'admission_floor_minor' => $floor,
                'needs_top_up' => $floor === null ? null : ((int) $summary['available_minor'] < $floor),
            ],
        ];
    }
}
