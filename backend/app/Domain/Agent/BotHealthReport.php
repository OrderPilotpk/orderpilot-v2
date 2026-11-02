<?php

namespace App\Domain\Agent;

use App\Models\AiProviderCall;
use App\Models\AiRun;
use App\Models\Conversation;
use App\Models\Message;

/**
 * A plain answer to "is the bot healthy right now?" from data the system already records: how many bot turns
 * ran and how many failed, how slow they were, whether Bedrock throttled us, which chats were flagged for staff
 * and how many safety notices (rate limit, daily budget, job failure) went out.
 */
class BotHealthReport
{
    /** Failed share of bot turns above which the status is "alert" (needs at least 20 turns). */
    public const ALERT_FAILURE_RATE = 0.05;

    public const NOTICE_TYPES = ['job_failed', 'rate_limited', 'daily_budget_reached', 'closed_hours_notice'];

    /** @return array<string, mixed> */
    public function build(int $hours = 24): array
    {
        $hours = max(1, min($hours, 24 * 14));
        $since = now()->subHours($hours);

        $runs = AiRun::withoutGlobalScopes()->where('created_at', '>=', $since);
        $total = (clone $runs)->count();
        $failed = (clone $runs)->where('status', 'failed')->count();
        $stuck = AiRun::withoutGlobalScopes()->where('status', 'running')->where('created_at', '<', now()->subMinutes(10))->count();
        $latencies = (clone $runs)->where('status', 'completed')->whereNotNull('latency_ms')->orderBy('latency_ms')->pluck('latency_ms')->all();

        $calls = AiProviderCall::withoutGlobalScopes()->where('created_at', '>=', $since);
        $failedCalls = (clone $calls)->where('status', AiProviderCall::STATUS_FAILED);
        $byError = (clone $failedCalls)->selectRaw('provider_error_code, count(*) as n')->groupBy('provider_error_code')->orderByDesc('n')->limit(5)->pluck('n', 'provider_error_code')->all();
        $throttled = (clone $failedCalls)->where(fn ($q) => $q->whereIn('provider_error_code', ['ThrottlingException', 'TooManyRequestsException'])->orWhere('http_status', 429))->count();

        $flagged = Conversation::withoutGlobalScopes()->where('ai_status', 'needs_attention')->where('updated_at', '>=', $since);
        $notices = [];
        foreach (self::NOTICE_TYPES as $type) {
            $notices[$type] = Message::withoutGlobalScopes()->where('created_at', '>=', $since)->where('metadata->error_type', $type)->count();
        }

        $failureRate = $total > 0 ? round($failed / $total, 4) : 0.0;
        $status = 'ok';
        if ($stuck > 0 || $throttled > 0) {
            $status = 'warn';
        }
        if ($total >= 20 && $failureRate > self::ALERT_FAILURE_RATE) {
            $status = 'alert';
        }

        return [
            'window_hours' => $hours,
            'generated_at' => now()->toIso8601String(),
            'status' => $status,
            'turns' => [
                'total' => $total,
                'failed' => $failed,
                'failure_rate' => $failureRate,
                'stuck_running' => $stuck,
                'latency_ms' => [
                    'avg' => $latencies === [] ? null : (int) round(array_sum($latencies) / count($latencies)),
                    'p95' => $latencies === [] ? null : (int) $latencies[(int) floor((count($latencies) - 1) * 0.95)],
                ],
            ],
            'provider' => [
                'calls' => (clone $calls)->count(),
                'failed' => (clone $failedCalls)->count(),
                'throttled' => $throttled,
                'failures_by_error_code' => $byError,
            ],
            'chats_needing_staff' => (clone $flagged)->count(),
            'outbound_messages_failed' => Message::withoutGlobalScopes()->where('direction', 'outbound')->where('status', 'failed')->where('created_at', '>=', $since)->count(),
            'notices_sent' => $notices,
        ];
    }
}
