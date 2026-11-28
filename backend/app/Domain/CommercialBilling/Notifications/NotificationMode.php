<?php

namespace App\Domain\CommercialBilling\Notifications;

/** The notification mode, read from configuration: anything but `observe` / `on` is `off`. */
final class NotificationMode
{
    public static function current(): string
    {
        $mode = strtolower(trim((string) config('commercial_notifications.mode')));

        return in_array($mode, ['observe', 'on'], true) ? $mode : 'off';
    }

    public static function isOn(): bool
    {
        return self::current() === 'on';
    }
}
