<?php

namespace App\Domain\Billing\Contracts;

use App\Models\BillingNotificationOutbox;

interface BillingNotificationTransportInterface
{
    /**
     * Dispatch the notification outbox item to the external or simulated provider.
     *
     * @return array{
     *     success: bool,
     *     suppressed?: bool,
     *     external_id: ?string,
     *     error: ?string
     * }
     */
    public function send(BillingNotificationOutbox $outbox): array;
}

