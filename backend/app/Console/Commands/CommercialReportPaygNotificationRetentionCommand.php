<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\Notifications\PaygNotificationRetention;
use Illuminate\Console\Command;

class CommercialReportPaygNotificationRetentionCommand extends Command
{
    protected $signature = 'commercial:report-payg-notification-retention';

    protected $description = 'Read-only: report the notification events/deliveries the 400-day retention policy would make eligible. Deletes nothing and is not scheduled.';

    public function handle(PaygNotificationRetention $retention): int
    {
        $this->line(json_encode($retention->report()));

        return self::SUCCESS;
    }
}
