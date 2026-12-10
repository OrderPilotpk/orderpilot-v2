<?php

namespace App\Domain\CommercialBilling\Subscriptions\Notifications;

use App\Domain\CommercialBilling\Notifications\RecipientSnapshotBuilder;
use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent;
use App\Models\CommercialNotificationDelivery as Delivery;
use App\Models\CommercialNotificationEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Records a monthly lifecycle event into the existing `commercial_notification_events` outbox, with one delivery row per recipient.
 * Nothing here sends anything and no delivery row is ever due (`next_attempt_at` stays null; the events are stored in the `observe`
 * generation mode, which the PAYG dispatcher never picks). Idempotent: the unique (business, kind, dedupe_key) index lets one event
 * win, a re-delivered lifecycle event changes nothing. A notice whose fact is already untrue when it is recorded gets suppressed
 * deliveries with the reason. Reads the financial rows; never writes them.
 */
class SubscriptionNoticeRecorder
{
    /** Keys that may never be copied into an outbox row, whatever a producer passes. */
    private const FORBIDDEN_FACT_WORDS = ['proof', 'path', 'secret', 'token', 'password', 'sha', 'disk', 'reference'];

    public function record(SubscriptionLifecycleEvent $lifecycle): ?CommercialNotificationEvent
    {
        if (SubscriptionNoticeMode::isOff()) {
            return null;
        }
        $now = CarbonImmutable::now();
        $reason = SubscriptionNoticeStaleness::reason($lifecycle->kind, $lifecycle->businessId, $lifecycle->subscriptionId, $lifecycle->entityId, $lifecycle->facts, $now);
        if (in_array($reason, ['tenant_mismatch', 'subscription_missing', 'unknown_kind'], true)) {
            Log::warning('subscription notice not recorded', ['reason' => $reason, 'kind' => $lifecycle->kind, 'business_id' => $lifecycle->businessId, 'dedupe_key' => $lifecycle->dedupeKey]);

            return null;
        }

        return DB::transaction(function () use ($lifecycle, $reason): CommercialNotificationEvent {
            $key = ['business_id' => $lifecycle->businessId, 'kind' => $lifecycle->kind, 'dedupe_key' => $lifecycle->dedupeKey];
            $event = CommercialNotificationEvent::query()->where($key)->first();
            if ($event === null) {
                $facts = self::cleanFacts($lifecycle->facts) + [
                    'subscription_id' => $lifecycle->subscriptionId, 'entity_id' => $lifecycle->entityId,
                    'audience' => SubscriptionNoticeAudience::forKind($lifecycle->kind), 'notices_mode' => SubscriptionNoticeMode::current(),
                    'recipient_snapshot' => SubscriptionNoticeAudience::snapshot($lifecycle->businessId, $lifecycle->kind),
                ];
                RecipientSnapshotBuilder::validated($facts['recipient_snapshot']);
                DB::table('commercial_notification_events')->insertOrIgnore($key + [
                    'id' => (string) Str::uuid(), 'facts' => json_encode($facts, JSON_THROW_ON_ERROR), 'generation_mode' => SubscriptionNoticeMode::generationMode(),
                    'occurred_at' => $lifecycle->occurredAt->utc()->toDateTimeString(), 'created_at' => now()->utc()->toDateTimeString(),
                ]);
                $event = CommercialNotificationEvent::query()->where($key)->firstOrFail();
            }
            $this->createDeliveries($event, $reason);

            return $event;
        });
    }

    /**
     * Re-checks the fact and, when it is no longer true, suppresses the still-pending deliveries with the reason.
     *
     * @return string|null the stale reason, null while the notice still applies
     */
    public function reevaluate(CommercialNotificationEvent $event, ?CarbonImmutable $now = null): ?string
    {
        $reason = SubscriptionNoticeStaleness::reason($event->kind, (string) $event->business_id, (string) ($event->facts['subscription_id'] ?? ''), (string) ($event->facts['entity_id'] ?? ''), (array) $event->facts, $now);
        if ($reason !== null) {
            DB::table('commercial_notification_deliveries')->where('event_id', $event->id)->where('status', Delivery::PENDING)
                ->update(['status' => Delivery::SUPPRESSED, 'suppression_reason' => $reason, 'next_attempt_at' => null, 'updated_at' => now()->utc()->toDateTimeString()]);
        }

        return $reason;
    }

    /** Re-evaluates a bounded batch of events that still have pending deliveries. @return int events found stale */
    public function reevaluatePending(int $limit = 200): int
    {
        $ids = DB::table('commercial_notification_deliveries')->where('status', Delivery::PENDING)->distinct()->limit($limit)->pluck('event_id');
        $stale = 0;
        foreach (CommercialNotificationEvent::query()->whereIn('id', $ids)->whereIn('kind', NoticeCopyRegistry::kinds())->get() as $event) {
            $stale += $this->reevaluate($event) !== null ? 1 : 0;
        }

        return $stale;
    }

    private function createDeliveries(CommercialNotificationEvent $event, ?string $staleReason): void
    {
        $now = now()->utc()->toDateTimeString();
        foreach (RecipientSnapshotBuilder::validated($event->facts['recipient_snapshot'] ?? null) as $r) {
            $suppressed = $r['initial_status'] === 'suppressed' || $staleReason !== null;
            DB::table('commercial_notification_deliveries')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'event_id' => $event->id, 'channel' => $r['channel'], 'recipient_key' => $r['recipient_key'],
                'recipient_user_id' => $r['user_id'] ?? null, 'status' => $suppressed ? Delivery::SUPPRESSED : Delivery::PENDING, 'attempts' => 0,
                'next_attempt_at' => null, 'sent_at' => null, 'suppression_reason' => $suppressed ? ($r['reason'] ?? $staleReason) : null,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /** Scalars only, ids and amounts: nothing that could carry a proof location or a secret. @return array<string, scalar|null> */
    public static function cleanFacts(array $facts): array
    {
        $clean = [];
        foreach ($facts as $name => $value) {
            $lower = strtolower((string) $name);
            foreach (self::FORBIDDEN_FACT_WORDS as $word) {
                if (str_contains($lower, $word)) {
                    continue 2;
                }
            }
            if (is_scalar($value) || $value === null) {
                $clean[(string) $name] = $value;
            }
        }

        return $clean;
    }
}
