<?php

namespace App\Console\Commands;

use App\Domain\WhatsApp\Billing\MetaPricingAnalyticsSync;
use App\Models\WhatsAppConnection;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Reads Meta's own message counts (pricing_analytics) for every connected Meta Cloud number and stores them, so the usage screen
 * shows Meta's figures for the whole month, including messages sent before OrderPilot started recording delivery reports.
 *
 * The window starts one day before the first UTC month asked for (Meta's days follow the Messaging account's timezone) and ends now.
 * One number failing never stops the others; failures are recorded on the number's sync row and counted in the exit summary.
 */
class SyncWhatsAppMetaUsageCommand extends Command
{
    protected $signature = 'whatsapp:sync-meta-usage {--business= : Only this business id} {--months=1 : UTC months to read, counting back from this one (1 to 12)}';

    protected $description = 'Read Meta pricing analytics (message counts per day, category and type) for connected Meta Cloud numbers.';

    public function handle(MetaPricingAnalyticsSync $sync): int
    {
        $months = max(1, min(12, (int) $this->option('months')));
        $now = CarbonImmutable::now('UTC');
        $from = $now->startOfMonth()->subMonthsNoOverflow($months - 1)->subDay();

        $connections = WhatsAppConnection::withoutGlobalScopes()
            ->where('transport', 'meta_cloud')->where('status', 'connected')
            ->whereNotNull('meta_waba_id')->whereNotNull('meta_phone_number_id')
            ->when($this->option('business'), fn ($q, $id) => $q->where('business_id', (string) $id))
            ->get();

        $ok = 0;
        $failed = 0;
        foreach ($connections as $connection) {
            $result = $sync->syncConnection($connection, $from, $now);
            $result['ok'] ? $ok++ : $failed++;
            $this->line(sprintf('%s %s: %s', $result['ok'] ? 'OK  ' : 'FAIL', $connection->meta_phone_number_id, $result['ok'] ? $result['points'].' points' : $result['error']));
        }
        $this->info("Meta usage read for {$ok} number(s); {$failed} failed.");

        return self::SUCCESS;
    }
}
