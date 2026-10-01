<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\Business;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Throwable;

final class CommercialGenerateStatementsCommand extends Command
{
    protected $signature = 'commercial:generate-statements {--business= : Restrict to a business UUID} {--period= : Closed week start in YYYY-MM-DD format (Monday)}';

    protected $description = 'Idempotently generate and finalize commercial statements for the most recently completed week.';

    public function handle(CommercialStatementService $statements): int
    {
        $period = $this->option('period');
        if ($period && ! $this->isValidPeriod((string) $period)) {
            $this->error('The --period value must be a Monday in YYYY-MM-DD format.');

            return self::FAILURE;
        }

        $query = Business::query()->where('commercial_billing_status', 'active')->whereHas('commercialPricingVersions');
        if ($businessId = $this->option('business')) {
            $query->whereKey($businessId);
        }
        $count = 0;
        $query->orderBy('id')->chunkById(100, function ($businesses) use ($statements, $period, &$count): void {
            foreach ($businesses as $business) {
                $timezone = $business->timezone ?: config('app.timezone', 'UTC');
                $localStart = $period
                    ? Carbon::createFromFormat('!Y-m-d', (string) $period, $timezone)->startOfDay()
                    : Carbon::now($timezone)->startOfWeek(CarbonInterface::MONDAY)->subWeek();
                $localEnd = $localStart->copy()->addWeek();
                if ($localEnd->greaterThan(Carbon::now($timezone))) {
                    $this->warn("Skipped {$business->id}: the requested week is still open in {$timezone}.");

                    continue;
                }

                $statement = $statements->generateDraft($business->id, $localStart->copy()->utc(), $localEnd->copy()->utc());
                $statements->finalize($statement, null, 'Automated weekly closed-period generation');
                $count++;
            }
        });
        $this->info("Generated or reused {$count} finalized weekly commercial statement(s).");

        return self::SUCCESS;
    }

    private function isValidPeriod(string $period): bool
    {
        try {
            $date = Carbon::createFromFormat('!Y-m-d', $period, 'UTC');

            return $date->format('Y-m-d') === $period && $date->dayOfWeekIso === CarbonInterface::MONDAY;
        } catch (Throwable) {
            return false;
        }
    }
}
