<?php

namespace App\Domain\Billing\Transports;

use App\Domain\Billing\Contracts\BillingNotificationTransportInterface;
use App\Models\BillingNotificationOutbox;
use Illuminate\Support\Str;

final class NullBillingNotificationTransport implements BillingNotificationTransportInterface
{
    /** @var array<int, BillingNotificationOutbox> */
    public array $dispatched = [];

    public bool $shouldFail = false;
    public string $failureMessage = 'Simulated transport failure';

    public function send(BillingNotificationOutbox $outbox): array
    {
        if ($this->shouldFail) {
            return [
                'success' => false,
                'suppressed' => false,
                'external_id' => null,
                'error' => $this->failureMessage,
            ];
        }

        $this->dispatched[] = $outbox;

        // Under no circumstances may a no-op transport mark a notification as externally sent or delivered.
        // It explicitly marks the notification as suppressed due to the transport/channel being disabled.
        return [
            'success' => false,
            'suppressed' => true,
            'external_id' => null,
            'error' => 'CHANNEL_DISABLED: External transport is disabled in this environment',
        ];
    }
}

