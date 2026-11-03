<?php

namespace App\Domain\Agent;

use App\Domain\Agent\Restaurant\OrderDraftService;
use App\Domain\Agent\Restaurant\PaymentReceiptIntake;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * Forgets an old conversation, the way a person would after a quiet half day.
 *
 * - After `agent.kernel.session_idle_hours` without any message (default 6) the conversation starts a new session:
 *   the model no longer sees the older messages, pending questions and the unfinished cart are dropped.
 * - An unfinished order draft expires sooner, after `agent.kernel.draft_idle_hours` (default 3) without a change, so a
 *   "yes" the next morning can never confirm yesterday's cart.
 *
 * Placed orders, the customer, their address and payments are never touched, and the assistant still reads orders from
 * the database whenever the customer asks about them. Running it again for the same message (a retried job) changes
 * nothing: the session marker is already at or after that message, and a draft changed since is not "idle".
 */
class IdleSessionGuard
{
    public const NONE = 'none';

    public const DRAFT_EXPIRED = 'draft_expired';

    public const SESSION_RESET = 'session_reset';

    public function __construct(
        private readonly OrderDraftService $drafts,
        private readonly PaymentReceiptIntake $receipts,
    ) {}

    /** @return self::NONE|self::DRAFT_EXPIRED|self::SESSION_RESET */
    public function apply(Conversation $conversation, Message $inbound): string
    {
        if ($inbound->direction !== 'inbound') {
            return self::NONE;
        }

        $sessionHours = max(0, (int) Config::get('agent.kernel.session_idle_hours', 6));
        $draftHours = max(0, (int) Config::get('agent.kernel.draft_idle_hours', 3));
        $at = $inbound->created_at ?? now();

        if ($sessionHours > 0 && $this->shouldResetSession($conversation, $inbound, $sessionHours)) {
            $this->drafts->resetSession($conversation, $at);
            $this->receipts->clearPending($conversation->fresh());
            Log::info('Agent session reset after a long silence.', ['conversation_id' => (string) $conversation->id, 'idle_hours' => $sessionHours]);

            return self::SESSION_RESET;
        }

        if ($draftHours > 0 && $this->drafts->expireIdleDraft($conversation, Carbon::instance($at)->subHours($draftHours))) {
            Log::info('Agent order draft expired after a long silence.', ['conversation_id' => (string) $conversation->id, 'idle_hours' => $draftHours]);

            return self::DRAFT_EXPIRED;
        }

        return self::NONE;
    }

    private function shouldResetSession(Conversation $conversation, Message $inbound, int $idleHours): bool
    {
        $previous = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('id', '!=', $inbound->id)
            ->where('created_at', '<=', $inbound->created_at)
            ->whereIn('sender_type', ['customer', 'client', 'ai', 'agent'])
            ->where(fn ($q) => $q->whereNull('metadata->is_diagnostic')->orWhere('metadata->is_diagnostic', false))
            ->latest('created_at')
            ->first();

        if ($previous === null || $previous->created_at->diffInMinutes($inbound->created_at, false) < $idleHours * 60) {
            return false;
        }

        // Already reset for this message (a retried job): the marker is at or after the silence ended.
        $started = ($conversation->metadata ?? [])['ai_session_started_at'] ?? null;
        if ($started !== null) {
            try {
                if (Carbon::parse($started)->greaterThanOrEqualTo($previous->created_at->copy()->addMinutes($idleHours * 60))) {
                    return false;
                }
            } catch (\Throwable) {
                // An unreadable marker is treated as "not reset yet".
            }
        }

        return true;
    }
}
