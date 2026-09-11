<?php

namespace App\Jobs;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Models\AiRun;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProcessConversationMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public string $conversationId,
        public string $messageId
    ) {}

    public function handle(ChatbotEngine $engine): void
    {
        $lockKey = "lock:conversation:{$this->conversationId}";

        // Use atomic lock to serialize messages per conversation
        Cache::lock($lockKey, 35)->block(15, function () use ($engine) {
            $conversation = Conversation::with(['business', 'customer'])->find($this->conversationId);
            $message = Message::find($this->messageId);

            if (!$conversation || !$message) {
                Log::warning("ProcessConversationMessage aborted: Conversation or message not found", [
                    'conversation_id' => $this->conversationId,
                    'message_id' => $this->messageId,
                ]);
                return;
            }

            // 1. Check AI mode
            if ($conversation->handling_mode !== 'ai') {
                Log::info("Skipping AI: Conversation {$conversation->id} is in '{$conversation->handling_mode}' mode.");
                return;
            }

            // 2. Check Business AI enabled
            if (!$conversation->business->isAiEnabled()) {
                Log::info("Skipping AI: Business {$conversation->business_id} has AI disabled.");
                return;
            }

            // 3. Prevent duplicate AI run for this message
            $existingRun = AiRun::where('conversation_id', $conversation->id)
                ->where('message_id', $message->id)
                ->where('status', 'completed')
                ->first();

            if ($existingRun) {
                Log::info("Duplicate AI run skipped for message: {$message->id}");
                return;
            }

            // 4. Call Chatbot Engine (n8n + Gemini)
            $result = $engine->respond($conversation, $message);

            if (empty($result['success']) || empty($result['reply'])) {
                Log::warning("AI response failed or empty for conversation {$conversation->id}", [
                    'error' => $result['error'] ?? 'unknown',
                ]);
                $conversation->update(['ai_status' => 'needs_attention']);
                event(new \App\Events\ConversationUpdated($conversation));
                return;
            }

            // 5. Handle Human Takeover / Attention
            if (!empty($result['handoff_required'])) {
                $conversation->update(['ai_status' => 'needs_attention']);
                event(new ConversationUpdated($conversation));
            }

            // 6. Save Outbound AI Message
            $clientMessageId = (string) Str::uuid();
            $aiMessage = Message::create([
                'business_id' => $conversation->business_id,
                'conversation_id' => $conversation->id,
                'client_message_id' => $clientMessageId,
                'direction' => 'outbound',
                'sender_type' => 'ai',
                'content' => $result['reply'],
                'status' => 'queued',
                'metadata' => [
                    'request_id' => $result['request_id'] ?? null,
                    'intent' => $result['intent'] ?? null,
                    'confidence' => $result['confidence'] ?? null,
                    'used_tools' => $result['used_tools'] ?? [],
                ],
            ]);

            // 7. Update Conversation Preview
            $conversation->update([
                'last_message_preview' => Str::limit($result['reply'], 120),
                'last_message_at' => now(),
            ]);

            // 8. Realtime Broadcasts
            event(new MessageCreated($aiMessage));
            event(new ConversationUpdated($conversation));

            // 9. Dispatch WhatsApp Outbound Delivery
            $target = $conversation->canonical_reply_jid
                ?: $conversation->remote_jid
                ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone) . '@s.whatsapp.net') : null);

            if ($target) {
                SendWhatsAppMessage::dispatch(
                    $conversation->business_id,
                    (string)$target,
                    $result['reply'],
                    [
                        'client_message_id' => $clientMessageId,
                        'to_jid' => (string)$target,
                    ]
                );
            }
        });
    }
}
