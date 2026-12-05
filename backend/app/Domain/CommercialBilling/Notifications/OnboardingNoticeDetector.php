<?php

namespace App\Domain\CommercialBilling\Notifications;

use App\Models\Business;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Onboarding e-mails: welcome at approval, then +24 h, +3 days and +7 days. Every one has the same job: bring the restaurant closer to its
 * FIRST ORDER. They are optional (a person can unsubscribe) and are never produced for a restaurant that already has an order.
 * Read only. One event per (restaurant, kind, approval instant), so a re-run or a re-approval can never repeat the ladder.
 * A mail is produced from its due time until `grace_hours` later and is cancelled, never sent late, after that (see stillRelevant).
 */
final class OnboardingNoticeDetector
{
    public const WELCOME = 'onboarding_welcome';

    public const NEXT_STEP = 'onboarding_next_step';

    public const SHARE_LINK = 'onboarding_share_link';

    public const CHECKIN = 'onboarding_checkin';

    public const KINDS = [self::WELCOME, self::NEXT_STEP, self::SHARE_LINK, self::CHECKIN];

    /** Hours after approval at which each kind is due. */
    public const DUE_HOURS = [self::WELCOME => 0, self::NEXT_STEP => 24, self::SHARE_LINK => 72, self::CHECKIN => 168];

    public static function enabled(): bool
    {
        return (bool) config('commercial_notifications.onboarding.enabled');
    }

    /** The first approval instant that may get the ladder (null = no limit). */
    public static function startAt(): ?CarbonImmutable
    {
        $v = config('commercial_notifications.onboarding.start_at');

        return $v ? CarbonImmutable::parse((string) $v) : null;
    }

    /**
     * What the restaurant has done so far.
     *
     * @return array{menu: bool, whatsapp: bool, order: bool}
     */
    public static function progress(string $businessId): array
    {
        return [
            'menu' => MenuItem::withoutGlobalScopes()->where('business_id', $businessId)->where('is_available', true)->exists(),
            // "Connected at least once": a later disconnect is the separate connection notice and never asks to connect again.
            'whatsapp' => DB::table('whatsapp_connections')->where('business_id', $businessId)
                ->where(fn ($q) => $q->whereNotNull('connected_at')->orWhereNotNull('last_connected_at'))->exists(),
            'order' => RestaurantOrder::withoutGlobalScopes()->where('business_id', $businessId)->where('status', '!=', 'cancelled')->where('is_test', false)->exists(),
        ];
    }

    /** The first step still open, in the order menu, WhatsApp; null when both are done. */
    public static function firstOpenStep(array $progress): ?string
    {
        return ! $progress['menu'] ? 'menu' : (! $progress['whatsapp'] ? 'whatsapp' : null);
    }

    /** Whether a mail of $kind still makes sense for this progress. */
    public static function applies(string $kind, array $progress, ?string $step = null): bool
    {
        if ($progress['order']) {
            return false;
        }

        return match ($kind) {
            self::NEXT_STEP => self::firstOpenStep($progress) !== null && ($step === null || self::firstOpenStep($progress) === $step),
            default => true,
        };
    }

    /** True inside the allowed sending hours of the restaurant's time zone. */
    public static function insideSendWindow(CarbonImmutable $now, string $timezone): bool
    {
        $hour = (int) $now->setTimezone($timezone ?: 'Asia/Karachi')->format('G');

        return $hour >= (int) config('commercial_notifications.onboarding.window_start_hour') && $hour < (int) config('commercial_notifications.onboarding.window_end_hour');
    }

    /**
     * @return list<array{business_id: string, kind: string, dedupe_key: string, facts: array<string, mixed>, occurred_at: CarbonImmutable}>
     */
    public function detect(CarbonImmutable $now, int $limit = 500): array
    {
        $grace = (int) config('commercial_notifications.onboarding.grace_hours');
        $oldest = $now->subHours(max(self::DUE_HOURS) + $grace);
        $startAt = self::startAt();
        if ($startAt !== null && $startAt->greaterThan($oldest)) {
            $oldest = $startAt;
        }

        $drafts = [];
        Business::withoutGlobalScopes()->where('approval_status', 'approved')->where('is_active', true)
            ->whereNotNull('trial_started_at')->where('trial_started_at', '>=', $oldest)->where('trial_started_at', '<=', $now)
            ->orderBy('trial_started_at')->limit($limit)->get()
            ->each(function (Business $business) use (&$drafts, $now, $grace): void {
                $approved = CarbonImmutable::instance($business->trial_started_at);
                $progress = self::progress((string) $business->id);
                foreach (self::DUE_HOURS as $kind => $hours) {
                    $due = $approved->addHours($hours);
                    if ($now->lessThan($due) || $now->greaterThan($due->addHours($grace)) || ! self::applies($kind, $progress)) {
                        continue;
                    }
                    $drafts[] = [
                        'business_id' => (string) $business->id, 'kind' => $kind, 'dedupe_key' => (string) $approved->getTimestamp(), 'occurred_at' => $due,
                        'facts' => [
                            'approved_at' => $approved->toIso8601String(), 'due_at' => $due->toIso8601String(),
                            'expires_at' => $due->addHours($grace)->toIso8601String(), 'timezone' => $business->timezone ?: 'Asia/Karachi',
                            'menu_done' => $progress['menu'], 'whatsapp_done' => $progress['whatsapp'],
                            'step' => $kind === self::NEXT_STEP ? self::firstOpenStep($progress) : null,
                        ],
                    ];
                }
            });

        return $drafts;
    }

    /** Whether a recorded event is still true now (never send a stale or late onboarding mail). */
    public function stillRelevant(\App\Models\CommercialNotificationEvent $event, ?Business $business, CarbonImmutable $now): bool
    {
        if ($business === null || ($business->approval_status ?? 'approved') !== 'approved' || ! $business->is_active) {
            return false;
        }
        $expires = $event->facts['expires_at'] ?? null;
        if ($expires === null || $now->greaterThan(CarbonImmutable::parse($expires))) {
            return false;
        }

        return self::applies($event->kind, self::progress((string) $business->id), $event->facts['step'] ?? null);
    }
}
