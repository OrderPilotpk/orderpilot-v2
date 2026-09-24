<?php

namespace App\Console\Commands;

use App\Domain\AI\Statements\BusinessAiBillingStatementService;
use App\Models\BusinessAiBillingSetting;
use Carbon\Carbon;
use Illuminate\Console\Command;

class AiGenerateBillingStatementsCommand extends Command
{
    protected $signature = 'ai:generate-billing-statements
        {--business= : Restrict to a business UUID}
        {--period-start= : Explicit period start}
        {--period-end= : Explicit period end}
        {--finalize : Finalize closed periods after draft generation}';

    protected $description = 'Generate draft AI billing statements or explicitly finalize closed periods';

    public function handle(BusinessAiBillingStatementService $statements): int
    {
        $businessIds = $this->option('business')
            ? [(string) $this->option('business')]
            : BusinessAiBillingSetting::query()->pluck('business_id')->all();
        $start = $this->option('period-start') ? Carbon::parse((string) $this->option('period-start')) : null;
        $end = $this->option('period-end') ? Carbon::parse((string) $this->option('period-end')) : null;
        $failed = false;
        foreach ($businessIds as $businessId) {
            try {
                $statement = $statements->generateDraft($businessId, $start, $end);
                if ($this->option('finalize')) {
                    $statement = $statements->finalize($statement);
                }
                $this->line($businessId.' '.$statement->statement_number.' '.$statement->statement_status);
            } catch (\Throwable $exception) {
                $failed = true;
                $this->error($businessId.': '.$exception->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
