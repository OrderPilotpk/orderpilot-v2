<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\Access\CommercialAccessLifecycle;
use App\Domain\CommercialBilling\CommercialModelScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Phase 7: records commercial access transitions that time alone causes (a trial ending without funds, a grace period
 * elapsing) and repairs any evaluation a wallet change missed. Idempotent: repeated or overlapping runs write nothing new.
 * Enforcement never waits for it (the state is derived at the exact second), it only makes the history complete.
 * Does nothing while COMMERCIAL_ACCESS_LIFECYCLE_MODE is off. Changes no money and no suspension.
 */
class CommercialReconcileAccessLifecycleCommand extends Command
{
    protected $signature = 'commercial:reconcile-access-lifecycle {--business= : Restrict to one business UUID}';

    protected $description = 'Record PAYG commercial access transitions (healthy / grace / paused) and negative-wallet finance incidents.';

    public function handle(CommercialAccessLifecycle $lifecycle): int
    {
        if (! $lifecycle->settings()->tracking()) {
            $this->info('Commercial access lifecycle is off: nothing to reconcile.');

            return self::SUCCESS;
        }

        $query = CommercialModelScope::wherePayg(DB::table('businesses')->select('businesses.id as business_id'), 'businesses.id')->orderBy('businesses.id');
        if ($this->option('business')) {
            $query->where('businesses.id', (string) $this->option('business'));
        }

        [$checked, $changed, $failed] = [0, 0, 0];
        foreach ($query->cursor() as $row) {
            $checked++;
            try {
                if ($lifecycle->reconcile((string) $row->business_id, CommercialAccessLifecycle::TRIGGER_SCHEDULE) !== null) {
                    $changed++;
                }
            } catch (Throwable $exception) {
                $failed++;
                Log::error('Commercial access reconciliation failed for a restaurant.', ['business_id' => (string) $row->business_id, 'error' => mb_substr($exception->getMessage(), 0, 300)]);
            }
        }

        $this->info("Checked {$checked} PAYG restaurant(s): {$changed} transition(s) recorded, {$failed} failure(s).");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
