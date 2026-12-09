<?php

namespace App\Domain\CommercialBilling\Subscriptions\Notifications;

use App\Models\CommercialNotificationEvent;

/**
 * The monthly notice mode (`commercial_billing.monthly.notices_mode`, independent of the PAYG mode). `off` records nothing,
 * `observe` records only. `on` is accepted but delivery stays DISABLED in this build: no channel is wired and no copy is approved,
 * so a monthly event is always stored with the `observe` generation mode (the PAYG dispatcher only ever picks `on` events).
 */
final class SubscriptionNoticeMode
{
    public static function current(): string
    {
        $mode = strtolower(trim((string) config('commercial_billing.monthly.notices_mode')));

        return in_array($mode, ['observe', 'on'], true) ? $mode : 'off';
    }

    public static function isOff(): bool
    {
        return self::current() === 'off';
    }

    /** The generation_mode stored on a monthly event: never `on` while delivery is disabled. */
    public static function generationMode(): string
    {
        return CommercialNotificationEvent::MODE_OBSERVE;
    }

    public static function deliveryRequested(): bool
    {
        return self::current() === 'on';
    }
}
