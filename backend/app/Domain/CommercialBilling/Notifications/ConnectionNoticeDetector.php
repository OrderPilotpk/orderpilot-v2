<?php

namespace App\Domain\CommercialBilling\Notifications;

use App\Models\Business;
use App\Models\CommercialNotificationEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * WhatsApp connection notice: tells the restaurant's verified owners when a connection that used to work has been disconnected for a
 * while, because until it is reconnected OrderPilot cannot receive or answer customer messages on WhatsApp. EMAIL ONLY (the dashboard
 * notices panel never lists it). READ ONLY: it reads `whatsapp_connections` and never changes a connection, an order or a wallet.
 *
 * One event per disconnect episode: the dedupe key is the connection id plus the recorded `disconnected_at`, so the same episode is
 * noticed once however often the scheduler runs, and a later disconnect is a new episode. A connection that never connected is not
 * noticed, and a short drop is not noticed (it must stay disconnected for `min_minutes`). The data cannot tell a deliberate
 * disconnect by the owner from a lost connection, so the wording says so. Relevance is checked again at send time: if the connection
 * came back, or the episode is no longer the latest one, the notice is cancelled and never sent late.
 */
final class ConnectionNoticeDetector
{
    public const DISCONNECTED = 'whatsapp_disconnected';

    public const KINDS = [self::DISCONNECTED];

    public static function enabled(): bool
    {
        return (bool) config('commercial_notifications.connection.enabled');
    }

    /**
     * @return list<array{business_id: string, kind: string, dedupe_key: string, facts: array<string, mixed>, occurred_at: CarbonImmutable}>
     */
    public function detect(CarbonImmutable $now, int $limit = 200): array
    {
        $cfg = (array) config('commercial_notifications.connection');
        $oldest = $now->subHours((int) $cfg['lookback_hours']);
        $settled = $now->subMinutes((int) $cfg['min_minutes']);

        $rows = DB::table('whatsapp_connections as c')->join('businesses as b', 'b.id', '=', 'c.business_id')
            ->where('c.status', 'disconnected')
            ->whereNotNull('c.disconnected_at')
            ->whereBetween('c.disconnected_at', [$oldest->utc()->toDateTimeString(), $settled->utc()->toDateTimeString()])
            // It must have worked before, and the disconnect must be after the last time it worked.
            ->where(fn ($q) => $q->whereNotNull('c.last_connected_at')->orWhereNotNull('c.connected_at'))
            ->where(fn ($q) => $q->whereNull('c.last_connected_at')->orWhereColumn('c.disconnected_at', '>', 'c.last_connected_at'))
            ->where('b.approval_status', 'approved')->where('b.is_active', true)
            ->orderBy('c.disconnected_at')->limit($limit)
            ->get(['c.id', 'c.business_id', 'c.transport', 'c.disconnected_at', 'b.timezone as business_timezone']);

        $drafts = [];
        foreach ($rows as $c) {
            $at = CarbonImmutable::parse($c->disconnected_at, 'UTC');
            $drafts[] = [
                'business_id' => (string) $c->business_id, 'kind' => self::DISCONNECTED, 'dedupe_key' => $c->id.':'.$at->getTimestamp(),
                'occurred_at' => $at,
                'facts' => [
                    'connection_id' => (string) $c->id, 'transport' => (string) $c->transport,
                    'disconnected_at' => $at->toIso8601String(), 'timezone' => $c->business_timezone ?: 'Asia/Karachi',
                ],
            ];
        }

        return $drafts;
    }

    /** Whether the recorded disconnect is still the connection's current state (stale = cancelled, never sent late). */
    public function stillRelevant(CommercialNotificationEvent $event, Business $business): bool
    {
        if (! (bool) $business->is_active || ($business->approval_status ?? 'approved') !== 'approved') {
            return false;
        }
        $recorded = isset($event->facts['disconnected_at']) ? CarbonImmutable::parse($event->facts['disconnected_at'])->getTimestamp() : null;
        $row = DB::table('whatsapp_connections')->where('id', (string) ($event->facts['connection_id'] ?? ''))->where('business_id', $business->id)->first();
        if ($recorded === null || $row === null || $row->status !== 'disconnected' || $row->disconnected_at === null) {
            return false;
        }

        return CarbonImmutable::parse($row->disconnected_at, 'UTC')->getTimestamp() === $recorded;
    }
}
