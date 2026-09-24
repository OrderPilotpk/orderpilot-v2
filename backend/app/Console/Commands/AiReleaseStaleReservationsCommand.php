<?php

namespace App\Console\Commands;

use App\Models\AiSpendReservation;
use Illuminate\Console\Command;

class AiReleaseStaleReservationsCommand extends Command
{
    protected $signature = 'ai:release-stale-reservations';

    protected $description = 'Expire active AI spend reservations past their safety timeout';

    public function handle(): int
    {
        $count = AiSpendReservation::query()
            ->where('status', AiSpendReservation::STATUS_ACTIVE)
            ->whereNotNull('expires_at')->where('expires_at', '<=', now())
            ->update(['status' => AiSpendReservation::STATUS_EXPIRED, 'released_at' => now()]);
        $this->line("Expired {$count} AI spend reservations.");

        return self::SUCCESS;
    }
}
