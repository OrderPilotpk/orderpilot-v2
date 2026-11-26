<?php

namespace App\Domain\Agent;

use App\Domain\AI\Monitoring\AiCostAnomalyMonitor;
use App\Domain\CommercialBilling\Notifications\NotificationMode;
use App\Domain\CommercialBilling\Notifications\PaygNotificationDeliveryService;
use App\Domain\CommercialBilling\Notifications\WalletNoticeDetector;
use App\Domain\WhatsApp\Services\MetaCloudGateway;
use App\Mail\BotAlertMail;
use App\Models\AiRun;
use App\Models\CommercialFinanceIncident;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/**
 * Tells the platform owner by email when the bot or WhatsApp has stopped working, instead of waiting for a restaurant
 * to complain. Runs every few minutes; the same problem is mailed again only after the cooldown.
 */
class BotAlertService
{
    /** Failed outbound messages in the window above which the owner is told. */
    public const FAILED_SENDS_THRESHOLD = 3;

    public const FAILED_SENDS_WINDOW_MINUTES = 30;

    public const QUEUE_BACKLOG_THRESHOLD = 50;

    /** Failed queue jobs in the window above which the owner is told (MON-003). */
    public const FAILED_JOBS_THRESHOLD = 5;

    public const FAILED_JOBS_WINDOW_MINUTES = 60;

    public const COOLDOWN_HOURS = 6;

    public function __construct(private readonly BotHealthReport $health) {}

