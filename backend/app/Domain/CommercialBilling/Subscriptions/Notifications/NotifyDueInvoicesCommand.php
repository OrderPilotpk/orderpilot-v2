<?php

namespace App\Domain\CommercialBilling\Subscriptions\Notifications;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent;
use App\Models\SubscriptionInvoice;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Raises INVOICE_DUE_REMINDER lifecycle events for open invoices at the configured offsets before due_at (default 3 and 1 days).
 * A no-op unless servicing is enabled and notices_mode is not `off`. Idempotent: the dedupe key is per invoice and offset, so a
 * re-run (or an overlapping run) writes nothing new. If the job was down and several offsets have passed, only the nearest passed
 * offset is raised (the customer never gets "3 days" and "1 day" together). It also re-evaluates pending notices so stale ones are
 * suppressed. It never touches invoices, payments or periods.
 */
final class NotifyDueInvoicesCommand extends Command
{
    protected $signature = 'subscriptions:notify-due';

    protected $description = 'Raise due-reminder notices for open subscription invoices (no-op unless servicing is enabled and notices are not off)';

    public function handle(): int
    {
        if (! config('commercial_billing.monthly.servicing_enabled') || SubscriptionNoticeMode::isOff()) {
            $this->line('Subscription notices are off; nothing to do.');

            return self::SUCCESS;
        }
        $raised = $this->raiseDue(CarbonImmutable::now());
        $stale = app(SubscriptionNoticeRecorder::class)->reevaluatePending();
        $this->info("Due reminders raised: {$raised}; stale notices suppressed: {$stale}.");

        return self::SUCCESS;
    }

    public function raiseDue(CarbonImmutable $now): int
    {
        $offsets = collect((array) config('commercial_billing.subscription.due_reminder_offsets_days', [3, 1]))
            ->map(fn ($d) => (int) $d)->filter(fn ($d) => $d > 0)->unique()->sort()->values();
        if ($offsets->isEmpty()) {
            return 0;
        }
        $raised = 0;
        $horizon = $now->addDays($offsets->max());
        SubscriptionInvoice::withoutGlobalScopes()->where('status', SubscriptionInvoice::STATUS_OPEN)
            ->where('due_at', '>', $now)->where('due_at', '<=', $horizon)->orderBy('due_at')->chunkById(200, function ($invoices) use ($now, $offsets, &$raised): void {
                foreach ($invoices as $invoice) {
                    // The smallest offset whose window has opened (due_at - offset <= now).
                    $offset = $offsets->first(fn ($d) => $invoice->due_at->subDays($d)->lte($now));
                    if ($offset === null) {
                        continue;
                    }
                    event(new SubscriptionLifecycleEvent(
                        SubscriptionLifecycleEvent::INVOICE_DUE_REMINDER, (string) $invoice->business_id, (string) $invoice->subscription_id, (string) $invoice->id,
                        "invoice-due:{$invoice->id}:{$offset}d", $now,
                        ['invoice_id' => (string) $invoice->id, 'amount_minor' => (int) $invoice->amount_minor, 'currency' => (string) $invoice->currency,
                            'due_at' => $invoice->due_at->utc()->toIso8601String(), 'offset_days' => $offset],
                    ));
                    $raised++;
                }
            });

        return $raised;
    }
}
