<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\CommercialModelScope;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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

        // Only restaurants on the weekly model have weekly statements: PAYG and monthly restaurants are never even looked at.
        $query = Business::query()->where('commercial_billing_status', 'active')->whereHas('commercialPricingVersions');
        CommercialModelScope::whereLegacyWeekly($query, 'businesses.id');
        if ($businessId = $this->option('business')) {
            $query->whereKey($businessId);
        }
        $counts = ['success' => 0, 'reused' => 0, 'skipped' => 0, 'failed' => 0];
        $query->orderBy('id')->chunkById(100, function ($businesses) use ($statements, $period, &$counts): void {
            foreach ($businesses as $business) {
                try {
                    $timezone = $business->timezone ?: config('app.timezone', 'UTC');
                    $localStart = $period
                        ? Carbon::createFromFormat('!Y-m-d', (string) $period, $timezone)->startOfDay()
                        : Carbon::now($timezone)->startOfWeek(CarbonInterface::MONDAY)->subWeek();
                    $localEnd = $localStart->copy()->addWeek();
                    if ($localEnd->greaterThan(Carbon::now($timezone))) {
                        $counts['skipped']++;
                        $this->warn("Skipped {$business->id}: the requested week is still open in {$timezone}.");

                        continue;
                    }

                    $statement = $statements->generateDraft($business->id, $localStart->copy()->utc(), $localEnd->copy()->utc());
                    if ($statement->statement_status === BusinessBillingStatement::STATUS_FINALIZED) {
                        $counts['reused']++;

                        continue;
                    }

                    $statements->finalize($statement, null, 'Automated weekly closed-period generation', 'system');
                    $counts['success']++;
                } catch (Throwable $exception) {
                    $counts['failed']++;
                    $message = Str::limit($exception->getMessage(), 300);
                    Log::error('Commercial weekly statement generation failed.', [
                        'business_id' => $business->id,
                        'error' => $message,
                        'exception' => $exception::class,
                    ]);
                    $this->error("Failed {$business->id}: {$message}");
                }
            }
        });
        $this->info("Weekly commercial statements: success={$counts['success']}, reused={$counts['reused']}, skipped={$counts['skipped']}, failed={$counts['failed']}.");

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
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
