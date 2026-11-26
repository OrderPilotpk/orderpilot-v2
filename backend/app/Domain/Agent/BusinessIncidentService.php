<?php

namespace App\Domain\Agent;

use App\Mail\BotAlertMail;
use App\Models\Business;
use App\Models\BusinessIncident;
use App\Services\SensitiveDataRedactor;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Remembers which restaurant has which problem so the platform owner sees it on the SuperAdmin screen and is emailed
 * about it straight away, instead of the restaurant discovering it first. The restaurant itself only ever sees a
 * generic message; the technical detail lives here.
 */
class BusinessIncidentService
{
    public const KIND_AI_ERROR = 'ai_error';

    public const KIND_AI_QUOTA = 'ai_quota';

    public const KIND_AI_DISABLED = 'ai_disabled';

    public const KIND_JOB_FAILED = 'job_failed';

    public const KIND_WALLET_SETTLEMENT = 'wallet_settlement';

    public const KIND_WALLET_INTEGRITY = 'wallet_integrity';

    /** Kinds that a successful bot answer proves are gone. */
    public const BOT_KINDS = [self::KIND_AI_ERROR, self::KIND_AI_QUOTA, self::KIND_JOB_FAILED];

    /** The same problem for the same restaurant is mailed again only after this many minutes. */
    public const MAIL_COOLDOWN_MINUTES = 60;

    private const TITLES = [
        self::KIND_AI_ERROR => 'The bot could not answer a customer (AI error)',
        self::KIND_AI_QUOTA => 'The bot is hitting the AI usage limit',
        self::KIND_AI_DISABLED => 'The bot is switched off or not set up',
        self::KIND_JOB_FAILED => 'A customer message could not be processed',
        self::KIND_WALLET_SETTLEMENT => 'An order commission could not be collected from the wallet',
        self::KIND_WALLET_INTEGRITY => 'The wallet balance does not match its ledger',
    ];

    public static function title(string $kind): string
    {
        return self::TITLES[$kind] ?? $kind;
    }

    /** Records (or counts up) an open problem and emails the owner when it is new. Never throws. */
    public function record(string $businessId, string $kind, ?string $detail = null, ?string $conversationId = null): ?BusinessIncident
    {
        try {
            $detail = $detail !== null ? mb_substr(SensitiveDataRedactor::redact($detail), 0, 2000) : null;

            $incident = BusinessIncident::where('business_id', $businessId)->where('kind', $kind)->whereNull('resolved_at')->first();
            if ($incident) {
                $incident->update([
                    'occurrences' => $incident->occurrences + 1,
                    'last_seen_at' => now(),
                    'technical_detail' => $detail ?? $incident->technical_detail,
                    'conversation_id' => $conversationId ?? $incident->conversation_id,
                ]);
            } else {
                $incident = BusinessIncident::create([
                    'business_id' => $businessId,
                    'conversation_id' => $conversationId,
                    'kind' => $kind,
                    'summary' => self::title($kind),
                    'technical_detail' => $detail,
                    'first_seen_at' => now(),
                    'last_seen_at' => now(),
                ]);
            }

            $this->mailIfDue($incident);

            return $incident;
        } catch (Throwable $e) {
            Log::error('Business incident could not be recorded.', ['business_id' => $businessId, 'kind' => $kind, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    /** The problem is gone (for example the bot answered again): closes the open ones of these kinds. */
    public function resolve(string $businessId, array $kinds, string $by = 'auto'): int
    {
        try {
            return BusinessIncident::where('business_id', $businessId)
                ->whereIn('kind', $kinds)
                ->whereNull('resolved_at')
                ->update(['resolved_at' => now(), 'resolved_by' => $by]);
        } catch (Throwable) {
            return 0;
        }
    }

    private function mailIfDue(BusinessIncident $incident): void
    {
        if (! config('alerts.enabled')) {
            return;
        }
        if ($incident->last_notified_at && $incident->last_notified_at->gt(now()->subMinutes(self::MAIL_COOLDOWN_MINUTES))) {
            return;
        }

        $recipients = app(BotAlertService::class)->recipients();
        if ($recipients === []) {
            Log::warning('Business incident: no alert recipients configured.', ['kind' => $incident->kind]);

            return;
        }

        $name = Business::withoutGlobalScopes()->whereKey($incident->business_id)->value('name') ?? $incident->business_id;
        $line = "{$name}: {$incident->summary}. Seen {$incident->occurrences} time(s) since ".$incident->first_seen_at->format('d M H:i').' UTC.'
            .($incident->technical_detail ? ' Detail: '.mb_substr($incident->technical_detail, 0, 300) : '')
            .' See SuperAdmin > Business Issues.';

        try {
            Mail::to($recipients)->send(new BotAlertMail([$line], (string) config('app.env')));
            $incident->update(['last_notified_at' => now()]);
        } catch (Throwable $e) {
            Log::error('Business incident email could not be sent.', ['error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }
}
