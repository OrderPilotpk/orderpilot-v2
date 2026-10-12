<?php

namespace App\Console\Commands;

use App\Domain\AI\Statements\BusinessAiBillingStatementService;
use App\Models\BusinessAiBillingSetting;
use App\Services\SensitiveDataRedactor;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class AiGenerateBillingStatementsCommand extends Command
{
    protected $signature = 'ai:generate-billing-statements
        {--business= : Restrict to a business UUID}
        {--period-start= : Explicit period start}
        {--period-end= : Explicit period end}
        {--finalize : Finalize closed periods after draft generation}';

    protected $description = 'Deprecated historical AI statement operation; not part of commercial customer billing and never scheduled';

    public function handle(BusinessAiBillingStatementService $statements): int
    {
        $startedAt = microtime(true);
        Log::info('AI billing statement generation started', ['finalize_requested' => (bool) $this->option('finalize')]);
        $businessIds = $this->option('business')
            ? [(string) $this->option('business')]
            : BusinessAiBillingSetting::query()->pluck('business_id')->all();
        $start = $this->option('period-start') ? Carbon::parse((string) $this->option('period-start')) : null;
        $end = $this->option('period-end') ? Carbon::parse((string) $this->option('period-end')) : null;
        $failed = false;
        $generated = 0;
        foreach ($businessIds as $businessId) {
            try {
                $statement = $statements->generateDraft($businessId, $start, $end);
                if ($this->option('finalize')) {
                    $statement = $statements->finalize($statement);
                }
                $this->line($businessId.' '.$statement->statement_number.' '.$statement->statement_status);
                $generated++;
            } catch (\Throwable $exception) {
                $failed = true;
                Log::warning('AI billing statement generation skipped a business', [
                    'business_id' => $businessId,
                    'error' => SensitiveDataRedactor::redact($exception->getMessage()),
                ]);
                $this->error($businessId.': statement generation failed; see application logs for safe diagnostics.');
            }
        }

        Log::info('AI billing statement generation completed', [
            'generated' => $generated,
            'failed' => $failed ? 1 : 0,
            'finalize_requested' => (bool) $this->option('finalize'),
            'duration_ms' => (int) ((microtime(true) - $startedAt) * 1000),
        ]);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
