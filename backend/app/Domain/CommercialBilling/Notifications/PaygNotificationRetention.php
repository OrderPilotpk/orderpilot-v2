<?php

namespace App\Domain\CommercialBilling\Notifications;

use App\Models\CommercialNotificationDelivery as Delivery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Retention POLICY for notification events and deliveries (decision D14: 400 days). This class only REPORTS what the policy would
 * make eligible: it contains no delete, and nothing calls a purge. A real purge needs an explicit, separate authorization (see
 * docs/billing/B2_NOTIFICATION_RETENTION.md) and its own reviewed change.
 *
 * Audit correctness the future purge must keep: an event is eligible only as a WHOLE with all its deliveries, only when it is older
 * than the retention window, and never while any of its deliveries is still `pending` or `sending`.
 */
final class PaygNotificationRetention
{
    public static function days(): int
    {
        return max(1, (int) config('commercial_notifications.retention_days'));
    }

    public function cutoff(?CarbonImmutable $now = null): CarbonImmutable
    {
        return ($now ?? CarbonImmutable::now())->subDays(self::days());
    }

    /** @return array{retention_days: int, cutoff: string, eligible_events: int, eligible_deliveries: int, blocked_by_active_delivery: int} */
    public function report(?CarbonImmutable $now = null): array
    {
        $cutoff = $this->cutoff($now);
        $old = DB::table('commercial_notification_events')->where('created_at', '<', $cutoff);
        $active = fn ($q) => $q->select(DB::raw(1))->from('commercial_notification_deliveries as d')->whereColumn('d.event_id', 'commercial_notification_events.id')
            ->whereIn('d.status', [Delivery::PENDING, Delivery::SENDING]);
        $eligible = (clone $old)->whereNotExists($active);

        return [
            'retention_days' => self::days(), 'cutoff' => $cutoff->toIso8601String(),
            'eligible_events' => (clone $eligible)->count(),
            'eligible_deliveries' => DB::table('commercial_notification_deliveries')->whereIn('event_id', (clone $eligible)->select('id'))->count(),
            'blocked_by_active_delivery' => (clone $old)->whereExists($active)->count(),
        ];
    }
}
