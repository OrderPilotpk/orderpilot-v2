<?php

namespace App\Console\Commands;

use App\Models\AiProviderCall;
use App\Models\AiSpendReservation;
use App\Services\SensitiveDataRedactor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class AiReleaseStaleReservationsCommand extends Command
{
    protected $signature = 'ai:release-stale-reservations';

    protected $description = 'Expire active AI spend reservations past their safety timeout';

    public function handle(): int
    {
        $startedAt = microtime(true);
        Log::info('AI billing stale reservation cleanup started');
        try {
            $count = AiSpendReservation::query()
                ->where('status', AiSpendReservation::STATUS_ACTIVE)
                ->whereNotNull('expires_at')->where('expires_at', '<=', now())
                ->whereDoesntHave('providerCalls', fn ($query) => $query->whereIn('metering_state', [AiProviderCall::METERING_STATE_PREPARED, AiProviderCall::METERING_STATE_INCOMPLETE]))
                ->update(['status' => AiSpendReservation::STATUS_EXPIRED, 'released_at' => now()]);
        } catch (\Throwable $exception) {
            Log::error('AI billing stale reservation cleanup failed', [
                'error' => SensitiveDataRedactor::redact($exception->getMessage()),
            ]);
            $this->error('Stale reservation cleanup failed. See application logs for safe diagnostics.');

            return self::FAILURE;
        }
        $this->line("Expired {$count} AI spend reservations.");
        Log::info('AI billing stale reservation cleanup completed', [
            'expired' => $count,
            'duration_ms' => (int) ((microtime(true) - $startedAt) * 1000),
        ]);

        return self::SUCCESS;
    }
}
