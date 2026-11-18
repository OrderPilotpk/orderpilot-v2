<?php

namespace App\Domain\CommercialBilling\Notifications;

use App\Models\CommercialNotificationDelivery;
use App\Models\CommercialNotificationEvent;
use App\Models\User;

/** The ONE external operation of a delivery (an email). Called with no database transaction open; throws on failure. */
interface PaygNoticeTransport
{
    public function send(CommercialNotificationDelivery $delivery, CommercialNotificationEvent $event, User $recipient, string $businessName): void;
}
