<?php

namespace App\Console\Commands;

use App\Domain\Agent\BotAlertService;
use Illuminate\Console\Command;

class BotAlertCommand extends Command
{
    protected $signature = 'bot:alert {--dry-run : Print the problems and send nothing} {--force : Run even when alerts are switched off}';

    protected $description = 'Email the platform owner when the bot or WhatsApp has stopped working (WhatsApp token refused, messages failing, queue stuck)';

    public function handle(BotAlertService $alerts): int
    {
        if ($this->option('dry-run')) {
            $problems = $alerts->problems();
            $this->line($problems === [] ? 'No problems.' : implode("\n", array_map(fn ($c, $m) => "{$c}: {$m}", array_keys($problems), $problems)));

            return self::SUCCESS;
        }

        if (! config('alerts.enabled') && ! $this->option('force')) {
            $this->line('Alerts are switched off (ALERTS_ENABLED).');

            return self::SUCCESS;
        }

        $sent = $alerts->notify();
        $this->line($sent === [] ? 'No new problems.' : 'Mailed: '.implode(', ', $sent));

        return self::SUCCESS;
    }
}
