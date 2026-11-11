<?php

namespace App\Console\Commands;

use App\Domain\Billing\Services\BillingNotificationReconciliationService;
use Illuminate\Console\Command;

final class BillingReconcileNotificationOutboxCommand extends Command
{
    protected $signature = 'billing:reconcile-notification-outbox
                            {--hours=48 : Lookback hours for reconciling missing financial notifications}';

    protected $description = 'Idempotently reconciles committed source financial records against the notification outbox';

    public function handle(BillingNotificationReconciliationService $reconciler): int
    {
        $hours = max(1, min(720, (int) $this->option('hours')));

        $stats = $reconciler->reconcileRecent($hours);

        $this->info(sprintf(
            'Billing notification reconciliation completed: statements=%d, invoices=%d, ppo_payments=%d, monthly_payments=%d, total_reconciled=%d',
            $stats['statements'],
            $stats['invoices'],
            $stats['ppo_payments'],
            $stats['monthly_payments'],
            $stats['total_reconciled']
        ));

        return self::SUCCESS;
    }
}

