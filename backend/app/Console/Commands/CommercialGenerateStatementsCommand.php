<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingStatement;
use App\Models\OrderBillingEntry;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class CommercialGenerateStatementsCommand extends Command
{
    private const MAX_RECOVERY_PERIODS_PER_BUSINESS_PER_RUN = 4;

    protected $signature = 'commercial:generate-statements {--business= : Restrict to a business UUID} {--period= : Closed week start in YYYY-MM-DD format (Monday)}';

    protected $description = 'Idempotently generate and finalize exact or bounded chronological commercial weekly statements.';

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
        $counts = ['success' => 0, 'reused' => 0, 'skipped' => 0, 'failed' => 0];
        $query->orderBy('id')->chunkById(100, function ($businesses) use ($statements, $period, &$counts): void {
            foreach ($businesses as $business) {
                try {
                    $timezone = $business->timezone ?: config('app.timezone', 'UTC');
                    $periods = $period
                        ? [[
                            'start' => Carbon::createFromFormat('!Y-m-d', (string) $period, $timezone)->startOfDay(),
                            'end' => Carbon::createFromFormat('!Y-m-d', (string) $period, $timezone)->startOfDay()->addWeek(),
                        ]]
                        : $this->recoverablePeriods($business, $timezone);

                    if ($periods === []) {
                        $counts['skipped']++;

                        continue;
                    }

                    foreach ($periods as $candidate) {
                        $localStart = $candidate['start'];
                        $localEnd = $candidate['end'];
                        if ($localEnd->greaterThan(Carbon::now($timezone))) {
                            $counts['skipped']++;
                            $this->warn("Skipped {$business->id}: the requested week is still open in {$timezone}.");

                            continue;
                        }

                        try {
                            $statement = $statements->generateDraft($business->id, $localStart->copy()->utc(), $localEnd->copy()->utc());
                        } catch (Throwable $exception) {
                            if (! str_starts_with($exception->getMessage(), 'COMMERCIAL_STATEMENT_PERIOD_NOT_PPO:')) {
                                throw $exception;
                            }
                            $counts['skipped']++;

                            continue;
                        }
                        if ($statement->statement_status === BusinessBillingStatement::STATUS_FINALIZED) {
                            $counts['reused']++;

                            continue;
                        }

                        $statements->finalize($statement, null, 'Automated weekly closed-period generation', 'system');
                        $counts['success']++;
                    }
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

    /** @return array<int, array{start: Carbon, end: Carbon}> */
    private function recoverablePeriods(Business $business, string $timezone): array
    {
        $now = Carbon::now($timezone);
        $periods = [];

        $entries = OrderBillingEntry::withoutGlobalScopes()
            ->select(['order_billing_entries.id', 'restaurant_orders.completed_at as order_completed_at'])
            ->join('restaurant_orders', 'restaurant_orders.id', '=', 'order_billing_entries.restaurant_order_id')
            ->leftJoin('business_billing_statement_items', 'business_billing_statement_items.order_billing_entry_id', '=', 'order_billing_entries.id')
            ->where('order_billing_entries.business_id', $business->id)
            ->where('restaurant_orders.business_id', $business->id)
            ->where('order_billing_entries.billing_status', OrderBillingEntry::STATUS_CHARGED)
            ->whereNull('business_billing_statement_items.id')
            ->whereNotNull('restaurant_orders.completed_at')
            ->whereExists(function ($contractQuery): void {
                $contractQuery->selectRaw('1')
                    ->from('business_billing_contracts')
                    ->whereColumn('business_billing_contracts.business_id', 'order_billing_entries.business_id')
                    ->where('business_billing_contracts.billing_model', BusinessBillingContract::MODEL_PAY_PER_ORDER)
                    ->whereColumn('business_billing_contracts.effective_from', '<=', 'restaurant_orders.completed_at')
                    ->where(function ($periodQuery): void {
                        $periodQuery->whereNull('business_billing_contracts.effective_until')
                            ->orWhereColumn('business_billing_contracts.effective_until', '>', 'restaurant_orders.completed_at');
                    });
            })
            ->orderBy('restaurant_orders.completed_at')
            ->orderBy('order_billing_entries.id')
            ->cursor();

        foreach ($entries as $entry) {
            $localStart = Carbon::parse((string) $entry->order_completed_at, 'UTC')
                ->setTimezone($timezone)
                ->startOfWeek(CarbonInterface::MONDAY);
            $localEnd = $localStart->copy()->addWeek();
            if ($localEnd->greaterThan($now)) {
                continue;
            }

            $key = $localStart->format('Y-m-d');
            if (isset($periods[$key])) {
                continue;
            }

            $periodStart = $localStart->copy()->utc();
            $periodEnd = $localEnd->copy()->utc();
            $alreadyFinalized = BusinessBillingStatement::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->where('period_start', $periodStart)
                ->where('period_end', $periodEnd)
                ->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
                ->exists();
            if ($alreadyFinalized) {
                continue;
            }

            $periods[$key] = ['start' => $localStart, 'end' => $localEnd];
            if (count($periods) === self::MAX_RECOVERY_PERIODS_PER_BUSINESS_PER_RUN) {
                break;
            }
        }

        return array_values($periods);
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
