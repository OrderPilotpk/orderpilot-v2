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
                $errorMsg = $result['error'] ?? 'unknown_error';
                $isQuotaError = str_contains(strtolower($errorMsg), '429') ||
                                str_contains(strtolower($errorMsg), 'quota') ||
                                str_contains(strtolower($errorMsg), 'resource_exhausted') ||
                                str_contains(strtolower($errorMsg), 'rate limit');

                if ($isQuotaError) {
                    Log::critical("CRITICAL: GEMINI API QUOTA EXCEEDED [Business ID: {$conversation->business_id}] [Conversation ID: {$conversation->id}]: {$errorMsg}");
                } else {
                    Log::error("AI response failed for conversation {$conversation->id}: {$errorMsg}");
                }

                $conversation->update(['ai_status' => 'needs_attention']);
                event(new ConversationUpdated($conversation));

                // Dispatch informative fallback notification to WhatsApp so customer & store owner know what happened
                $fallbackReply = $isQuotaError
                    ? "⚠️ Maazrat, AI system ki daily API quota/limit temporary full ho gayi hai. Aapka message receive ho gaya hai aur hamara staff jald aapse rabta karega! 🙏"
                    : "Maazrat, thora technical issue aaya hai. Hamara staff member abhi aapse rabta karega. Please thora wait kijiye. 🙏";

                $fallbackClientMsgId = (string) Str::uuid();
                $fallbackMessage = Message::create([
                    'business_id' => $conversation->business_id,
                    'conversation_id' => $conversation->id,
                    'client_message_id' => $fallbackClientMsgId,
                    'direction' => 'outbound',
                    'sender_type' => 'ai',
                    'content' => $fallbackReply,
                    'status' => 'queued',
                    'metadata' => [
                        'error_type' => $isQuotaError ? 'quota_exceeded' : 'ai_failure',
                        'raw_error' => $errorMsg,
                    ],
                ]);

                $conversation->update([
                    'last_message_preview' => Str::limit($fallbackReply, 120),
                    'last_message_at' => now(),
                ]);

                event(new MessageCreated($fallbackMessage));

                $target = $conversation->canonical_reply_jid
                    ?: $conversation->remote_jid
                    ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                    ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone) . '@s.whatsapp.net') : null);

                if ($target) {
                    SendWhatsAppMessage::dispatch(
                        $conversation->business_id,
                        (string)$target,
                        $fallbackReply,
                        [
                            'client_message_id' => $fallbackClientMsgId,
                            'to_jid' => (string)$target,
                        ]
                    );
                }

                return;
            }

            // 5. Handle Human Takeover / Attention
            if (!empty($result['handoff_required'])) {
                $conversation->update(['ai_status' => 'needs_attention']);
                event(new ConversationUpdated($conversation));
            }

            // 6. Inspect tool traces for menu flyer media
            $flyerImages = [];
            if (!empty($result['tool_traces'])) {
                foreach ($result['tool_traces'] as $trace) {
                    if (($trace['tool'] ?? '') === 'Browse_Catalog') {
                        $resData = $trace['result'] ?? [];
                        if (!empty($resData['has_flyer_images']) && !empty($resData['flyer_images'])) {
                            $flyerImages = $resData['flyer_images'];
                        }
                    }
                }
            }

            // Clean reply text if flyer images are present to strip raw URLs
            $replyText = $result['reply'];
            if (!empty($flyerImages)) {
                $replyText = preg_replace('/https?:\/\/[^\s]+/', '', $replyText);
                $replyText = trim(preg_replace('/\n\s*\n/', "\n", $replyText));
                if (empty($replyText)) {
                    $replyText = "Yeh raha hamara menu! 📜";
                }
            }

            // Save Outbound AI Text Message
            $clientMessageId = (string) Str::uuid();
            $aiMessage = Message::create([
                'business_id' => $conversation->business_id,
                'conversation_id' => $conversation->id,
                'client_message_id' => $clientMessageId,
                'direction' => 'outbound',
                'sender_type' => 'ai',
                'content' => $replyText,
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
                'last_message_preview' => Str::limit($replyText, 120),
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
                // Send text message
                SendWhatsAppMessage::dispatch(
                    $conversation->business_id,
                    (string)$target,
                    $replyText,
                    [
                        'client_message_id' => $clientMessageId,
                        'to_jid' => (string)$target,
                    ]
                );

                // Send flyer image media messages directly via WhatsApp
                foreach ($flyerImages as $flyer) {
                    $mediaUrl = $flyer['url'] ?? null;
                    if (!$mediaUrl) continue;

                    $mediaClientMsgId = (string) Str::uuid();
                    $mediaMsg = Message::create([
                        'business_id' => $conversation->business_id,
                        'conversation_id' => $conversation->id,
                        'client_message_id' => $mediaClientMsgId,
                        'direction' => 'outbound',
                        'sender_type' => 'ai',
                        'message_type' => 'image',
                        'content' => $mediaUrl,
                        'status' => 'queued',
                        'metadata' => [
                            'media_url' => $mediaUrl,
                            'mime_type' => $flyer['mime_type'] ?? 'image/jpeg',
                        ],
                    ]);

                    event(new MessageCreated($mediaMsg));

                    SendWhatsAppMessage::dispatch(
                        $conversation->business_id,
                        (string)$target,
                        '',
                        [
                            'client_message_id' => $mediaClientMsgId,
                            'to_jid' => (string)$target,
                            'media_url' => $mediaUrl,
                            'media_type' => $flyer['mime_type'] ?? 'image/jpeg',
                        ]
                    );
                }
            }
        });
    }
}
