<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\Business;
use Carbon\Carbon;
use Illuminate\Console\Command;

final class CommercialGenerateStatementsCommand extends Command
{
    protected $signature = 'commercial:generate-statements {--business= : Restrict to a business UUID} {--period= : Closed month in YYYY-MM format}';
    protected $description = 'Idempotently generate open commercial statements for a closed monthly billing period.';

    public function handle(CommercialStatementService $statements): int
    {
        $query = Business::query()->where('commercial_billing_status', 'active')->whereHas('commercialPricingVersions');
        if ($businessId = $this->option('business')) $query->whereKey($businessId);
        $count = 0;
        $query->orderBy('id')->chunkById(100, function ($businesses) use ($statements, &$count): void {
            foreach ($businesses as $business) {
                $timezone = $business->timezone ?: config('app.timezone', 'UTC');
                $period = $this->option('period');
                $localStart = $period
                    ? Carbon::createFromFormat('Y-m', (string) $period, $timezone)->startOfMonth()
                    : Carbon::now($timezone)->startOfMonth()->subMonth();
                $statements->generateDraft($business->id, $localStart->copy()->utc(), $localStart->copy()->addMonth()->utc());
                $count++;
            }
        });
        $this->info("Generated or refreshed {$count} commercial statement(s).");
        return self::SUCCESS;
    }
}
