<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Chatbot\DTOs\TurnPreflightResult;
use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Models\AiRun;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ConversationTurnPreflightValidator
{
    /**
     * Validate conversation and connection eligibility prior to AI turn execution.
     */
    public function validate(Conversation $conversation, Message $message): TurnPreflightResult
    {
        // 1. Check AI mode & Blocked state
        if ($conversation->isBlocked() || $conversation->blocked_at !== null) {
            Log::info("Skipping AI: Conversation {$conversation->id} is blocked.");

            return TurnPreflightResult::skip('conversation_blocked');
        }

        if ($conversation->handling_mode !== 'ai') {
            Log::info("Skipping AI: Conversation {$conversation->id} is in '{$conversation->handling_mode}' mode.");

            return TurnPreflightResult::skip('non_ai_handling_mode');
        }

        // 2. Check Business Active & AI enabled
        if (! $conversation->business || ! $conversation->business->is_active) {
            Log::info("Skipping AI: Business {$conversation->business_id} is suspended or inactive.");

            return TurnPreflightResult::skip('business_inactive');
        }

        // 3. Check WhatsApp connection state for non-test conversations
        $connection = null;
        if (! $conversation->isTest()) {
            $targetConnectionId = $message->metadata['connection_id']
                ?? $conversation->metadata['connection_id']
                ?? null;

            if ($targetConnectionId) {
                $connection = WhatsAppConnection::where('business_id', $conversation->business_id)->find($targetConnectionId);
                if (! $connection) {
                    Log::warning("Skipping AI: Target WhatsApp connection {$targetConnectionId} not found for business {$conversation->business_id}.");

                    return TurnPreflightResult::skip('target_connection_not_found');
                }
            } else {
                $connections = WhatsAppConnection::where('business_id', $conversation->business_id)->get();
                if ($connections->isEmpty()) {
                    Log::info("Skipping AI: No WhatsApp connection found for business {$conversation->business_id}.");

                    return TurnPreflightResult::skip('no_whatsapp_connection');
                }
                if ($connections->count() === 1) {
                    $connection = $connections->first();
                } else {
                    Log::warning("Skipping AI: Ambiguous connection ownership for business {$conversation->business_id} with {$connections->count()} connections and no target connection_id.");

                    return TurnPreflightResult::skip('ambiguous_connection_ownership');
                }
            }

            if ($connection->status !== 'connected') {
                Log::info("Skipping AI: WhatsApp connection {$connection->id} for business {$conversation->business_id} is not connected (status: {$connection->status}).");

                return TurnPreflightResult::skip('connection_not_connected');
            }

            if (empty($conversation->metadata['connection_id'])) {
                $convMeta = $conversation->metadata ?? [];
                $convMeta['connection_id'] = (string) $connection->id;
                $conversation->update(['metadata' => $convMeta]);
            }
        }

        if (! $conversation->business->isAiEnabled()) {
            Log::warning("ProcessConversationMessage: Business {$conversation->business_id} has AI disabled/unconfigured. Setting needs_attention and sending fallback.");
            $conversation->update(['ai_status' => 'needs_attention']);

            $existingAlert = Message::where('conversation_id', $conversation->id)
                ->where('sender_type', 'system')
                ->where('metadata->is_system_alert', true)
                ->where('created_at', '>=', now()->subMinutes(15))
                ->exists();

            if (! $existingAlert) {
                $systemAlertMsg = Message::create([
                    'business_id' => $conversation->business_id,
                    'conversation_id' => $conversation->id,
                    'client_message_id' => (string) Str::uuid(),
                    'direction' => 'outbound',
                    'sender_type' => 'system',
                    'content' => '⚠️ SYSTEM ALERT: AI is disabled or unconfigured for this business. Action required by store owner!',
                    'status' => 'sent',
                    'metadata' => [
                        'sender_name' => 'System Alert',
                        'is_system_alert' => true,
                        'error_type' => 'ai_disabled',
                        'source_message_id' => (string) $message->id,
                    ],
                ]);
                event(new MessageCreated($systemAlertMsg));
            }
            event(new ConversationUpdated($conversation));

            return TurnPreflightResult::alertAndFallback(
                'ai_disabled',
                'Maazrat, hamara automated system is waqt unavailable hai. Hamari team jald aap se rabta karegi. 🙏',
                [
                    'error_type' => 'ai_disabled',
                    'source_message_id' => (string) $message->id,
                    'reply_to_message_id' => (string) $message->id,
                ]
            );
        }

        // 4. Prevent duplicate AI run or duplicate reply for this message
        $existingRun = AiRun::where('conversation_id', $conversation->id)
            ->where('message_id', $message->id)
            ->where('status', 'completed')
            ->first();

        $alreadyAnswered = Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->whereIn('sender_type', ['ai', 'agent'])
            ->where(function ($q) use ($message) {
                $q->where('metadata->source_message_id', (string) $message->id)
                    ->orWhere('metadata->reply_to_message_id', (string) $message->id);
            })
            ->exists();

        if ($existingRun || $alreadyAnswered) {
            Log::info("Duplicate AI run/reply skipped for message: {$message->id}");

            return TurnPreflightResult::skip('duplicate_turn');
        }

        return TurnPreflightResult::proceed($connection);
    }
}
