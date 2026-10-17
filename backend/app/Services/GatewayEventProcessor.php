<?php

namespace App\Services;

use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Events\WhatsAppConnectionUpdated;
use App\Jobs\ProcessConversationMessage;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppGatewayEvent;
use App\Support\PhoneNormalizer;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class GatewayEventProcessor
{
    public function process(array $event): array
    {
        $eventId = $event['event_id'] ?? ('evt_'.(string) Str::uuid());
        $eventType = $event['event_type'];
        $sessionId = $event['session_id'];
        $payload = $event['payload'] ?? [];

        // 1. Resolve Connection & Business
        $connection = WhatsAppConnection::where('session_id', $sessionId)
            ->orWhere('business_id', $sessionId)
            ->first();

        if (! $connection) {
            Log::warning("Gateway event for unknown session: {$sessionId}");

            return ['status' => 'ignored', 'reason' => 'unknown_session'];
        }

        $businessId = $connection->business_id;
        $business = $connection->business ?? Business::find($businessId);

        // 2. Data Plane Gate: Feature Revocation Check
        $transportFeature = $connection->isMetaCloud() ? 'meta_cloud_api' : 'baileys_gateway';
        if ($business && ! $business->hasFeature($transportFeature)) {
            Log::info("Gateway event ignored for business {$businessId}: {$transportFeature} feature is disabled");

            return ['status' => 'ignored', 'reason' => 'feature_disabled'];
        }

        // 3. Event Idempotency Check by durable event_id
        $existingEvent = WhatsAppGatewayEvent::where('business_id', $businessId)
            ->where(function ($q) use ($eventId) {
                $q->where('event_id', $eventId)
                    ->orWhere('gateway_message_id', $eventId);
            })
            ->first();

        if ($existingEvent) {
            Log::info("Duplicate gateway event ignored: {$eventId}");

            return ['status' => 'duplicate_ignored'];
        }

        // 4. Non-person JID rejection at ingestion source for message events
        if ($eventType === 'message.received') {
            $remoteJid = $payload['remote_jid'] ?? $payload['from_jid'] ?? $payload['sender_jid'] ?? $payload['raw']['key']['remoteJid'] ?? null;
            $fromPhone = $payload['from_phone'] ?? $payload['phone'] ?? null;

            if (! $this->isDirectPersonJid($remoteJid, $fromPhone)) {
                Log::info('Gateway event ignored: non-person JID or broadcast received', [
                    'remote_jid' => $remoteJid,
                    'phone' => $fromPhone,
                    'event_id' => $eventId,
                ]);

                return ['status' => 'ignored', 'reason' => 'non_person_jid'];
            }
        }

        // 5. Defensive check for message.status events before writes
        if ($eventType === 'message.status') {
            $whatsappMessageId = $payload['whatsapp_message_id'] ?? null;
            $clientMessageId = $payload['client_message_id'] ?? null;
            $incomingStatus = $payload['status'] ?? null;

            if ((! $whatsappMessageId && ! $clientMessageId) || ! $incomingStatus) {
                return ['status' => 'ignored', 'reason' => 'invalid_status_payload'];
            }

            $messageQuery = Message::where('business_id', $businessId);
            if ($whatsappMessageId) {
                $messageQuery->where(function ($q) use ($whatsappMessageId, $clientMessageId) {
                    $q->where('whatsapp_message_id', $whatsappMessageId);
                    if ($clientMessageId) {
                        $q->orWhere('client_message_id', $clientMessageId);
                    }
                });
            } else {
                $messageQuery->where('client_message_id', $clientMessageId);
            }

            $message = $messageQuery->first();

            if (! $message) {
                return ['status' => 'ignored', 'reason' => 'unknown_message'];
            }

            if ($this->isBackwardStatusTransition($message->status, $incomingStatus)) {
                return ['status' => 'ignored', 'reason' => 'backward_or_identical_status'];
            }
        }

        // 6. Sanitize payload before audit storage (No raw Base64 or QR image data URLs stored in DB)
        $sanitizedPayload = $this->sanitizePayload($payload);

        try {
            $audit = WhatsAppGatewayEvent::create([
                'business_id' => $businessId,
                'event_id' => $eventId,
                'event_type' => $eventType,
                'gateway_message_id' => $eventId,
                'payload' => $sanitizedPayload,
                'status' => 'processing',
            ]);
        } catch (UniqueConstraintViolationException|QueryException $e) {
            // Concurrent duplicate event caught by DB constraint
            Log::info("Concurrent duplicate gateway event caught: {$eventId}");

            return ['status' => 'duplicate_ignored'];
        }

        try {
            DB::transaction(function () use ($eventType, $connection, $payload, $businessId) {
                switch ($eventType) {
                    case 'connection.qr':
                        $connection->update([
                            'status' => 'qr_ready',
                            'qr_code' => $payload['qr'] ?? null,
                            'last_error' => null,
                        ]);
                        event(new WhatsAppConnectionUpdated($connection));
                        break;

                    case 'connection.connected':
                        $connection->update([
                            'status' => 'connected',
                            'display_phone_number' => $payload['display_phone_number'] ?? $payload['phone'] ?? $connection->display_phone_number,
                            'phone_number_id' => $payload['phone'] ?? $connection->phone_number_id,
                            'qr_code' => null,
                            'last_error' => null,
                            'connected_at' => now(),
                            'last_connected_at' => now(),
                            'last_seen_at' => now(),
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
                        if (! $connection->isMetaCloud()) {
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

                    case 'message.sent':
                        $this->handleMessageSentReconciliation($businessId, $payload);
                        break;

                    case 'message.uncertain':
                        $this->handleMessageUncertain($businessId, $payload);
                        break;

                    case 'message.failed':
                        $this->handleMessageFailed($businessId, $payload);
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

    public function isDirectPersonJid(?string $jid, ?string $phone = null): bool
    {
        if (empty($jid) && empty($phone)) {
            return false;
        }

        if ($jid) {
            $lowerJid = strtolower(trim($jid));

            // Strict allowlist: only direct phone JIDs (@s.whatsapp.net) and direct LIDs (@lid)
            return (bool) (preg_match('/^\d+(?::\d+)?@s\.whatsapp\.net$/', $lowerJid) || preg_match('/^\d+(?::\d+)?@lid$/', $lowerJid));
        }

        if ($phone) {
            $clean = preg_replace('/[^\d+]/', '', trim($phone));

            return (bool) preg_match('/^\+?[1-9]\d{6,14}$/', $clean);
        }

        return false;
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

        $isOutbound = ($payload['direction'] ?? '') === 'outbound' || ! empty($payload['from_me']) || ! empty($payload['is_echo']);
        $senderType = $isOutbound ? 'operator' : 'customer';

        $targetPhone = $isOutbound ? ($toPhone ?: $fromPhone) : $fromPhone;

        if (! $whatsappMessageId || (! $targetPhone && ! $remoteJid)) {
            return;
        }

        // Derive canonical reply JID if not explicitly passed
        if (! $canonicalReplyJid) {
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
        $existingMessage = Message::withTrashed()
            ->where('business_id', $businessId)
            ->where('whatsapp_message_id', $whatsappMessageId)
            ->first();

        if ($existingMessage) {
            Log::info("Duplicate WhatsApp message ignored: {$whatsappMessageId}");

            return;
        }

        // Clean and normalize real phone number when available
        $cleanPhone = $targetPhone ? preg_replace('/[^\d+]/', '', $targetPhone) : null;
        if (! $cleanPhone && $alternatePnJid) {
            $digits = preg_replace('/\D/', '', explode('@', $alternatePnJid)[0]);
            if ($digits) {
                $cleanPhone = "+{$digits}";
            }
        }
        if ($cleanPhone) {
            $cleanPhone = PhoneNormalizer::normalize($cleanPhone) ?? $cleanPhone;
        }

        // 2. Resolve or Create Customer
        $customer = null;
        if ($cleanPhone) {
            $customer = Customer::where('business_id', $businessId)
                ->where('phone', $cleanPhone)
                ->first();
        }

        if (! $customer && $remoteJid) {
            $customer = Customer::where('business_id', $businessId)
                ->where('whatsapp_jid', $remoteJid)
                ->first();
        }

        $displayName = ! empty($pushName) && ! $isOutbound
            ? $pushName
            : ($cleanPhone ? "Customer ({$cleanPhone})" : 'WhatsApp Customer ('.substr((string) $remoteJid, 0, 15).')');

        if (! $customer) {
            try {
                // Use a nested transaction so PostgreSQL rolls back only the
                // failed insert savepoint when another gateway worker creates
                // the same customer first. The outer event transaction remains
                // usable for the subsequent locked lookup.
                $customer = DB::transaction(fn (): Customer => Customer::create([
                    'business_id' => $businessId,
                    'phone' => $cleanPhone,
                    'whatsapp_jid' => $remoteJid,
                    'name' => $displayName,
                    'last_active_at' => now(),
                ]));
            } catch (UniqueConstraintViolationException) {
                $customer = Customer::query()
                    ->where('business_id', $businessId)
                    ->where(function ($query) use ($cleanPhone, $remoteJid) {
                        if ($cleanPhone) {
                            $query->where('phone', $cleanPhone);
                        }
                        if ($remoteJid) {
                            $cleanPhone ? $query->orWhere('whatsapp_jid', $remoteJid) : $query->where('whatsapp_jid', $remoteJid);
                        }
                    })
                    ->firstOrFail();
            }
        } else {
            $updates = ['last_active_at' => now()];
            if ($cleanPhone && empty($customer->phone)) {
                $updates['phone'] = $cleanPhone;
            }
            if ($remoteJid && empty($customer->whatsapp_jid)) {
                $updates['whatsapp_jid'] = $remoteJid;
            }
            if (! empty($pushName) && ! $isOutbound && (empty($customer->name) || str_starts_with($customer->name, 'Customer (') || str_starts_with($customer->name, 'WhatsApp Customer ('))) {
                $updates['name'] = $pushName;
            }
            $customer->update($updates);
        }

        // Serializing on the durable customer row makes conversation creation
        // deterministic for concurrent gateway events from the same contact.
        // It also provides the parent lock that protects turn sequence
        // assignment below without relying on arrival timestamps.
        $customer = Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
 
        // In-lock idempotency re-check: catches concurrent deliveries serialized behind customer lock
        $lockedExistingMessage = Message::withTrashed()
            ->where('business_id', $businessId)
            ->where('whatsapp_message_id', $whatsappMessageId)
            ->first();

        if ($lockedExistingMessage) {
            Log::info("Duplicate WhatsApp message suppressed after customer lock acquisition: {$whatsappMessageId}");

            return;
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

        if (! $conversation) {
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

        // Private Media Storage Directory
        $privateMediaDir = storage_path("app/private/whatsapp_media/{$businessId}");
        if (! file_exists($privateMediaDir)) {
            mkdir($privateMediaDir, 0755, true);
        }

        // Store Voice Note Audio Data Privately
        $rawAudioBase64 = $payload['audio']['base64'] ?? $payload['audio_base64'] ?? null;
        if (! empty($rawAudioBase64)) {
            try {
                $audioBytes = base64_decode($rawAudioBase64);
                $fileName = "voice_{$businessId}_{$whatsappMessageId}.ogg";
                $voiceFilePath = "{$privateMediaDir}/{$fileName}";
                file_put_contents($voiceFilePath, $audioBytes);

                $metadata['media_path'] = "whatsapp_media/{$businessId}/{$fileName}";
                $metadata['voice_file_path'] = $voiceFilePath;
                $metadata['audio_base64'] = $rawAudioBase64;
                $metadata['media_type'] = 'audio';
                $metadata['audio_mime_type'] = $payload['audio']['mimeType'] ?? $payload['mime_type'] ?? 'audio/ogg';
                $metadata['audio_seconds'] = $payload['audio']['seconds'] ?? 0;
            } catch (\Throwable $e) {
                Log::warning('Failed to store voice note file', ['error' => $e->getMessage()]);
            }
        }

        // Store Inbound Images Privately
        $rawImageBase64 = $payload['image']['base64'] ?? $payload['image_base64'] ?? null;
        if (! empty($rawImageBase64)) {
            try {
                $imageBytes = base64_decode($rawImageBase64);
                $mimeType = $payload['image']['mimeType'] ?? $payload['mime_type'] ?? 'image/jpeg';
                $ext = match ($mimeType) {
                    'image/png' => 'png',
                    'image/webp' => 'webp',
                    'image/gif' => 'gif',
                    default => 'jpg',
                };
                $fileName = "image_{$businessId}_{$whatsappMessageId}.{$ext}";
                $imageFilePath = "{$privateMediaDir}/{$fileName}";
                file_put_contents($imageFilePath, $imageBytes);

                $metadata['media_path'] = "whatsapp_media/{$businessId}/{$fileName}";
                $metadata['media_url'] = "storage/payment_receipts/{$fileName}";
                $metadata['media_type'] = 'image';
                $metadata['image_mime_type'] = $mimeType;
            } catch (\Throwable $e) {
                Log::warning('Failed to store inbound image file', ['error' => $e->getMessage()]);
            }
        }

        // Store Inbound Document Privately
        $rawDocBase64 = $payload['document']['base64'] ?? $payload['doc_base64'] ?? null;
        if (! empty($rawDocBase64)) {
            try {
                $docBytes = base64_decode($rawDocBase64);
                $mimeType = $payload['document']['mimeType'] ?? $payload['mime_type'] ?? 'application/pdf';
                $fileName = "doc_{$businessId}_{$whatsappMessageId}.pdf";
                $docFilePath = "{$privateMediaDir}/{$fileName}";
                file_put_contents($docFilePath, $docBytes);

                $metadata['media_path'] = "whatsapp_media/{$businessId}/{$fileName}";
                $metadata['media_type'] = 'document';
                $metadata['doc_mime_type'] = $mimeType;
                $metadata['file_name'] = $payload['document']['fileName'] ?? $payload['file_name'] ?? 'document.pdf';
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

        // 4. Sequence Allocation & Message Creation within a nested transaction savepoint.
        // Wrapping both sequence increment and Message::create() in DB::transaction()
        // ensures that if a database unique violation occurs on (business_id, whatsapp_message_id),
        // the sequence increment is safely rolled back to the savepoint and no turn sequence gap is created.
        try {
            $message = DB::transaction(function () use (
                $isOutbound,
                $conversation,
                $businessId,
                $whatsappMessageId,
                $remoteJid,
                $senderType,
                $displayContent,
                $messageType,
                $metadata
            ): Message {
                $turnSequence = null;
                if (! $isOutbound) {
                    $lockedConversation = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
                    $turnSequence = (int) $lockedConversation->next_inbound_sequence;
                    $lockedConversation->increment('next_inbound_sequence');
                }

                return Message::create([
                    'business_id' => $businessId,
                    'conversation_id' => $conversation->id,
                    'whatsapp_message_id' => $whatsappMessageId,
                    'remote_jid' => $remoteJid,
                    'direction' => $isOutbound ? 'outbound' : 'inbound',
                    'sender_type' => $senderType,
                    'content' => $displayContent,
                    'message_type' => $messageType,
                    'status' => $isOutbound ? 'sent' : 'received',
                    'turn_sequence' => $turnSequence,
                    'metadata' => $metadata,
                ]);
            });
        } catch (UniqueConstraintViolationException $e) {
            // Confirm that the unique violation was specifically due to an existing (business_id, whatsapp_message_id) record.
            // If the message does NOT exist in the database, this was an unrelated unique constraint violation
            // and must NOT be silently swallowed as a duplicate message.
            $confirmedDuplicate = ! empty($whatsappMessageId) && Message::withTrashed()
                ->where('business_id', $businessId)
                ->where('whatsapp_message_id', $whatsappMessageId)
                ->exists();

            if ($confirmedDuplicate) {
                Log::info("Duplicate WhatsApp message suppressed via unique constraint savepoint: {$whatsappMessageId}", [
                    'business_id' => $businessId,
                    'whatsapp_message_id' => $whatsappMessageId,
                ]);

                return;
            }

            throw $e;
        }

        // 5. Update Conversation summary
        $convUpdate = [
            'last_message_preview' => Str::limit($content, 120),
            'last_message_at' => now(),
        ];
        if (! $isOutbound) {
            $convUpdate['unread_count'] = $conversation->unread_count + 1;
            $convUpdate['manually_unread_at'] = null; // Real unread count supersedes manual unread flag
            // Auto-unarchive if a new customer inbound message arrives
            if ($conversation->archived_at !== null) {
                $convUpdate['archived_at'] = null;
            }
        } else {
            $convUpdate['unread_count'] = 0;
            $convUpdate['manually_unread_at'] = null;
        }
        $conversation->update($convUpdate);

        // 6. Realtime Broadcasting
        event(new MessageCreated($message));
        event(new ConversationUpdated($conversation));

        // 7. Dispatch AI Orchestration if enabled (NEVER for outbound echo messages or blocked conversations)
        if (! $isOutbound && ! $conversation->isBlocked() && $conversation->handling_mode === 'ai' && $conversation->business?->is_active && $conversation->business->isAiEnabled()) {
            DB::afterCommit(function () use ($conversation, $message): void {
                ProcessConversationMessage::dispatch($conversation->id, $message->id);
            });
        }
    }

    private function handleMessageSentReconciliation(string $businessId, array $payload): void
    {
        $whatsappMessageId = $payload['whatsapp_message_id'] ?? null;
        $clientMessageId = $payload['client_message_id'] ?? null;

        if (! $clientMessageId && ! $whatsappMessageId) {
            return;
        }

        $message = null;
        if ($clientMessageId) {
            $message = Message::where('business_id', $businessId)
                ->where('client_message_id', $clientMessageId)
                ->first();
        }

        if (! $message && $whatsappMessageId) {
            $message = Message::where('business_id', $businessId)
                ->where('whatsapp_message_id', $whatsappMessageId)
                ->first();
        }

        if ($message) {
            $updates = [];
            if ($whatsappMessageId && $message->whatsapp_message_id !== $whatsappMessageId) {
                $updates['whatsapp_message_id'] = $whatsappMessageId;
            }
            // Monotonic: advance 'queued' or 'uncertain' to 'sent' (never downgrade 'delivered' or 'read')
            if (in_array($message->status, ['queued', 'uncertain'])) {
                $updates['status'] = 'sent';
            }
            if (! empty($updates)) {
                $message->update($updates);
                event(new MessageCreated($message));
            }
        }

        // Reconcile WhatsAppOutboundClaim if present
        $claim = null;
        if ($clientMessageId) {
            $claim = \App\Models\WhatsAppOutboundClaim::where('business_id', $businessId)
                ->where('client_message_id', $clientMessageId)
                ->first();
        }
        if (! $claim && $whatsappMessageId) {
            $claim = \App\Models\WhatsAppOutboundClaim::where('business_id', $businessId)
                ->where('provider_message_id', $whatsappMessageId)
                ->first();
        }

        if ($claim && $claim->status !== 'sent') {
            $claimUpdates = ['status' => 'sent', 'lease_until' => null];
            if ($whatsappMessageId && ! $claim->provider_message_id) {
                $claimUpdates['provider_message_id'] = $whatsappMessageId;
            }
            $claim->update($claimUpdates);
        }
    }

    private function handleMessageFailed(string $businessId, array $payload): void
    {
        $whatsappMessageId = $payload['whatsapp_message_id'] ?? null;
        $clientMessageId = $payload['client_message_id'] ?? null;

        $message = null;
        if ($clientMessageId) {
            $message = Message::where('business_id', $businessId)
                ->where('client_message_id', $clientMessageId)
                ->first();
        }
        if (! $message && $whatsappMessageId) {
            $message = Message::where('business_id', $businessId)
                ->where('whatsapp_message_id', $whatsappMessageId)
                ->first();
        }

        // Monotonic: NEVER downgrade sent, delivered, read, or uncertain to failed!
        if ($message && ! in_array($message->status, ['sent', 'delivered', 'read', 'uncertain'])) {
            $message->update(['status' => 'failed']);
            event(new MessageCreated($message));
        }

        $claim = null;
        if ($clientMessageId) {
            $claim = \App\Models\WhatsAppOutboundClaim::where('business_id', $businessId)
                ->where('client_message_id', $clientMessageId)
                ->first();
        }
        // Monotonic: NEVER downgrade sent, delivered, read, or uncertain to failed!
        if ($claim && ! in_array($claim->status, ['sent', 'delivered', 'read', 'uncertain'])) {
            $claim->update([
                'status' => 'failed',
                'last_error' => $payload['error'] ?? 'gateway_reported_failure',
                'lease_until' => null,
            ]);
        }
    }

    private function handleMessageUncertain(string $businessId, array $payload): void
    {
        $whatsappMessageId = $payload['whatsapp_message_id'] ?? null;
        $clientMessageId = $payload['client_message_id'] ?? null;

        $message = null;
        if ($clientMessageId) {
            $message = Message::where('business_id', $businessId)
                ->where('client_message_id', $clientMessageId)
                ->first();
        }
        if (! $message && $whatsappMessageId) {
            $message = Message::where('business_id', $businessId)
                ->where('whatsapp_message_id', $whatsappMessageId)
                ->first();
        }

        // Monotonic: only transition queued or sending to uncertain (never downgrade sent, delivered, read)
        if ($message && in_array($message->status, ['queued', 'sending'])) {
            $message->update(['status' => 'uncertain']);
            event(new MessageCreated($message));
        }

        $claim = null;
        if ($clientMessageId) {
            $claim = \App\Models\WhatsAppOutboundClaim::where('business_id', $businessId)
                ->where('client_message_id', $clientMessageId)
                ->first();
        }
        if ($claim && in_array($claim->status, ['pending', 'sending'])) {
            $claim->update([
                'status' => 'uncertain',
                'last_error' => $payload['error'] ?? 'gateway_reported_uncertainty',
                'lease_until' => null,
            ]);
        }
    }

    private function handleMessageStatusUpdate(string $businessId, array $payload): void
    {
        $whatsappMessageId = $payload['whatsapp_message_id'] ?? null;
        $clientMessageId = $payload['client_message_id'] ?? null;
        $status = $payload['status'] ?? null;

        if ((! $whatsappMessageId && ! $clientMessageId) || ! $status) {
            return;
        }

        $message = null;
        if ($whatsappMessageId) {
            $message = Message::where('business_id', $businessId)
                ->where('whatsapp_message_id', $whatsappMessageId)
                ->first();
        }
        if (! $message && $clientMessageId) {
            $message = Message::where('business_id', $businessId)
                ->where('client_message_id', $clientMessageId)
                ->first();
        }

        if ($message && ! $this->isBackwardStatusTransition($message->status, $status)) {
            $message->update(['status' => $status]);
            event(new MessageCreated($message));
        }
    }

    public function isBackwardStatusTransition(string $currentStatus, string $newStatus): bool
    {
        if ($currentStatus === $newStatus) {
            return true;
        }

        // Terminal or near-terminal states
        if ($currentStatus === 'read') {
            return true;
        }

        // Delivered cannot downgrade
        if ($currentStatus === 'delivered' && in_array($newStatus, ['sent', 'queued', 'uncertain', 'failed'])) {
            return true;
        }

        // Sent cannot downgrade
        if ($currentStatus === 'sent' && in_array($newStatus, ['queued', 'uncertain', 'failed'])) {
            return true;
        }

        // Uncertain cannot downgrade to queued or failed
        if ($currentStatus === 'uncertain' && in_array($newStatus, ['queued', 'failed'])) {
            return true;
        }

        $ranks = [
            'queued' => 0,
            'sent' => 1,
            'delivered' => 2,
            'read' => 3,
            'failed' => 4,
        ];

        $currentRank = $ranks[$currentStatus] ?? 0;
        $newRank = $ranks[$newStatus] ?? 0;

        return $newRank <= $currentRank;
    }

    public function sanitizePayload(array $payload): array
    {
        $sanitized = $payload;

        if (isset($sanitized['image']['base64'])) {
            $sanitized['image']['base64'] = '[sanitized_base64_len_'.strlen((string) $sanitized['image']['base64']).']';
        }
        if (isset($sanitized['image_base64'])) {
            $sanitized['image_base64'] = '[sanitized_base64_len_'.strlen((string) $sanitized['image_base64']).']';
        }
        if (isset($sanitized['audio']['base64'])) {
            $sanitized['audio']['base64'] = '[sanitized_base64_len_'.strlen((string) $sanitized['audio']['base64']).']';
        }
        if (isset($sanitized['audio_base64'])) {
            $sanitized['audio_base64'] = '[sanitized_base64_len_'.strlen((string) $sanitized['audio_base64']).']';
        }
        if (isset($sanitized['document']['base64'])) {
            $sanitized['document']['base64'] = '[sanitized_base64_len_'.strlen((string) $sanitized['document']['base64']).']';
        }
        if (isset($sanitized['doc_base64'])) {
            $sanitized['doc_base64'] = '[sanitized_base64_len_'.strlen((string) $sanitized['doc_base64']).']';
        }
        if (isset($sanitized['qr']) && str_starts_with((string) $sanitized['qr'], 'data:image')) {
            $sanitized['qr'] = '[sanitized_qr_code]';
        }
        if (isset($sanitized['raw_qr'])) {
            $sanitized['raw_qr'] = '[sanitized_raw_qr]';
        }

        return $sanitized;
    }
}
