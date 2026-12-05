<?php

namespace App\Domain\CommercialBilling\Notifications;

use App\Models\CommercialNotificationEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Records a notification event and its initial deliveries in ONE short transaction (plan section 3.2.2). No external call is made
 * inside it. An existing event is never re-resolved: its saved recipient snapshot is the only recipient source (section 3.2.3).
 * Idempotent and safe under concurrent recorders: the unique (business, kind, dedupe_key) index lets exactly one snapshot win.
 */
class PaygNotificationRecorder
{
    public function __construct(private readonly RecipientSnapshotBuilder $snapshots) {}

    /**
     * @param  array{business_id: string, kind: string, dedupe_key: string, facts: array<string, mixed>, occurred_at: CarbonInterface}  $draft
     */
    public function record(array $draft): ?CommercialNotificationEvent
    {
        $mode = NotificationMode::current();
        if ($mode === 'off') {
            return null;
        }

        return DB::transaction(function () use ($draft, $mode): CommercialNotificationEvent {
            $key = ['business_id' => $draft['business_id'], 'kind' => $draft['kind'], 'dedupe_key' => $draft['dedupe_key']];
            $event = CommercialNotificationEvent::query()->where($key)->first();

            if ($event === null) {
                $facts = $draft['facts'] + ['recipient_snapshot' => $this->snapshots->build($draft['business_id'], $draft['kind'])];
                RecipientSnapshotBuilder::validated($facts['recipient_snapshot']);   // reject duplicates before anything is stored
                DB::table('commercial_notification_events')->insertOrIgnore($key + [
                    'id' => (string) Str::uuid(), 'facts' => json_encode($facts, JSON_THROW_ON_ERROR), 'generation_mode' => $mode,
                    'occurred_at' => $draft['occurred_at']->utc()->toDateTimeString(), 'created_at' => now()->utc()->toDateTimeString(),
                ]);
                // Re-read: if another recorder won the insert, ITS snapshot is the one that exists.
                $event = CommercialNotificationEvent::query()->where($key)->firstOrFail();
            }

            $this->createDeliveries($event);

            return $event;
        });
    }

    /** Creates the missing delivery rows of an `on` event from its SAVED snapshot only (also the completeness repair). Returns rows created. */
    public function createDeliveries(CommercialNotificationEvent $event): int
    {
        // An event recorded while only observing never gets deliveries, now or later (plan section 3.7).
        if ($event->generation_mode !== CommercialNotificationEvent::MODE_ON) {
            return 0;
        }
        $now = now()->utc()->toDateTimeString();
        $created = 0;
        // A logical event folded into a combined notification (D12) is recorded but delivers nothing on its own.
        $combined = ($event->facts['combined_into'] ?? null) !== null;
        foreach (RecipientSnapshotBuilder::validated($event->facts['recipient_snapshot'] ?? null) as $r) {
            $initial = $r['initial_status'];
            $reason = $r['reason'] ?? null;
            if ($combined && $initial === 'pending') {
                [$initial, $reason] = ['suppressed', 'combined_notification'];
            }
            $created += DB::table('commercial_notification_deliveries')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'event_id' => $event->id, 'channel' => $r['channel'], 'recipient_key' => $r['recipient_key'],
                'recipient_user_id' => $r['user_id'] ?? null, 'status' => $initial, 'attempts' => 0,
                'next_attempt_at' => $initial === 'pending' ? $now : null, 'sent_at' => $initial === 'sent' ? $now : null,
                'suppression_reason' => $reason, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return $created;
    }
}
