<?php

namespace App\Console\Commands;

use App\Domain\Billing\Services\BillingNotificationOutboxDispatcherService;
use Illuminate\Console\Command;

final class BillingProcessNotificationOutboxCommand extends Command
{
    protected $signature = 'billing:process-notification-outbox
                            {--limit=100 : Maximum items to process in this run}';

    protected $description = 'Processes pending billing notifications in the outbox with preflight status verification';

    public function handle(BillingNotificationOutboxDispatcherService $dispatcher): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));

        $stats = $dispatcher->processPending($limit, now());

        $this->info(sprintf(
            'Billing notification outbox processed: candidate=%d, sent=%d, suppressed=%d, failed=%d, exhausted=%d',
            $stats['processed'],
            $stats['sent'],
            $stats['suppressed'],
            $stats['failed'],
            $stats['exhausted']
        ));

        return self::SUCCESS;
    }
}

