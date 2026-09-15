<?php

namespace App\Services;

use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

class ConversationService
{
    public function getConversations(): Collection
    {
        return Conversation::with(['customer', 'messages' => fn ($q) => $q->latest()->limit(50)])
            ->orderByDesc('last_message_at')
            ->get();
    }

    public function getConversation(string $id): Conversation
    {
        return Conversation::with(['customer', 'messages' => fn ($q) => $q->orderBy('created_at')])
            ->findOrFail($id);
    }

    public function sendMessage(Conversation $conversation, string $content, string $sender = 'operator'): Message
    {
        $businessId = $conversation->business_id;
        $clientMessageId = 'msg_' . (string) Str::uuid();

        // Persist message record
        $message = Message::create([
            'business_id' => $businessId,
            'conversation_id' => $conversation->id,
            'client_message_id' => $clientMessageId,
            'direction' => 'outbound',
            'sender_type' => $sender === 'operator' ? 'operator' : 'ai',
            'content' => $content,
            'message_type' => 'text',
            'status' => 'queued',
            'metadata' => [
                'sender_name' => $sender === 'operator' ? 'Staff Operator' : 'OrderPilot AI',
            ],
        ]);

        // Update conversation summary & clear attention flag if staff operator responds
        $conversation->update([
            'ai_status' => 'normal',
            'last_message_preview' => Str::limit($content, 120),
            'last_message_at' => now(),
        ]);

        // Dispatch outbound sending job
        $target = $conversation->canonical_reply_jid
            ?: $conversation->remote_jid
            ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
            ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone) . '@s.whatsapp.net') : null);

        SendWhatsAppMessage::dispatch($businessId, (string)$target, $content, [
            'client_message_id' => $clientMessageId,
            'to_jid' => (string)$target,
        ]);

        event(new MessageCreated($message));
        event(new ConversationUpdated($conversation));

        return $message;
    }

    public function toggleTakeover(Conversation $conversation, bool $takeover): Conversation
    {
        $conversation->update([
            'handling_mode' => $takeover ? 'human' : 'ai',
            'ai_status' => 'normal',
        ]);

        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function markAsRead(Conversation $conversation): Conversation
    {
        $conversation->update(['unread_count' => 0]);
        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    /**
     * Map model to frontend Conversation contract shape
     */
    public function formatForFrontend(Conversation $conv): array
    {
        $customer = $conv->customer;

        $messages = $conv->messages->map(function (Message $m) {
            $sender = $m->direction === 'inbound'
                ? 'customer'
                : ($m->sender_type === 'system' ? 'system' : ($m->sender_type === 'operator' ? 'operator' : 'ai'));

            $voiceFilePath = $m->metadata['voice_file_path'] ?? null;
            $audioBase64 = $m->metadata['audio_base64'] ?? null;
            $mediaUrl = null;

            if (!empty($voiceFilePath) && file_exists($voiceFilePath)) {
                $mediaUrl = asset('storage/voice_notes/' . basename($voiceFilePath));
            } elseif (!empty($audioBase64)) {
                $mediaUrl = 'data:audio/ogg;base64,' . $audioBase64;
            } elseif ($m->message_type === 'image' || $m->message_type === 'document') {
                $mediaUrl = $m->metadata['media_url'] ?? (str_starts_with($m->content, 'http') ? $m->content : null);
            }

            return [
                'id' => $m->id,
                'conversationId' => $m->conversation_id,
                'sender' => $sender,
                'senderName' => $m->metadata['sender_name'] ?? ($m->direction === 'inbound' ? ($m->metadata['push_name'] ?? 'Customer') : 'OrderPilot'),
                'content' => $m->content,
                'timestamp' => $m->created_at->format('h:i A'),
                'status' => in_array($m->status, ['sent', 'delivered', 'read']) ? $m->status : 'sent',
                'isSystemAlert' => $m->sender_type === 'system' || !empty($m->metadata['is_system_alert']),
                'messageType' => $m->message_type,
                'mediaUrl' => $mediaUrl,
            ];
        });

        return [
            'id' => $conv->id,
            'customerId' => $customer->id,
            'customerName' => $customer->name,
            'customerPhone' => $customer->phone,
            'area' => $customer->notes ?? 'General',
            'unreadCount' => $conv->unread_count,
            'lastMessage' => $conv->last_message_preview ?? ($conv->messages->last()?->content ?? ''),
            'lastMessageTime' => $conv->last_message_at ? $conv->last_message_at->diffForHumans() : 'Recently',
            'isAiHandled' => $conv->handling_mode === 'ai',
            'isTakeoverActive' => $conv->handling_mode === 'human',
            'aiStatus' => $conv->ai_status ?? 'normal',
            'tags' => ['WhatsApp'],
            'messages' => $messages->values()->all(),
        ];
    }
}
