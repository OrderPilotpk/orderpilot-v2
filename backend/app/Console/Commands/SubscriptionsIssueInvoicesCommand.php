<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Models\BusinessSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Issues the initial, renewal and reactivation invoices that are due (spec §8.5). A no-op while COMMERCIAL_MONTHLY_SERVICING_ENABLED
 * is off. Idempotent and race-safe: each subscription is handled under its own row lock, an invoice is keyed by its logical issuance,
 * and the database refuses a second open invoice, so repeated, overlapping or concurrent runs write nothing twice. One failing
 * subscription never stops the others.
 */
class SubscriptionsIssueInvoicesCommand extends Command
{
    protected $signature = 'subscriptions:issue-invoices {--subscription= : Restrict to one subscription UUID}';

    protected $description = 'Issue the monthly subscription invoices that are due (initial, renewal, reactivation).';

    public function handle(SubscriptionInvoiceService $invoices): int
    {
        if (! config('commercial_billing.monthly.servicing_enabled')) {
            $this->info('Monthly servicing is off: no invoices issued.');

            return self::SUCCESS;
        }

        $now = CarbonImmutable::now('UTC');
        [$checked, $issued, $failed] = [0, 0, 0];
        BusinessSubscription::query()->where('current_guard', BusinessSubscription::GUARD_CURRENT)
            ->when($this->option('subscription'), fn ($q, $id) => $q->whereKey((string) $id))
            ->orderBy('id')
            ->chunkById(200, function ($subscriptions) use ($invoices, $now, &$checked, &$issued, &$failed): void {
                foreach ($subscriptions as $subscription) {
                    $checked++;
                    try {
                        if ($invoices->issueDue($subscription->id, $now) !== null) {
                            $issued++;
                        }
                    } catch (Throwable $e) {
                        $failed++;
                        Log::error('Subscription invoice issuance failed.', ['subscription_id' => (string) $subscription->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
                    }
                }
            });

        $this->info("Checked {$checked} subscription(s): {$issued} invoice(s) issued, {$failed} failure(s).");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
