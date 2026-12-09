<?php

namespace App\Domain\CommercialBilling\Subscriptions\Notifications;

use App\Models\CommercialNotificationDelivery as Delivery;
use Carbon\CarbonImmutable;

/**
 * The only door a monthly notice must pass before any channel may send it. No channel is wired in this build: a future transport
 * calls `prepare()` and sends exactly what it returns. It refuses (throws NoticeNotDeliverable, nothing rendered) when
 *   1. the copy for the kind and locale is missing or not approved (checked first),
 *   2. notices_mode is not `on`,
 *   3. the event was not recorded for delivery (monthly events are stored in `observe` while delivery is disabled),
 *   4. the fact is no longer true (the delivery is then also marked suppressed with the reason).
 */
final class SubscriptionNoticeDeliveryGate
{
    public function __construct(private readonly SubscriptionNoticeRecorder $recorder) {}

    /** @return array{subject: string, body: string, locale: string} */
    public function prepare(Delivery $delivery, string $locale = 'en', ?CarbonImmutable $now = null): array
    {
        $event = $delivery->event;
        $locale = in_array($locale, NoticeCopyRegistry::LOCALES, true) ? $locale : 'en';
        $copy = NoticeCopyRegistry::entry($event->kind, $locale);
        if ($copy === null) {
            throw new NoticeNotDeliverable('copy_missing');
        }
        if (($copy['approved'] ?? false) !== true) {
            throw new NoticeNotDeliverable('copy_not_approved');
        }
        if (! SubscriptionNoticeMode::deliveryRequested()) {
            throw new NoticeNotDeliverable('mode_not_on');
        }
        if ($event->generation_mode !== \App\Models\CommercialNotificationEvent::MODE_ON) {
            throw new NoticeNotDeliverable('recorded_without_delivery');
        }
        if (($reason = $this->recorder->reevaluate($event, $now)) !== null) {
            throw new NoticeNotDeliverable($reason);
        }
        $facts = $event->publicFacts();
        $replace = [
            '{amount}' => isset($facts['amount_minor']) ? number_format(((int) $facts['amount_minor']) / 100, 2, '.', '') : '',
            '{currency}' => (string) ($facts['currency'] ?? 'PKR'),
            '{due_date}' => isset($facts['due_at']) ? CarbonImmutable::parse((string) $facts['due_at'])->utc()->toDateString() : '',
        ];

        return ['subject' => strtr($copy['subject'], $replace), 'body' => strtr($copy['body'], $replace), 'locale' => $locale];
    }
}
