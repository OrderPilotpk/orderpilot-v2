<?php

namespace App\Domain\CommercialBilling\Subscriptions\Notifications;

use Illuminate\Console\Command;

/** Sends recorded monthly notices. A no-op unless notices_mode is on AND the e-mail channel switch is on; only approved copy is sent. */
final class SendSubscriptionNoticesCommand extends Command
{
    protected $signature = 'subscriptions:send-notices';

    protected $description = 'Send recorded subscription notices by e-mail (no-op while delivery is switched off)';

    public function handle(SubscriptionNoticeDeliveryService $service): int
    {
        if (! SubscriptionNoticeDeliveryService::enabled()) {
            $this->line('Subscription notice delivery is off; nothing to do.');

            return self::SUCCESS;
        }
        $stats = $service->run();
        $this->info('Subscription notices: '.json_encode($stats));

        return self::SUCCESS;
    }
}
