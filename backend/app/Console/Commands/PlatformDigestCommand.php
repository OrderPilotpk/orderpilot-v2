<?php

namespace App\Console\Commands;

use App\Domain\Agent\BotAlertService;
use App\Mail\PlatformDigestMail;
use App\Models\Business;
use App\Models\Message;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

class PlatformDigestCommand extends Command
{
    protected $signature = 'platform:digest {--dry-run : Print the summary and send nothing} {--force : Run even when the digest is switched off}';

    protected $description = 'Email the platform owner one daily summary: the last 24 hours and what still needs attention';

    public function handle(BotAlertService $alerts): int
    {
        if (! config('alerts.digest_enabled') && ! $this->option('force') && ! $this->option('dry-run')) {
            $this->line('The daily summary is switched off (ALERTS_DIGEST_ENABLED).');

            return self::SUCCESS;
        }

        $since = now()->subDay();
        $figures = [
            'New restaurants (24 h)' => Business::withoutGlobalScopes()->where('created_at', '>=', $since)->count(),
            'Waiting for approval' => Business::withoutGlobalScopes()->where('approval_status', 'pending')->count(),
            'WhatsApp messages that failed to send (24 h)' => Message::withoutGlobalScopes()->where('direction', 'outbound')->where('status', 'failed')->where('created_at', '>=', $since)->count(),
            'Queue jobs that failed for good (24 h)' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->where('failed_at', '>=', $since)->count() : 0,
        ];
        $problems = array_values($alerts->problems());

        if ($this->option('dry-run')) {
            foreach ($figures as $label => $value) {
                $this->line($label.': '.$value);
            }
            $this->line($problems === [] ? 'No open problems.' : implode("\n", array_map(fn ($m) => '- '.$m, $problems)));

            return self::SUCCESS;
        }

        $recipients = $alerts->recipients();
        if ($recipients === []) {
            $this->line('No recipients configured.');

            return self::SUCCESS;
        }
        Mail::to($recipients)->send(new PlatformDigestMail($figures, $problems, (string) config('app.env'), now()->format('j M Y')));
        $this->line('Daily summary mailed to '.count($recipients).' recipient(s).');

        return self::SUCCESS;
    }
}