    /** @return array<string, string> Alert code => plain-language message, for every problem present right now. */
    public function problems(): array
    {
        $problems = [];

        $badTokens = WhatsAppConnection::withoutGlobalScopes()
            ->where('last_error', 'like', MetaCloudGateway::TOKEN_INVALID_PREFIX.'%')
            ->with('business:id,name')
            ->get();
        if ($badTokens->isNotEmpty()) {
            $names = $badTokens->map(fn ($c) => $c->business?->name ?? (string) $c->business_id)->unique()->implode(', ');
            $problems['whatsapp_token_invalid'] = "The WhatsApp (Meta) access token was refused for: {$names}. Their customers get no replies. Create a new system user token (expiry Never), save it in the secret META_SYSTEM_USER_TOKEN and restart the services.";
        }

        $failedSends = Message::withoutGlobalScopes()
            ->where('direction', 'outbound')
            ->where('status', 'failed')
            ->where('created_at', '>=', now()->subMinutes(self::FAILED_SENDS_WINDOW_MINUTES))
            ->count();
        if ($failedSends >= self::FAILED_SENDS_THRESHOLD) {
            $problems['messages_failing'] = "{$failedSends} WhatsApp messages failed to send in the last ".self::FAILED_SENDS_WINDOW_MINUTES.' minutes.';
        }

        $stuck = AiRun::withoutGlobalScopes()->where('status', 'running')->where('created_at', '<', now()->subMinutes(10))->count();
        if ($stuck > 0) {
            $problems['bot_turns_stuck'] = "{$stuck} bot turn(s) have been running for more than 10 minutes. The queue worker may be down.";
        }

        $report = $this->health->build(1);
        if ($report['status'] === 'alert') {
            $problems['bot_failing'] = 'In the last hour '.$report['turns']['failed'].' of '.$report['turns']['total'].' bot turns failed.';
        }
        if (($report['provider']['throttled'] ?? 0) >= 3) {
            $problems['bedrock_throttled'] = 'Bedrock refused '.$report['provider']['throttled'].' requests in the last hour (throttled).';
        }

        try {
            $backlog = (int) Queue::size();
            if ($backlog >= self::QUEUE_BACKLOG_THRESHOLD) {
                $problems['queue_backlog'] = "{$backlog} jobs are waiting in the queue. The worker may be down or too slow.";
            }
        } catch (\Throwable $e) {
            $problems['queue_unreachable'] = 'The job queue could not be read: '.mb_substr($e->getMessage(), 0, 160);
        }

        // MON-003: jobs that exhausted their retries land in failed_jobs and used to be invisible until someone looked.
        try {
            if (Schema::hasTable('failed_jobs')) {
                $failedJobs = DB::table('failed_jobs')->where('failed_at', '>=', now()->subMinutes(self::FAILED_JOBS_WINDOW_MINUTES))->count();
                if ($failedJobs >= self::FAILED_JOBS_THRESHOLD) {
                    $problems['queue_failed_jobs'] = "{$failedJobs} queue jobs failed for good in the last ".self::FAILED_JOBS_WINDOW_MINUTES.' minutes (see the failed_jobs table).';
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Failed-jobs monitoring failed; the other alerts are unaffected.', ['error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        // B2: PAYG billing notices that could not be delivered (internal; only while notifications are on).
        try {
            if (NotificationMode::isOn() && ($failed = app(PaygNotificationDeliveryService::class)->failedRecently()) > 0) {
                $problems['payg_notice_delivery_failing'] = "{$failed} restaurant billing notice(s) could not be delivered in the last 24 hours (see the delivery records); the in-app notices are unaffected.";
            }
        } catch (\Throwable $e) {
            Log::warning('PAYG notice delivery monitoring failed; the other alerts are unaffected.', ['error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        // B2 T34 / D8: a negative wallet is SuperAdmin-INTERNAL only (never an owner notice). One problem per open finance incident
        // (the incident id is the dedupe key); read-only, and a failure here never hides the other alerts.
        try {
            // Gated by the wallet switch as well (the D8 alert belongs to the T34 feature). EVERY open incident is reported (cursor, oldest
            // first, no cap), so none can starve behind older ones; each is its own problem keyed by the incident id.
            if (NotificationMode::isOn() && WalletNoticeDetector::enabled()) {
                foreach (CommercialFinanceIncident::query()->where('kind', CommercialFinanceIncident::KIND_NEGATIVE_BALANCE)->whereNull('cleared_at')
                    ->orderBy('opened_at')->orderBy('id')->select(['id', 'business_id', 'detected_balance_minor'])->cursor() as $incident) {
                    $problems['payg_wallet_negative:'.$incident->id] = "Restaurant {$incident->business_id} has a negative wallet balance (finance incident {$incident->id}, balance {$incident->detected_balance_minor} paisa). See the finance incident queue.";
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Negative wallet monitoring failed; the other alerts are unaffected.', ['error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        // Meta allowance: SuperAdmin-INTERNAL only for OrderPilot-billed numbers, and evidence-gap problems (unknown billing owner,
        // unresolved WABA timezone, owner change, unreliable classification...). Read-only; never reaches a restaurant.
        try {
            // OBSERVE is enough for these INTERNAL diagnostics (supervised review before any owner communication); OFF reports nothing.
            if (\App\Domain\CommercialBilling\Notifications\NotificationMode::current() !== 'off' && \App\Domain\CommercialBilling\Notifications\MetaAllowanceNoticeDetector::enabled()) {
                // Reuse the scheduled pass's result when it is fresh; otherwise compute it once here.
                $meta = \Illuminate\Support\Facades\Cache::get(\App\Domain\CommercialBilling\Notifications\MetaAllowanceNoticeDetector::DIAGNOSTICS_CACHE_KEY)
                    ?? app(\App\Domain\CommercialBilling\Notifications\MetaAllowanceNoticeDetector::class)->detect(\Carbon\CarbonImmutable::now());
                $problems += ($meta['internal'] ?? []) + ($meta['gaps'] ?? []);
            }
        } catch (\Throwable $e) {
            Log::warning('Meta allowance monitoring failed; the other alerts are unaffected.', ['error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        // Internal AI cost notices (read-only, see AiCostAnomalyMonitor), resolved lazily so constructing this service stays exactly as it
        // was for every other caller (e.g. BusinessIncidentService reads only recipients()). A failure here must never hide other alerts.
        try {
            $problems += app(AiCostAnomalyMonitor::class)->problems();
        } catch (\Throwable $e) {
            Log::warning('AI cost anomaly monitoring failed; the other alerts are unaffected.', ['error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        return $problems;
    }

    /**
     * Mails the problems that are new (not mailed within the cooldown). Returns the codes mailed.
     *
     * @return array<int, string>
     */
    public function notify(bool $dryRun = false): array
    {
        $problems = $this->problems();
        $fresh = [];
        foreach ($problems as $code => $message) {
            if ($dryRun || Cache::add('bot_alert:'.$code, true, now()->addHours(self::COOLDOWN_HOURS))) {
                $fresh[$code] = $message;
            }
        }
        if ($fresh === [] || $dryRun) {
            return array_keys($fresh);
        }

        $recipients = $this->recipients();
        if ($recipients === []) {
            Log::warning('Bot alert: no recipients configured.', ['codes' => array_keys($fresh)]);

            return array_keys($fresh);
        }

        try {
            Mail::to($recipients)->send(new BotAlertMail(array_values($fresh), (string) config('app.env')));
        } catch (\Throwable $e) {
            // The mail itself failing must not hide the problem: forget the cooldown so the next run tries again.
            foreach (array_keys($fresh) as $code) {
                Cache::forget('bot_alert:'.$code);
            }
            Log::error('Bot alert email could not be sent.', ['error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        return array_keys($fresh);
    }

    /** ALERT_EMAILS (comma separated), otherwise every superadmin. */
    public function recipients(): array
    {
        $configured = array_values(array_filter(array_map('trim', explode(',', (string) config('alerts.emails', '')))));
        if ($configured !== []) {
            return $configured;
        }

        return User::where('is_superadmin', true)->pluck('email')->filter()->unique()->values()->all();
    }
}
