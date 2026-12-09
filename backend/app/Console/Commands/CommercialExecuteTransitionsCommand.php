<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\Transitions\ModelTransitionService;
use Illuminate\Console\Command;

/**
 * Runs the scheduled billing-model transitions that are due (spec §5.3, contract MT-4). A no-op while transitions or servicing are off.
 * Each row is revalidated under the business lock; a row that cannot run becomes `blocked` (SuperAdmin notice event) and is NEVER retried
 * by this command: recovery is an explicit SuperAdmin action. Idempotent and safe to run concurrently.
 */
class CommercialExecuteTransitionsCommand extends Command
{
    protected $signature = 'commercial:execute-transitions';

    protected $description = 'Execute the scheduled monthly to PAYG billing-model transitions that are due.';

    public function handle(ModelTransitionService $transitions): int
    {
        $summary = $transitions->executeDue();
        if ($summary['disabled']) {
            $this->info('Billing-model transitions or monthly servicing are off: nothing executed.');

            return self::SUCCESS;
        }
        $this->info("Due {$summary['due']}: executed {$summary['executed']}, blocked {$summary['blocked']}, superseded {$summary['superseded']}, failed {$summary['failed']}.");

        return $summary['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
