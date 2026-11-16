<?php

namespace App\Domain\CommercialBilling\Notifications;

use App\Domain\CommercialBilling\Access\CommercialAccessDecision;
use App\Domain\CommercialBilling\Access\CommercialAccessLifecycle;
use App\Domain\CommercialBilling\Access\CommercialAccessPolicySettings;
use App\Models\Business;
use App\Models\BusinessCommercialAccessState;
use App\Models\CommercialNotificationEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Access lifecycle notices (QA T36): healthy -> grace, grace -> paused, grace/paused -> healthy. READ ONLY: the immutable
 * `business_commercial_access_transitions` rows are the only source, one event per transition (dedupe key = transition id); it
 * never writes a transition or an access state and never changes who may order.
 *
 * The facts are copied from the transition as recorded: the ACTUAL configured grace end and length (never invented), the policy mode
 * it was recorded under and, for ENFORCE only, which public channels the configured policy closes in that state. A transition
 * recorded while only OBSERVING never claims a restriction. Lifecycle OFF: nothing is detected and every pending notice is stale.
 *
 * Relevance is judged at send time against the live derived state (stale = cancelled, never sent late): a grace notice after the
 * pause or a recovery, a paused notice after a recovery, a recovery notice when the restaurant was suspended, a notice whose policy
 * mode no longer matches the effective mode. Wording is PROVISIONAL (D6 unapproved); the optional grace-ending-soon reminder (D7)
 * is NOT implemented.
 */
final class AccessNoticeDetector
{
    public const GRACE = 'payg_access_grace';

    public const PAUSED = 'payg_access_paused';

    public const RECOVERED = 'payg_access_recovered';

    public const KINDS = [self::GRACE, self::PAUSED, self::RECOVERED];

    private const KIND_BY_STATE = [
        CommercialAccessDecision::STATE_GRACE => self::GRACE,
        CommercialAccessDecision::STATE_PAUSED => self::PAUSED,
        CommercialAccessDecision::STATE_HEALTHY => self::RECOVERED,
    ];

    public function __construct(private readonly CommercialAccessPolicySettings $settings, private readonly CommercialAccessLifecycle $lifecycle) {}

    public static function enabled(): bool
    {
        return (bool) config('commercial_notifications.access.enabled');
    }

    /**
     * Drafts for transitions recorded within the lookback that have no event yet (exactly one per transition id).
     *
     * @return list<array{business_id: string, kind: string, dedupe_key: string, facts: array<string, mixed>, occurred_at: CarbonImmutable}>
     */
    public function detect(CarbonImmutable $now, int $limit = 200): array
    {
        if (! $this->settings->tracking()) {
            return [];   // lifecycle OFF: no access notifications
        }
        $since = $now->subHours((int) config('commercial_notifications.access.lookback_hours'));
        $rows = DB::table('business_commercial_access_transitions as t')->join('businesses as b', 'b.id', '=', 't.business_id')
            ->where('t.occurred_at', '>=', $since)->whereIn('t.to_state', array_keys(self::KIND_BY_STATE))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('commercial_notification_events as e')->whereColumn('e.business_id', 't.business_id')
                ->whereIn('e.kind', self::KINDS)->whereRaw('e.dedupe_key = cast(t.id as varchar(64))'))
            ->orderBy('t.occurred_at')->orderBy('t.sequence')->limit($limit)
            ->get(['t.*', 'b.timezone as business_timezone']);

        $drafts = [];
        foreach ($rows as $t) {
            // A recovery is only a recovery from grace/paused; any other healthy row is not noticed.
            if ($t->to_state === CommercialAccessDecision::STATE_HEALTHY && ! in_array($t->from_state, [CommercialAccessDecision::STATE_GRACE, CommercialAccessDecision::STATE_PAUSED], true)) {
                continue;
            }
            $drafts[] = [
                'business_id' => (string) $t->business_id, 'kind' => self::KIND_BY_STATE[$t->to_state], 'dedupe_key' => (string) $t->id,
                'occurred_at' => CarbonImmutable::parse($t->occurred_at, 'UTC'),
                'facts' => [
                    'transition_id' => (string) $t->id, 'sequence' => (int) $t->sequence, 'from_state' => $t->from_state, 'to_state' => $t->to_state,
                    'reason_code' => $t->reason_code, 'policy_mode' => $t->policy_mode, 'timezone' => $t->business_timezone ?: 'Asia/Karachi',
                    // The ACTUAL recorded grace; null when none was configured (never invented).
                    'grace_ends_at' => $t->grace_ends_at ? CarbonImmutable::parse($t->grace_ends_at, 'UTC')->toIso8601String() : null,
                    'grace_hours' => $t->grace_hours === null ? null : (int) $t->grace_hours,
                    'available_minor' => $t->available_minor === null ? null : (int) $t->available_minor,
                    'admission_floor_minor' => $t->admission_floor_minor === null ? null : (int) $t->admission_floor_minor,
                    // Only an ENFORCED policy closes anything: the channels the configured policy closes in that state.
                    'closed_channels' => $t->policy_mode === CommercialAccessPolicySettings::MODE_ENFORCE ? $this->closedChannels($t->to_state) : null,
                ],
            ];
        }

        return $drafts;
    }

    /** @return list<string> */
    private function closedChannels(string $state): array
    {
        if ($state === CommercialAccessDecision::STATE_HEALTHY) {
            return [];
        }

        return array_values(array_filter(CommercialAccessPolicySettings::CHANNELS, fn (string $c) => ! $this->settings->channelOpen($state, $c)));
    }

    /** Whether a recorded access notice still describes the present (a stale notice is cancelled, never sent late). */
    public function stillRelevant(CommercialNotificationEvent $event, Business $business): bool
    {
        if (! $this->settings->tracking() || ! (bool) $business->is_active || ($business->approval_status ?? 'approved') !== 'approved') {
            return false;
        }
        $sequence = (int) ($event->facts['sequence'] ?? 0);
        $stored = BusinessCommercialAccessState::query()->find($business->id);
        // Still the latest recorded transition, and the live derived state (which turns to paused at the exact second the grace
        // ends even before a job runs) is still the one the notice describes, under the same effective policy mode.
        if ($stored === null || (int) $stored->sequence !== $sequence || ! DB::table('business_commercial_access_transitions')->where('id', (string) $event->dedupe_key)->where('business_id', $business->id)->exists()) {
            return false;
        }
        $decision = $this->lifecycle->decide($business);

        return $decision->state === ($event->facts['to_state'] ?? null) && $decision->mode === ($event->facts['policy_mode'] ?? null);
    }
}
