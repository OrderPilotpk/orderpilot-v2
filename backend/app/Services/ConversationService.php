<?php

namespace App\Services;

use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Jobs\ProcessConversationMessage;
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

    public function createTestConversation(string $businessId): Conversation
    {
        $testCustomer = Customer::firstOrCreate(
            [
                'business_id' => $businessId,
                'phone' => 'TEST-001',
            ],
            [
                'name' => 'Test Customer',
                'whatsapp_jid' => 'test_customer@test.local',
                'notes' => 'Inbox Test Environment',
            ]
        );

        $conversation = Conversation::create([
            'business_id' => $businessId,
            'customer_id' => $testCustomer->id,
            'channel' => 'test',
            'remote_jid' => 'test_customer@test.local',
            'canonical_reply_jid' => 'test_customer@test.local',
            'status' => 'open',
            'handling_mode' => 'ai',
            'ai_status' => 'normal',
            'unread_count' => 0,
            'last_message_at' => now(),
            'last_message_preview' => 'Test conversation started',
            'metadata' => [
                'transport' => 'test',
                'is_test' => true,
            ],
        ]);

        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function simulateCustomerMessage(
        Conversation $conversation,
        string $content = '',
        $imageFile = null,
        ?string $imageBase64 = null
    ): Message {
        // Defense in depth: Never allow customer simulation on a real customer conversation
        if (! $conversation->isTest()) {
            throw new \DomainException('Customer simulation is strictly restricted to test conversations.');
        }

        $businessId = $conversation->business_id;
        $clientMessageId = 'msg_' . (string) Str::uuid();

        $metadata = [
            'sender_name' => 'Test Customer',
            'push_name' => 'Test Customer',
            'transport' => 'test',
            'simulated' => true,
            'is_test' => true,
            'simulated_at' => now()->toIso8601String(),
        ];

        $messageType = 'text';

        if ($imageFile) {
            $receiptDir = storage_path('app/public/payment_receipts');
            if (!file_exists($receiptDir)) {
                mkdir($receiptDir, 0755, true);
            }
            $ext = $imageFile->getClientOriginalExtension() ?: 'jpg';
            $fileName = "receipt_{$businessId}_" . time() . '_' . Str::random(6) . '.' . $ext;
            $imageFile->move($receiptDir, $fileName);

            $metadata['media_path'] = "payment_receipts/{$fileName}";
            $metadata['media_url'] = "/storage/payment_receipts/{$fileName}";
            $messageType = 'image';
            if (empty($content)) {
                $content = 'Payment receipt image uploaded';
            }
        } elseif ($imageBase64) {
            $imageBytes = base64_decode(preg_replace('#^data:image/\w+;base64,#i', '', $imageBase64));
            $receiptDir = storage_path('app/public/payment_receipts');
            if (!file_exists($receiptDir)) {
                mkdir($receiptDir, 0755, true);
            }
            $fileName = "receipt_{$businessId}_" . time() . '_' . Str::random(6) . '.jpg';
            file_put_contents("{$receiptDir}/{$fileName}", $imageBytes);

            $metadata['media_path'] = "payment_receipts/{$fileName}";
            $metadata['media_url'] = "/storage/payment_receipts/{$fileName}";
            $messageType = 'image';
            if (empty($content)) {
                $content = 'Payment receipt image uploaded';
            }
        }

        $message = Message::create([
            'business_id' => $businessId,
            'conversation_id' => $conversation->id,
            'client_message_id' => $clientMessageId,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => $content,
            'message_type' => $messageType,
            'status' => 'delivered',
            'metadata' => $metadata,
        ]);

        $conversation->update([
            'unread_count' => $conversation->unread_count + 1,
            'last_message_preview' => Str::limit($content, 120),
            'last_message_at' => now(),
        ]);

        event(new MessageCreated($message));
        event(new ConversationUpdated($conversation));

        // Dispatch real AI & order processing pipeline
        ProcessConversationMessage::dispatch($conversation->id, $message->id);

        return $message;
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
            'status' => $conversation->isTest() ? 'sent' : 'queued',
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

        // Dispatch outbound sending job ONLY for real WhatsApp conversations
        if (!$conversation->isTest()) {
            $target = $conversation->canonical_reply_jid
                ?: $conversation->remote_jid
                ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone) . '@s.whatsapp.net') : null);

            if ($target) {
                SendWhatsAppMessage::dispatch($businessId, (string)$target, $content, [
                    'client_message_id' => $clientMessageId,
                    'to_jid' => (string)$target,
                ]);
            }
        }

        event(new MessageCreated($message));
        event(new ConversationUpdated($conversation));

        return $message;
    }

    public function takeover(Conversation $conversation): Conversation
    {
        $conversation->update([
            'handling_mode' => 'human',
            'ai_status' => 'normal',
        ]);

        $this->recordInternalEvent($conversation, 'Restaurant team took over this conversation');

        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function returnToAi(Conversation $conversation): Conversation
    {
        $conversation->update([
            'handling_mode' => 'ai',
            'ai_status' => 'normal',
        ]);

        $this->recordInternalEvent($conversation, 'Restaurant team returned conversation to AI');

        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function pauseAi(Conversation $conversation): Conversation
    {
        $conversation->update([
            'handling_mode' => 'ai_paused',
        ]);

        $this->recordInternalEvent($conversation, 'AI paused by restaurant team');

        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function resumeAi(Conversation $conversation): Conversation
    {
        $conversation->update([
            'handling_mode' => 'ai',
            'ai_status' => 'normal',
        ]);

        $this->recordInternalEvent($conversation, 'AI resumed handling this conversation');

        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function toggleTakeover(Conversation $conversation, bool $takeover): Conversation
    {
        return $takeover ? $this->takeover($conversation) : $this->returnToAi($conversation);
    }

    protected function recordInternalEvent(Conversation $conversation, string $eventText): Message
    {
        $message = Message::create([
            'business_id' => $conversation->business_id,
            'conversation_id' => $conversation->id,
            'client_message_id' => 'sys_' . (string) Str::uuid(),
            'direction' => 'outbound',
            'sender_type' => 'system',
            'content' => $eventText,
            'message_type' => 'system_event',
            'status' => 'sent',
            'metadata' => [
                'is_internal' => true,
                'is_system_event' => true,
                'sender_name' => 'System',
            ],
        ]);

        event(new MessageCreated($message));

        return $message;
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
        $isTest = $conv->isTest();

        $messages = $conv->messages->sortBy('created_at')->values()->map(function (Message $m) {
            $sender = $m->direction === 'inbound'
                ? 'customer'
                : ($m->sender_type === 'system' ? 'system' : ($m->sender_type === 'operator' ? 'operator' : 'ai'));

            $isSystemEvent = $m->message_type === 'system_event' || !empty($m->metadata['is_system_event']);

            $voiceFilePath = $m->metadata['voice_file_path'] ?? null;
            $audioBase64 = $m->metadata['audio_base64'] ?? null;
            $mediaUrl = null;

            if (!empty($voiceFilePath) && file_exists($voiceFilePath)) {
                $mediaUrl = asset('storage/voice_notes/' . basename($voiceFilePath));
            } elseif (!empty($audioBase64)) {
                $mediaUrl = 'data:audio/ogg;base64,' . $audioBase64;
            } elseif ($m->message_type === 'image' || $m->message_type === 'document') {
                $mediaUrl = $m->metadata['media_url'] ?? (str_starts_with($m->content, 'http') ? $m->content : null);
            } else {
                $mediaUrl = $m->metadata['media_url'] ?? null;
            }

            return [
                'id' => $m->id,
                'conversationId' => $m->conversation_id,
                'sender' => $sender,
                'senderName' => $m->metadata['sender_name'] ?? ($m->direction === 'inbound' ? ($m->metadata['push_name'] ?? 'Customer') : ($isSystemEvent ? 'System' : 'OrderPilot')),
                'content' => $m->content,
                'messageType' => $m->message_type,
                'mediaUrl' => $mediaUrl,
                'timestamp' => $m->created_at->format('h:i A'),
                'createdAt' => $m->created_at->toIso8601String(),
                'status' => in_array($m->status, ['queued', 'sent', 'delivered', 'read', 'failed', 'received']) ? $m->status : ($m->status ?: 'sent'),
                'isSystemAlert' => ($m->sender_type === 'system' || !empty($m->metadata['is_system_alert'])) && !$isSystemEvent,
                'isSystemEvent' => $isSystemEvent,
            ];
        });

        return [
            'id' => $conv->id,
            'customerId' => $customer?->id ?? 'test_customer',
            'customerName' => $customer?->name ?? 'Test Customer',
            'area' => $customer?->delivery_area ?? $customer?->area ?? ($isTest ? 'Test Mode' : null),
            'unreadCount' => $conv->unread_count,

            'lastMessage' => $conv->last_message_preview ?? ($conv->messages->last()?->content ?? ''),
            'lastMessageTime' => $conv->last_message_at ? $conv->last_message_at->diffForHumans() : 'Recently',
            'handlingMode' => $conv->handling_mode,
            'isAiHandled' => $conv->handling_mode === 'ai',
            'isAiPaused' => $conv->handling_mode === 'ai_paused',
            'isTakeoverActive' => $conv->handling_mode === 'human',
            'aiStatus' => $conv->ai_status ?? 'normal',
            'tags' => $isTest ? ['Test Mode'] : ['WhatsApp'],
            'isTest' => $isTest,
            'messages' => $messages->values()->all(),
        ];
    }
}
