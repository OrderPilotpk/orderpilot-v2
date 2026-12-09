<?php

namespace App\Domain\CommercialBilling\Subscriptions\Notifications;

/** Thrown by the delivery path when a notice cannot go out (unapproved copy, delivery disabled, stale fact). Nothing was sent. */
final class NoticeNotDeliverable extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : 'SUBSCRIPTION_NOTICE_NOT_DELIVERABLE: '.$reason);
    }
}
