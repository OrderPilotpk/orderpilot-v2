<?php

namespace App\Domain\CommercialBilling\Notifications;

use App\Mail\PaygNoticeMail;
use App\Models\CommercialNotificationDelivery;
use App\Models\CommercialNotificationEvent;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/** Sends the notice through the application's configured mailer. Reached only when mode is on AND email is explicitly enabled. */
final class MailPaygNoticeTransport implements PaygNoticeTransport
{
    public function send(CommercialNotificationDelivery $delivery, CommercialNotificationEvent $event, User $recipient, string $businessName): void
    {
        Mail::to($recipient->email)->send(new PaygNoticeMail($event->kind, $event->publicFacts(), $businessName, (string) $delivery->id, (string) $recipient->id));
    }
}
