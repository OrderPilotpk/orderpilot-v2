<?php

namespace App\Services;

use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Events\WhatsAppConnectionUpdated;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppGatewayEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class GatewayEventProcessor
{
    public function process(array $event): array
    {
        $eventId = $event['event_id'];
        $eventType = $event['event_type'];
        $sessionId = $event['session_id'];
        $payload = $event['payload'] ?? [];

        // 1. Resolve Connection & Business
        $connection = WhatsAppConnection::where('session_id', $sessionId)
            ->orWhere('business_id', $sessionId)
            ->first();

        if (!$connection) {
            Log::warning("Gateway event for unknown session: {$sessionId}");
            return ['status' => 'ignored', 'reason' => 'unknown_session'];
        }

        $businessId = $connection->business_id;

        // 2. Check Event Idempotency
        $existingEvent = WhatsAppGatewayEvent::where('business_id', $businessId)
            ->where('gateway_message_id', $eventId)
            ->first();

        if ($existingEvent) {
            Log::info("Duplicate gateway event ignored: {$eventId}");
            return ['status' => 'duplicate_ignored'];
        }

        // Defensive check for message.status events before writes (Requirement 9)
        if ($eventType === 'message.status') {
            $whatsappMessageId = $payload['whatsapp_message_id'] ?? null;
            $incomingStatus = $payload['status'] ?? null;

            if (!$whatsappMessageId || !$incomingStatus) {
                return ['status' => 'ignored', 'reason' => 'invalid_status_payload'];
            }

            $message = Message::where('business_id', $businessId)
                ->where('whatsapp_message_id', $whatsappMessageId)
                ->first();

            if (!$message) {
                // If message is not found, ignore without writes
                return ['status' => 'ignored', 'reason' => 'unknown_message'];
            }

            if ($this->isBackwardStatusTransition($message->status, $incomingStatus)) {
                // If incoming status equals existing status or is backward transition, ignore without writes
                return ['status' => 'ignored', 'reason' => 'backward_or_identical_status'];
            }
        }

        // Record gateway event
        $audit = WhatsAppGatewayEvent::create([
            'business_id' => $businessId,
            'event_type' => $eventType,
            'gateway_message_id' => $eventId,
            'payload' => $payload,
            'status' => 'processing',
        ]);

        try {
            DB::transaction(function () use ($eventType, $connection, $payload, $businessId) {
                switch ($eventType) {
                    case 'connection.qr':
                        $connection->update([
                            'status' => 'qr_ready',
                            'qr_code' => $payload['qr'] ?? null,
                        ]);
                        event(new WhatsAppConnectionUpdated($connection));
                        break;

                    case 'connection.connected':
                        $connection->update([
                            'status' => 'connected',
                            'display_phone_number' => $payload['display_phone_number'] ?? $payload['phone'] ?? $connection->display_phone_number,
                            'phone_number_id' => $payload['phone'] ?? $connection->phone_number_id,
                            'qr_code' => null,
                            'connected_at' => now(),
                            'last_connected_at' => now(),
                        ]);
                        event(new WhatsAppConnectionUpdated($connection));
                        break;

                    case 'connection.reconnecting':
                        $connection->update([
                            'status' => 'reconnecting',
                        ]);
                        event(new WhatsAppConnectionUpdated($connection));
                        break;

                    case 'connection.disconnected':
                    case 'connection.logged_out':
                        if (!$connection->isMetaCloud()) {
                            $connection->update([
                                'status' => 'disconnected',
                                'display_phone_number' => null,
                                'phone_number_id' => null,
                                'qr_code' => null,
                                'disconnected_at' => now(),
                            ]);
                            event(new WhatsAppConnectionUpdated($connection));
                        }
                        break;

                    case 'connection.failed':
                        $connection->update([
                            'status' => 'failed',
                            'last_error' => $payload['error'] ?? 'Connection failed',
                        ]);
                        event(new WhatsAppConnectionUpdated($connection));
                        break;

                    case 'message.received':
                        $this->handleInboundMessage($businessId, $connection, $payload);
                        break;

                    case 'message.status':
                        $this->handleMessageStatusUpdate($businessId, $payload);
                        break;
                }
            });

            $audit->update(['status' => 'processed']);
            return ['status' => 'processed'];
        } catch (\Throwable $e) {
            $audit->update(['status' => 'failed']);
            Log::error('Error processing gateway event', ['event_id' => $eventId, 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    private function handleInboundMessage(string $businessId, WhatsAppConnection $connection, array $payload): void
    {
        $whatsappMessageId = $payload['whatsapp_message_id'] ?? null;
        $fromPhone = $payload['from_phone'] ?? $payload['phone'] ?? null;
        $toPhone = $payload['to_phone'] ?? null;
        $remoteJid = $payload['remote_jid'] ?? $payload['sender_jid'] ?? $payload['raw']['key']['remoteJid'] ?? null;
        $canonicalReplyJid = $payload['canonical_reply_jid'] ?? null;
        $alternatePnJid = $payload['alternate_pn_jid'] ?? $payload['raw']['key']['senderPn'] ?? null;
        $content = $payload['content'] ?? '';
        $messageType = $payload['message_type'] ?? 'text';
        $pushName = $payload['push_name'] ?? '';

        $isOutbound = ($payload['direction'] ?? '') === 'outbound' || !empty($payload['from_me']) || !empty($payload['is_echo']);
        $senderType = $isOutbound ? 'operator' : 'customer';

        $targetPhone = $isOutbound ? ($toPhone ?: $fromPhone) : $fromPhone;

        if (!$whatsappMessageId || (!$targetPhone && !$remoteJid)) {
            return;
        }

        // Derive canonical reply JID if not explicitly passed - preserve active incoming transport JID
        if (!$canonicalReplyJid) {
            if ($remoteJid) {
                $canonicalReplyJid = $remoteJid;
            } elseif ($alternatePnJid) {
                $canonicalReplyJid = $alternatePnJid;
            } elseif ($targetPhone) {
                $cleanDigits = preg_replace('/\D/', '', $targetPhone);
                $canonicalReplyJid = "{$cleanDigits}@s.whatsapp.net";
            }
        }

        // 1. Message Idempotency Check
        $existingMessage = Message::where('business_id', $businessId)
            ->where('whatsapp_message_id', $whatsappMessageId)
            ->first();

        if ($existingMessage) {
            Log::info("Duplicate WhatsApp message ignored: {$whatsappMessageId}");
            return;
        }

        // Clean and normalize real phone number when available
        $cleanPhone = $targetPhone ? preg_replace('/[^\d+]/', '', $targetPhone) : null;
        if (!$cleanPhone && $alternatePnJid) {
            $digits = preg_replace('/\D/', '', explode('@', $alternatePnJid)[0]);
            if ($digits) {
                $cleanPhone = "+{$digits}";
            }
        }
        if ($cleanPhone) {
            $cleanPhone = \App\Support\PhoneNormalizer::normalize($cleanPhone) ?? $cleanPhone;
        }

        // 2. Resolve or Create Customer
        $customer = null;
        if ($cleanPhone) {
            $customer = Customer::where('business_id', $businessId)
                ->where('phone', $cleanPhone)
                ->first();
        }

        if (!$customer && $remoteJid) {
            $customer = Customer::where('business_id', $businessId)
                ->where('whatsapp_jid', $remoteJid)
                ->first();
        }

        $displayName = !empty($pushName) && !$isOutbound
            ? $pushName
            : ($cleanPhone ? "Customer ({$cleanPhone})" : "WhatsApp Customer (" . substr((string)$remoteJid, 0, 15) . ")");

        if (!$customer) {
            $customer = Customer::create([
                'business_id' => $businessId,
                'phone' => $cleanPhone,
                'whatsapp_jid' => $remoteJid,
                'name' => $displayName,
                'last_active_at' => now(),
            ]);
        } else {
            $updates = ['last_active_at' => now()];
            if ($cleanPhone && empty($customer->phone)) {
                $updates['phone'] = $cleanPhone;
            }
            if ($remoteJid && empty($customer->whatsapp_jid)) {
                $updates['whatsapp_jid'] = $remoteJid;
            }
            if (!empty($pushName) && !$isOutbound && (empty($customer->name) || str_starts_with($customer->name, 'Customer (') || str_starts_with($customer->name, 'WhatsApp Customer ('))) {
                $updates['name'] = $pushName;
            }
            $customer->update($updates);
        }

        // 3. Resolve or Create Conversation
        $conversation = Conversation::where('business_id', $businessId)
            ->where(function ($q) use ($customer, $remoteJid) {
                $q->where('customer_id', $customer->id);
                if ($remoteJid) {
                    $q->orWhere('remote_jid', $remoteJid);
                }
            })
            ->first();

        if (!$conversation) {
            $conversation = Conversation::create([
                'business_id' => $businessId,
                'customer_id' => $customer->id,
                'remote_jid' => $remoteJid,
                'canonical_reply_jid' => $canonicalReplyJid,
                'channel' => 'whatsapp',
                'status' => 'open',
                'handling_mode' => 'ai',
                'unread_count' => 0,
            ]);
        } else {
            $conversation->update([
                'customer_id' => $customer->id,
                'remote_jid' => $remoteJid ?: $conversation->remote_jid,
                'canonical_reply_jid' => $canonicalReplyJid ?: $conversation->canonical_reply_jid,
            ]);
        }

        $metadata = [
            'push_name' => $pushName,
            'remote_jid' => $remoteJid,
            'canonical_reply_jid' => $canonicalReplyJid,
            'alternate_pn_jid' => $alternatePnJid,
            'raw_timestamp' => $payload['timestamp'] ?? null,
        ];

        if ($isOutbound) {
            $metadata['is_echo'] = true;
            $metadata['source'] = 'whatsapp_smb_coex_echo';
        }

        // Store Voice Note Audio Data
        if (!empty($payload['audio']['base64'])) {
            try {
                $audioBytes = base64_decode($payload['audio']['base64']);
                $voiceDir = storage_path('app/public/voice_notes');
                if (!file_exists($voiceDir)) {
                    mkdir($voiceDir, 0755, true);
                }
                $voiceFilePath = "{$voiceDir}/{$whatsappMessageId}.ogg";
                file_put_contents($voiceFilePath, $audioBytes);

                $metadata['voice_file_path'] = $voiceFilePath;
                $metadata['audio_base64'] = $payload['audio']['base64'];
                $metadata['audio_mime_type'] = $payload['audio']['mimeType'] ?? 'audio/ogg';
                $metadata['audio_seconds'] = $payload['audio']['seconds'] ?? 0;
            } catch (\Throwable $e) {
                Log::warning('Failed to store voice note file', ['error' => $e->getMessage()]);
            }
        } elseif (!empty($payload['audio_base64'])) {
            $metadata['audio_base64'] = $payload['audio_base64'];
            $metadata['audio_mime_type'] = $payload['audio_mime_type'] ?? 'audio/ogg';
        }

        // Store Inbound Images / Payment Receipts
        if (!empty($payload['image']['base64'])) {
            try {
                $imageBytes = base64_decode($payload['image']['base64']);
                $mimeType = $payload['image']['mimeType'] ?? 'image/jpeg';
                $ext = match ($mimeType) {
                    'image/png' => 'png',
                    'image/webp' => 'webp',
                    'image/gif' => 'gif',
                    default => 'jpg',
                };
                $receiptDir = storage_path('app/public/payment_receipts');
                if (!file_exists($receiptDir)) {
                    mkdir($receiptDir, 0755, true);
                }
                $fileName = "receipt_{$businessId}_{$whatsappMessageId}.{$ext}";
                $receiptFilePath = "{$receiptDir}/{$fileName}";
                file_put_contents($receiptFilePath, $imageBytes);

                $metadata['media_path'] = "payment_receipts/{$fileName}";
                $metadata['media_url'] = "/storage/payment_receipts/{$fileName}";
                $metadata['media_type'] = 'image';
                $metadata['image_base64'] = $payload['image']['base64'];
                $metadata['image_mime_type'] = $mimeType;
            } catch (\Throwable $e) {
                Log::warning('Failed to store inbound image receipt file', ['error' => $e->getMessage()]);
            }
        } elseif (!empty($payload['image_base64'])) {
            $metadata['image_base64'] = $payload['image_base64'];
            $metadata['image_mime_type'] = $payload['image_mime_type'] ?? 'image/jpeg';
        }

        // Store Inbound Document
        if (!empty($payload['document']['base64'])) {
            try {
                $docBytes = base64_decode($payload['document']['base64']);
                $mimeType = $payload['document']['mimeType'] ?? 'application/pdf';
                $receiptDir = storage_path('app/public/payment_receipts');
                if (!file_exists($receiptDir)) {
                    mkdir($receiptDir, 0755, true);
                }
                $fileName = "doc_{$businessId}_{$whatsappMessageId}.pdf";
                $docFilePath = "{$receiptDir}/{$fileName}";
                file_put_contents($docFilePath, $docBytes);

                $metadata['media_path'] = "payment_receipts/{$fileName}";
                $metadata['media_url'] = "/storage/payment_receipts/{$fileName}";
                $metadata['media_type'] = 'document';
                $metadata['doc_base64'] = $payload['document']['base64'];
                $metadata['doc_mime_type'] = $mimeType;
            } catch (\Throwable $e) {
                Log::warning('Failed to store inbound document file', ['error' => $e->getMessage()]);
            }
        }

        $displayContent = $content;
        if (empty($displayContent)) {
            if ($messageType === 'audio') {
                $displayContent = '🎤 [Voice Note / Audio Message]';
            } elseif ($messageType === 'image') {
                $displayContent = '📷 [Image Attachment]';
            } elseif ($messageType === 'document') {
                $displayContent = '📄 [Document Attachment]';
            }
        }

        // 4. Create Message
        $message = Message::create([
            'business_id' => $businessId,
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => $whatsappMessageId,
            'remote_jid' => $remoteJid,
            'direction' => $isOutbound ? 'outbound' : 'inbound',
            'sender_type' => $senderType,
            'content' => $displayContent,
            'message_type' => $messageType,
            'status' => $isOutbound ? 'sent' : 'received',
            'metadata' => $metadata,
        ]);

        // 5. Update Conversation summary
        $convUpdate = [
            'last_message_preview' => Str::limit($content, 120),
            'last_message_at' => now(),
        ];
        if (!$isOutbound) {
            $convUpdate['unread_count'] = $conversation->unread_count + 1;
        } else {
            $convUpdate['unread_count'] = 0; // Operator spoke, clear unread
        }
        $conversation->update($convUpdate);

        // 6. Realtime Broadcasting
        event(new MessageCreated($message));
        event(new ConversationUpdated($conversation));

        // 7. Dispatch AI Orchestration if enabled (NEVER for outbound echo messages)
        if (!$isOutbound && $conversation->handling_mode === 'ai' && $conversation->business?->is_active && $conversation->business->isAiEnabled()) {
            \App\Jobs\ProcessConversationMessage::dispatch($conversation->id, $message->id);
        }
    }

    private function handleMessageStatusUpdate(string $businessId, array $payload): void
    {
        $whatsappMessageId = $payload['whatsapp_message_id'] ?? null;
        $status = $payload['status'] ?? null;

        if (!$whatsappMessageId || !$status) return;

        $message = Message::where('business_id', $businessId)
            ->where('whatsapp_message_id', $whatsappMessageId)
            ->first();

        if ($message && !$this->isBackwardStatusTransition($message->status, $status)) {
            $message->update(['status' => $status]);
        }
    }

    public function isBackwardStatusTransition(string $currentStatus, string $newStatus): bool
    {
        if ($currentStatus === $newStatus) {
            return true;
        }

        $ranks = [
            'queued' => 0,
            'sent' => 1,
            'delivered' => 2,
            'read' => 3,
            'failed' => 4,
        ];

        // Read is terminal success; cannot downgrade to delivered or sent
        if ($currentStatus === 'read') {
            return true;
        }

        // Delivered cannot downgrade to sent or queued
        if ($currentStatus === 'delivered' && in_array($newStatus, ['sent', 'queued', 'failed'])) {
            return true;
        }

        // Sent cannot downgrade to queued
        if ($currentStatus === 'sent' && $newStatus === 'queued') {
            return true;
        }

        $currentRank = $ranks[$currentStatus] ?? 0;
        $newRank = $ranks[$newStatus] ?? 0;

        return $newRank <= $currentRank;
    }
}
