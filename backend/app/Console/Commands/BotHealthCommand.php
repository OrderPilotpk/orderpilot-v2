<?php

namespace App\Console\Commands;

use App\Domain\Agent\BotHealthReport;
use Illuminate\Console\Command;

class BotHealthCommand extends Command
{
    protected $signature = 'bot:health {--hours=24 : Look back this many hours} {--json : Print JSON} {--fail-on-alert : Exit with an error when the status is alert}';

    protected $description = 'Show how the bot has been doing: turns, failures, delay, Bedrock throttling, chats waiting for staff';

    public function handle(BotHealthReport $health): int
    {
        $report = $health->build((int) $this->option('hours'));

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT));
        } else {
            $t = $report['turns'];
            $this->line(strtoupper($report['status']).' (last '.$report['window_hours'].' h)');
            $this->line("Turns: {$t['total']}  failed: {$t['failed']} (".round($t['failure_rate'] * 100, 1)."%)  stuck: {$t['stuck_running']}  avg: ".($t['latency_ms']['avg'] ?? '-').' ms  p95: '.($t['latency_ms']['p95'] ?? '-').' ms');
            $this->line("Bedrock calls: {$report['provider']['calls']}  failed: {$report['provider']['failed']}  throttled: {$report['provider']['throttled']}");
            $this->line("Chats waiting for staff: {$report['chats_needing_staff']}  failed outbound messages: {$report['outbound_messages_failed']}");
            $this->line('Notices sent: '.collect($report['notices_sent'])->map(fn ($n, $k) => "{$k}={$n}")->implode('  '));
        }

        return $this->option('fail-on-alert') && $report['status'] === 'alert' ? self::FAILURE : self::SUCCESS;
    }
}
