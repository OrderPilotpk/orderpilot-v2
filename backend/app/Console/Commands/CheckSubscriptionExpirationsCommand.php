<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\Subscription;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CheckSubscriptionExpirationsCommand extends Command
{
    protected $signature = 'app:check-subscription-expirations';

    protected $description = 'Process subscription expirations, transition past due accounts to grace period, and expire past grace period contracts.';

    public function handle(): int
    {
        $now = now();
        $graceDays = 3;
        // Every business is PAYG and keeps only a zero-amount compatibility record (billing contract §5, D4). Expiring it would
        // switch off plan-based features such as the AI bot after day 14, so this legacy job never touches any of them.
        $prepaid = Business::withoutGlobalScopes()->select('id');

        // 1. Active / trialing subscriptions whose period ended within the last 3 days -> grace_period
        $toGrace = Subscription::whereIn('status', ['active', 'trialing'])
            ->whereNotIn('business_id', $prepaid)
            ->whereNotNull('current_period_ends_at')
            ->where('current_period_ends_at', '<', $now)
            ->where('current_period_ends_at', '>=', $now->copy()->subDays($graceDays))
            ->get();

        foreach ($toGrace as $sub) {
            $sub->update(['status' => 'grace_period']);
            Log::info("Subscription {$sub->id} for business {$sub->business_id} moved to grace_period.");
        }

        // 2. Active, trialing, or grace_period subscriptions past 3 days -> expired
        $toExpire = Subscription::whereIn('status', ['active', 'trialing', 'grace_period'])
            ->whereNotIn('business_id', $prepaid)
            ->whereNotNull('current_period_ends_at')
            ->where('current_period_ends_at', '<', $now->copy()->subDays($graceDays))
            ->get();

        foreach ($toExpire as $sub) {
            $sub->update(['status' => 'expired']);
            Log::info("Subscription {$sub->id} for business {$sub->business_id} marked as expired.");
        }

        $this->info("Subscription expirations processed: {$toGrace->count()} moved to grace period, {$toExpire->count()} marked as expired.");

        return Command::SUCCESS;
    }
}
