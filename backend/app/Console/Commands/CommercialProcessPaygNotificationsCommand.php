<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\Notifications\PaygNotificationProcessor;
use Illuminate\Console\Command;

class CommercialProcessPaygNotificationsCommand extends Command
{
    protected $signature = 'commercial:process-payg-notifications';

    protected $description = 'Detect, record and deliver PAYG billing notices (trial D-4, D-2, ended). A no-op while COMMERCIAL_PAYG_NOTIFICATIONS_MODE is off.';

    public function handle(PaygNotificationProcessor $processor): int
    {
        $stats = $processor->run();
        if ($stats['mode'] === 'off') {
            $this->line('PAYG notifications are off.');

            return self::SUCCESS;
        }
        $this->line('PAYG notifications ('.$stats['mode'].'): '.json_encode($stats));

        return self::SUCCESS;
    }
}
