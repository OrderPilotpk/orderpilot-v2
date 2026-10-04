<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\CommercialBillingReminderService;
use App\Domain\CommercialBilling\CommercialPlatformPolicyService;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CommercialProcessBillingRemindersCommand extends Command
{
    protected $signature = 'commercial:process-billing-reminders
                            {--business= : Optional specific business UUID to process}
                            {--chunk-size=100 : Number of businesses to chunk per iteration}';

    protected $description = 'Processes commercial billing reminders for finalized statements with outstanding balances based on business-local calendar dates';

    public function handle(
        CommercialPlatformPolicyService $policy,
        CommercialBillingReminderService $reminders,
    ): int {
        if (! $policy->isRemindersEnabled()) {
            $this->info('Commercial billing reminders are disabled in platform policy.');

            return self::SUCCESS;
        }

        $businessId = $this->option('business');
        $chunkSize = max(1, min(500, (int) $this->option('chunk-size')));

        $stats = [
            'businesses' => 0,
            'processed_statements' => 0,
            'created_events' => 0,
            'suppressed_events' => 0,
            'skipped_events' => 0,
            'failed_businesses' => 0,
        ];

        if ($businessId) {
            $business = Business::query()->find($businessId);
            if (! $business) {
                $this->error("Business not found: {$businessId}");

                return self::FAILURE;
            }

            $stats['businesses']++;
            try {
                $res = $reminders->processBusinessReminders($business);
                $stats['processed_statements'] += $res['processed'];
                $stats['created_events'] += $res['created'];
                $stats['suppressed_events'] += $res['suppressed'];
                $stats['skipped_events'] += $res['skipped'];
            } catch (\Throwable $e) {
                $stats['failed_businesses']++;
                Log::error('COMMERCIAL_REMINDER_PROCESS_FAILED', [
                    'business_id' => $business->id,
                    'error' => $e->getMessage(),
                ]);
                $this->error("Failed processing reminders for business {$business->id}: {$e->getMessage()}");

                return self::FAILURE;
            }
        } else {
            Business::query()
                ->whereHas('commercialStatements', function ($q): void {
                    $q->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
                        ->where('outstanding_minor', '>', 0)
                        ->whereNotNull('due_at');
                })
                ->chunkById($chunkSize, function ($businesses) use ($reminders, &$stats): void {
                    foreach ($businesses as $business) {
                        $stats['businesses']++;
                        try {
                            $res = $reminders->processBusinessReminders($business);
                            $stats['processed_statements'] += $res['processed'];
                            $stats['created_events'] += $res['created'];
                            $stats['suppressed_events'] += $res['suppressed'];
                            $stats['skipped_events'] += $res['skipped'];
                        } catch (\Throwable $e) {
                            $stats['failed_businesses']++;
                            Log::error('COMMERCIAL_REMINDER_PROCESS_FAILED', [
                                'business_id' => $business->id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                });
        }

        $this->info(sprintf(
            'Commercial billing reminders processed: businesses=%d, statements=%d, created=%d, suppressed=%d, skipped=%d, failed=%d',
            $stats['businesses'],
            $stats['processed_statements'],
            $stats['created_events'],
            $stats['suppressed_events'],
            $stats['skipped_events'],
            $stats['failed_businesses'],
        ));

        return self::SUCCESS;
    }
}
