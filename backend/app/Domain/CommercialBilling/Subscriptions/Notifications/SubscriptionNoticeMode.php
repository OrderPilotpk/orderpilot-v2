<?php

namespace App\Domain\CommercialBilling\Subscriptions\Notifications;

use App\Models\CommercialNotificationEvent;

/**
 * The monthly notice mode (`commercial_billing.monthly.notices_mode`, independent of the PAYG mode). `off` records nothing, `observe`
 * records only. `on` additionally needs the e-mail channel switch (`commercial_billing.notices.email_enabled`): without it events are
 * still stored in the `observe` generation mode, which no sender ever picks. With both on, events are stored for delivery (`on`) and
 * SubscriptionNoticeDeliveryService may send them, still only for approved copy (SubscriptionNoticeDeliveryGate).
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

    /** The generation_mode stored on a monthly event: `on` only while delivery is switched on end to end. */
    public static function generationMode(): string
    {
        return self::deliveryRequested() && (bool) config('commercial_billing.notices.email_enabled')
            ? CommercialNotificationEvent::MODE_ON
            : CommercialNotificationEvent::MODE_OBSERVE;
    }

    public static function deliveryRequested(): bool
    {
        return self::current() === 'on';
    }
}
