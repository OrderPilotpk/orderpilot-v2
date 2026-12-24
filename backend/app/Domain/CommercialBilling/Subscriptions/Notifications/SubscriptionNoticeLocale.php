<?php

namespace App\Domain\CommercialBilling\Subscriptions\Notifications;

use App\Models\Business;

/** The language of a restaurant's subscription notices: its own choice (business metadata `notice_locale`, en or ur) or the platform default. */
final class SubscriptionNoticeLocale
{
    public static function forBusiness(Business $business): string
    {
        $chosen = (string) (((array) ($business->metadata ?? []))['notice_locale'] ?? '');

        return in_array($chosen, NoticeCopyRegistry::LOCALES, true) ? $chosen : (string) config('commercial_billing.notices.default_locale', 'en');
    }

    public static function set(Business $business, string $locale): void
    {
        if (! in_array($locale, NoticeCopyRegistry::LOCALES, true)) {
            throw new \InvalidArgumentException('Unsupported notice language.');
        }
        $metadata = (array) ($business->metadata ?? []);
        $metadata['notice_locale'] = $locale;
        $business->forceFill(['metadata' => $metadata])->save();
    }
}
