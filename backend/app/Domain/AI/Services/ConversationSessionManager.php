<?php

namespace App\Domain\AI\Services;

use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Message;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ConversationSessionManager
{
    public const RESET_ACKNOWLEDGEMENT = 'Theek hai, naya order shuru karte hain. Kya mangwana chahenge?';

    /**
     * Check if text is an exact normalized reset command.
     * Substring matches are strictly prohibited.
     */
    public static function isResetCommand(?string $text): bool
    {
        if ($text === null) {
            return false;
        }

        $raw = mb_strtolower(trim($text));
        $stripped = trim($raw, " \t\n\r\0\x0B.!?,;:/\\-");

        $exactCommands = [
            '/reset',
            '/reste',
            '/reset-chat',
            '/resetcart',
            '/reset_cart',
            '/clear',
            '/clearcart',
            '/clear_cart',
            'reset',
            'reste',
            'reset chat',
            'reset cart',
            'clear',
            'clear chat',
            'clear cart',
            'start over',
            'new order',
            'fresh order',
        ];

        if (in_array($raw, $exactCommands, true)) {
            return true;
        }

        $normalizedCommands = [
            'reset',
            'reste',
            'reset-chat',
            'reset chat',
            'resetcart',
            'reset_cart',
            'reset cart',
            'clear',
            'clear chat',
            'clearcart',
            'clear_cart',
            'clear cart',
            'start over',
            'new order',
            'fresh order',
        ];

        return in_array($stripped, $normalizedCommands, true);
    }

    /**
     * Handle an explicit reset command.
     * Abandon stale cart, clear pending clarification and session markers,
     * while preserving customer profile, order history, and human takeover mode.
     *
     * @return array{reply: string, intent: string, confidence: float, used_tools: array, tool_traces: array}
     */
    public function handleResetCommand(Conversation $conversation, Message $incomingMessage): array
    {
        DB::transaction(function () use ($conversation) {
            /** @var Conversation|null $locked */
            $locked = Conversation::where('id', $conversation->id)->lockForUpdate()->first();
            if ($locked) {
                $this->performSessionRollover($locked, now());
                $conversation->metadata = $locked->metadata;
            }
        });

        return [
            'reply' => self::RESET_ACKNOWLEDGEMENT,
            'intent' => 'reset_session',
            'confidence' => 1.0,
            'used_tools' => [],
            'tool_traces' => [],
        ];
    }

    /**
     * Ensure the conversation has an active, non-expired AI session.
     * If the customer has been inactive for >= idle timeout (default 24h),
     * roll over the session boundary and expire stale cart/clarification state.
     *
     * @return bool True if a session rollover occurred, false otherwise.
     */
    public function ensureActiveSession(Conversation $conversation, Message $currentMessage, bool $isDiagnosticReadOnly = false): bool
    {
        if ($isDiagnosticReadOnly) {
            return false;
        }

        // Only customer inbound messages define customer activity boundaries
        $isCustomerInbound = $currentMessage->direction === 'inbound'
            && in_array($currentMessage->sender_type, ['customer', 'client'], true);

        if (! $isCustomerInbound) {
            return false;
        }

        return DB::transaction(function () use ($conversation, $currentMessage) {
            /** @var Conversation|null $locked */
            $locked = Conversation::where('id', $conversation->id)->lockForUpdate()->first();
            if (! $locked) {
                return false;
            }

            $idleHours = (int) config('ai.conversation_idle_hours', 24);
            $metadata = $locked->metadata ?? [];
            $sessionStartedAt = isset($metadata['ai_session_started_at'])
                ? Carbon::parse($metadata['ai_session_started_at'])
                : null;

            // Look up previous customer activity (strictly customer messages, ignoring system/outbound)
            /** @var Message|null $previousCustomerMessage */
            $previousCustomerMessage = Message::where('conversation_id', $locked->id)
                ->where('id', '!=', $currentMessage->id)
                ->where('direction', 'inbound')
                ->whereIn('sender_type', ['customer', 'client'])
                ->where('created_at', '<=', $currentMessage->created_at)
                ->latest('created_at')
                ->first();

            $shouldRollover = false;

            if ($previousCustomerMessage) {
                $diffHours = $previousCustomerMessage->created_at->diffInHours($currentMessage->created_at, false);
                if ($diffHours >= $idleHours) {
                    // Idempotency check: if sessionStartedAt was already set for this new message period, skip duplicate rollover
                    if (! $sessionStartedAt || $sessionStartedAt->lt($currentMessage->created_at->copy()->subMinutes(1))) {
                        $shouldRollover = true;
                    }
                }
            } elseif (! $sessionStartedAt) {
                // First-time session initialization
                $metadata['ai_session_started_at'] = $currentMessage->created_at->toIso8601String();
                $locked->metadata = $metadata;
                $locked->save();
                $conversation->metadata = $metadata;

                return false;
            }

            if ($shouldRollover) {
                $this->performSessionRollover($locked, $currentMessage->created_at);
                $conversation->metadata = $locked->metadata;

                return true;
            }

            // If sessionStartedAt was missing but previous message was recent, initialize to previous message time
            if (! $sessionStartedAt && $previousCustomerMessage) {
                $metadata['ai_session_started_at'] = $previousCustomerMessage->created_at->toIso8601String();
                $locked->metadata = $metadata;
                $locked->save();
                $conversation->metadata = $metadata;
            }

            return false;
        });
    }

    /**
     * Perform the session rollover:
     * 1. Abandon active carts using the canonical schema status ('abandoned')
     * 2. Clear ephemeral metadata (pending clarification, greeting, session fulfillment/address overrides)
     * 3. Update session markers (ai_session_started_at, ai_context_reset_at)
     * Placed orders and customer records are NEVER deleted or modified.
     */
    public function performSessionRollover(Conversation $conversation, ?Carbon $timestamp = null): void
    {
        $ts = $timestamp ?? now();
        $iso = $ts->toIso8601String();

        // 1. Abandon active carts for this conversation
        $activeCarts = Cart::where('business_id', $conversation->business_id)
            ->where('conversation_id', $conversation->id)
            ->where('status', 'active')
            ->get();

        foreach ($activeCarts as $cart) {
            $cart->update([
                'status' => 'abandoned',
                'version' => $cart->version + 1,
            ]);
        }

        // 2. Clear ephemeral session metadata
        $metadata = $conversation->metadata ?? [];
        $metadata['ai_session_started_at'] = $iso;
        $metadata['ai_context_reset_at'] = $iso;

        unset($metadata['pending_clarification']);
        unset($metadata['pending_order_plan']);
        unset($metadata['pending_order_confirmation']);
        unset($metadata['greeted_at']);
        unset($metadata['fulfillment_type']);
        unset($metadata['delivery_address']);
        unset($metadata['delivery_address_state']);
        unset($metadata['payment_method']);

        $conversation->metadata = $metadata;
        $conversation->save();

        Log::info('Conversation AI session rolled over', [
            'conversation_id' => $conversation->id,
            'session_started_at' => $iso,
            'abandoned_carts_count' => $activeCarts->count(),
        ]);
    }

    /**
     * Get the current session start timestamp for a conversation.
     */
    public function getSessionStartedAt(Conversation $conversation): ?Carbon
    {
        $metadata = $conversation->metadata ?? [];
        if (! empty($metadata['ai_session_started_at'])) {
            try {
                return Carbon::parse($metadata['ai_session_started_at']);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }
}
