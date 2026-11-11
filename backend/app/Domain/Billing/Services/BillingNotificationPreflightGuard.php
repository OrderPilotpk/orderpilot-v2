<?php

namespace App\Domain\Billing\Services;

use App\Domain\CommercialBilling\CommercialBillingReminderService;
use App\Models\BillingNotificationOutbox;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;

final class BillingNotificationPreflightGuard
{
    public function __construct(
        private readonly ?CommercialBillingReminderService $ppoReminders = null,
    ) {}

    /**
     * Rechecks authoritative financial and operational state before message dispatch.
     * Prevents stale overdue reminders from sending after payment or cancellation.
     *
     * @return array{dispatch: bool, reason: ?string}
     */
    public function shouldDispatch(BillingNotificationOutbox $outbox): array
    {
        // 1. Verify business exists and is not trashed
        $businessExists = Business::withoutGlobalScopes()
            ->where('id', $outbox->business_id)
            ->whereNull('deleted_at')
            ->exists();

        if (! $businessExists) {
            return ['dispatch' => false, 'reason' => 'BUSINESS_NOT_FOUND_OR_DELETED'];
        }

        // 2. Recipient Safety & Authorization Guard
        // Prevent commercial collection notifications to customer contacts or unauthorized recipients.
        if (! in_array($outbox->recipient_type, ['owner', 'billing_contact'], true)) {
            return ['dispatch' => false, 'reason' => 'INVALID_RECIPIENT_TYPE'];
        }

        if ($outbox->recipient_address === 'unresolved' || trim($outbox->recipient_address) === '') {
            return ['dispatch' => false, 'reason' => 'RECIPIENT_UNAVAILABLE'];
        }

        if ($outbox->channel === BillingNotificationOutbox::CHANNEL_EMAIL && ! filter_var($outbox->recipient_address, FILTER_VALIDATE_EMAIL)) {
            return ['dispatch' => false, 'reason' => 'INVALID_EMAIL_RECIPIENT'];
        }

        // 3. PPO Statement Recheck (Strict PPO Ledger Isolation)
        if ($outbox->entity_type === 'statement') {
            $statement = BusinessBillingStatement::withoutGlobalScopes()->find($outbox->entity_id);
            if (! $statement) {
                return ['dispatch' => false, 'reason' => 'STATEMENT_NOT_FOUND'];
            }

            if ($statement->statement_status !== BusinessBillingStatement::STATUS_FINALIZED) {
                return ['dispatch' => false, 'reason' => 'STATEMENT_NOT_FINALIZED'];
            }

            $isUnpaidReminder = str_starts_with($outbox->event_type, 'ppo.statement.due')
                || str_starts_with($outbox->event_type, 'ppo.statement.pre_due')
                || str_starts_with($outbox->event_type, 'ppo.statement.overdue');

            if ($isUnpaidReminder) {
                if ((int) $statement->outstanding_minor <= 0) {
                    return ['dispatch' => false, 'reason' => 'STATEMENT_ALREADY_PAID'];
                }

                if ($this->ppoReminders !== null) {
                    $coverage = $this->ppoReminders->calculatePendingPaymentCoverage($statement->business_id, $statement->currency);
                    if ($coverage['state'] === 'full') {
                        return ['dispatch' => false, 'reason' => 'STATEMENT_COVERED_BY_PENDING_PAYMENT'];
                    }
                }
            }
        }

        // 4. Monthly Invoice Recheck (Strict Monthly Ledger Isolation)
        if ($outbox->entity_type === 'invoice') {
            $invoice = SubscriptionInvoice::withoutGlobalScopes()->find($outbox->entity_id);
            if (! $invoice) {
                return ['dispatch' => false, 'reason' => 'INVOICE_NOT_FOUND'];
            }

            if ($invoice->invoice_status !== 'finalized') {
                return ['dispatch' => false, 'reason' => 'INVOICE_NOT_FINALIZED'];
            }

            $isUnpaidReminder = str_starts_with($outbox->event_type, 'monthly.invoice.due')
                || str_starts_with($outbox->event_type, 'monthly.invoice.pre_due')
                || str_starts_with($outbox->event_type, 'monthly.invoice.overdue');

            if ($isUnpaidReminder) {
                if ((int) $invoice->outstanding_minor <= 0 || $invoice->collection_status === 'paid') {
                    return ['dispatch' => false, 'reason' => 'INVOICE_ALREADY_PAID'];
                }
            }
        }

        // 5. Monthly Subscription Recheck
        if ($outbox->entity_type === 'subscription') {
            $subscription = BusinessSubscription::withoutGlobalScopes()->find($outbox->entity_id);
            if (! $subscription) {
                return ['dispatch' => false, 'reason' => 'SUBSCRIPTION_NOT_FOUND'];
            }

            if ($outbox->event_type === 'monthly.subscription.suspended' && $subscription->status === 'active') {
                return ['dispatch' => false, 'reason' => 'SUBSCRIPTION_ALREADY_RECOVERED'];
            }
        }

        return ['dispatch' => true, 'reason' => null];
    }
}

