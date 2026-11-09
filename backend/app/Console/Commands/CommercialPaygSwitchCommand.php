<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use Illuminate\Console\Command;

/** Moves ONE weekly-billed restaurant to the prepaid wallet, but only when it owes nothing and nothing is waiting. One way. */
final class CommercialPaygSwitchCommand extends Command
{
    protected $signature = 'commercial:payg-switch {business : Business UUID} {--actor= : SuperAdmin user UUID doing this} {--reason= : Why (required)} {--pricing= : payg (move to the current PAYG terms) or keep (keep its current percentage and fee bounds); required} {--dry-run : Only show what would be checked}';

    protected $description = 'Move one existing restaurant from weekly billing to prepaid billing. Refused while anything is owed or waiting; nothing is ever written off.';

    public function handle(BillingModeService $modes): int
    {
        $businessId = (string) $this->argument('business');
        $readiness = $modes->readiness($businessId);
        $this->line('Current mode: '.$readiness['mode'].'. '.($readiness['eligible'] ? 'Nothing is owed or waiting.' : 'Still open: '.json_encode(array_filter($readiness['blockers']))));

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing was changed.');

            return $readiness['eligible'] ? self::SUCCESS : self::FAILURE;
        }

        try {
            $mode = $modes->switchToPrepaid($businessId, (string) $this->option('actor'), (string) $this->option('reason'), match ((string) $this->option('pricing')) {
                'payg' => BillingModeService::PRICING_PAYG_TERMS,
                'keep' => BillingModeService::PRICING_KEEP_CURRENT,
                default => null,
            });
        } catch (CommercialAccountingException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Restaurant {$businessId} now bills through the prepaid wallet (since {$mode->effective_from->toIso8601String()}).");

        return self::SUCCESS;
    }
}
