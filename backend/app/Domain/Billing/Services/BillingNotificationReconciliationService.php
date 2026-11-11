<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Events\MonthlyInvoiceIssuedEvent;
use App\Domain\Billing\Events\MonthlyPaymentSubmittedEvent;
use App\Domain\Billing\Events\MonthlyPaymentVerifiedEvent;
use App\Domain\Billing\Events\PpoPaymentSubmittedEvent;
use App\Domain\Billing\Events\PpoPaymentVerifiedEvent;
use App\Domain\Billing\Events\PpoStatementBillReadyEvent;
use App\Models\BillingNotificationOutbox;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialPayment;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

class BillingNotificationReconciliationService
{
    public function __construct(
        private readonly BillingNotificationOutboxService $outboxService,
    ) {}

    /**
     * Idempotently reconciles committed source financial records against the notification outbox.
     * Recovers any outbox records dropped if a process crashed between DB commit and event listener dispatch.
     * Under no circumstances does notification failure affect committed financial ledgers.
     *
     * @return array{
     *     statements: int,
     *     invoices: int,
     *     ppo_payments: int,
     *     monthly_payments: int,
     *     total_reconciled: int
     * }
     */
    public function reconcileRecent(int $lookbackHours = 48): array
    {
        $since = CarbonImmutable::now()->subHours($lookbackHours);

        $stats = [
            'statements' => 0,
            'invoices' => 0,
            'ppo_payments' => 0,
            'monthly_payments' => 0,
            'total_reconciled' => 0,
        ];

        // 1. Reconcile Finalized PPO Statements
        $statements = BusinessBillingStatement::withoutGlobalScopes()
            ->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
            ->where('created_at', '>=', $since)
            ->get();

        foreach ($statements as $statement) {
            $exists = BillingNotificationOutbox::where('event_type', 'ppo.statement.bill_ready')
                ->where('entity_id', $statement->id)
                ->exists();

            if (! $exists) {
                $enqueued = $this->outboxService->enqueue(
                    new PpoStatementBillReadyEvent($statement, $statement->created_at)
                );
                if (! empty($enqueued)) {
                    $stats['statements']++;
                    $stats['total_reconciled'] += count($enqueued);
                }
            }
        }

        // 2. Reconcile Finalized Monthly Invoices
        $invoices = SubscriptionInvoice::withoutGlobalScopes()
            ->where('invoice_status', 'finalized')
            ->where('created_at', '>=', $since)
            ->get();

        foreach ($invoices as $invoice) {
            $exists = BillingNotificationOutbox::where('event_type', 'monthly.invoice.issued')
                ->where('entity_id', $invoice->id)
                ->exists();

            if (! $exists) {
                $enqueued = $this->outboxService->enqueue(
                    new MonthlyInvoiceIssuedEvent($invoice, $invoice->finalized_at ?? $invoice->created_at)
                );
                if (! empty($enqueued)) {
                    $stats['invoices']++;
                    $stats['total_reconciled'] += count($enqueued);
                }
            }
        }

        // 3. Reconcile PPO Payments
        $ppoPayments = CommercialPayment::withoutGlobalScopes()
            ->where('created_at', '>=', $since)
            ->get();

        foreach ($ppoPayments as $payment) {
            if ($payment->status === CommercialPayment::STATUS_VERIFIED) {
                $exists = BillingNotificationOutbox::where('event_type', 'ppo.payment.verified')
                    ->where('entity_id', $payment->id)
                    ->exists();

                if (! $exists) {
                    $enqueued = $this->outboxService->enqueue(
                        new PpoPaymentVerifiedEvent($payment, $payment->verified_at ?? $payment->updated_at)
                    );
                    if (! empty($enqueued)) {
                        $stats['ppo_payments']++;
                        $stats['total_reconciled'] += count($enqueued);
                    }
                }
            } elseif ($payment->status === CommercialPayment::STATUS_PENDING) {
                $exists = BillingNotificationOutbox::where('event_type', 'ppo.payment.submitted')
                    ->where('entity_id', $payment->id)
                    ->exists();

                if (! $exists) {
                    $enqueued = $this->outboxService->enqueue(
                        new PpoPaymentSubmittedEvent($payment, $payment->created_at)
                    );
                    if (! empty($enqueued)) {
                        $stats['ppo_payments']++;
                        $stats['total_reconciled'] += count($enqueued);
                    }
                }
            }
        }

        // 4. Reconcile Monthly Payments
        $monthlyPayments = SubscriptionPayment::withoutGlobalScopes()
            ->where('created_at', '>=', $since)
            ->get();

        foreach ($monthlyPayments as $payment) {
            if ($payment->status === SubscriptionPayment::STATUS_VERIFIED) {
                $exists = BillingNotificationOutbox::where('event_type', 'monthly.payment.verified')
                    ->where('entity_id', $payment->id)
                    ->exists();

                if (! $exists) {
                    $enqueued = $this->outboxService->enqueue(
                        new MonthlyPaymentVerifiedEvent($payment, $payment->verified_at ?? $payment->updated_at)
                    );
                    if (! empty($enqueued)) {
                        $stats['monthly_payments']++;
                        $stats['total_reconciled'] += count($enqueued);
                    }
                }
            } elseif ($payment->status === SubscriptionPayment::STATUS_PENDING) {
                $exists = BillingNotificationOutbox::where('event_type', 'monthly.payment.submitted')
                    ->where('entity_id', $payment->id)
                    ->exists();

                if (! $exists) {
                    $enqueued = $this->outboxService->enqueue(
                        new MonthlyPaymentSubmittedEvent($payment, $payment->created_at)
                    );
                    if (! empty($enqueued)) {
                        $stats['monthly_payments']++;
                        $stats['total_reconciled'] += count($enqueued);
                    }
                }
            }
        }

        Log::info('BILLING_NOTIFICATION_RECONCILIATION_COMPLETED', $stats);

        return $stats;
    }
}

