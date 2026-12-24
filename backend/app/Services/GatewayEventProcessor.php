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
use App\Support\MediaSniffer;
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

        // A row that did not complete (failed, or abandoned mid-processing by a crashed worker) must not make a
        // redelivery of the same event a no-op, or the customer's message is lost for good. Only rows that completed
        // or are being processed right now count as duplicates.
        $retryAudit = null;
        if ($existingEvent) {
            if ($this->isRetryableAudit($existingEvent)) {
                $retryAudit = $existingEvent;
            } else {
                Log::info("Duplicate gateway event ignored: {$eventId}");

                return ['status' => 'duplicate_ignored'];
            }
        }

        // 4. Non-person JID rejection at ingestion source for message events
        if ($eventType === 'message.received') {
            $remoteJid = $payload['remote_jid'] ?? $payload['from_jid'] ?? $payload['sender_jid'] ?? $payload['raw']['key']['remoteJid'] ?? null;
            $fromPhone = $payload['from_phone'] ?? $payload['phone'] ?? null;

            if (! $this->isDirectPersonJid($remoteJid, $fromPhone)) {
                Log::info('Gateway event ignored: non-person JID or broadcast received', [
                    'remote_jid' => SensitiveDataRedactor::maskPhone(is_string($remoteJid) ? $remoteJid : null),
                    'phone' => SensitiveDataRedactor::maskPhone(is_string($fromPhone) ? $fromPhone : null),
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

        // 6. Sanitize payload before audit storage (no raw Base64 or QR image data, and no customer text, name or full phone number)
        $sanitizedPayload = $this->sanitizePayload($payload);

        if ($retryAudit) {
            // Claim the failed row atomically so two concurrent redeliveries do not both reprocess it.
            $claimQuery = WhatsAppGatewayEvent::withoutGlobalScopes()
                ->where('id', $retryAudit->id)
                ->where('status', $retryAudit->status);
            if ($retryAudit->status === 'processing') {
                $claimQuery->where('updated_at', '<', now()->subMinutes(10));
            }
            $claimed = $claimQuery->update(['status' => 'processing', 'updated_at' => now()]);
            if ($claimed !== 1) {
                Log::info("Concurrent retry of gateway event caught: {$eventId}");

                return ['status' => 'duplicate_ignored'];
            }
            $audit = $retryAudit->refresh();
        } else {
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
                        // Keep why WhatsApp closed the connection (its status code), so a connection that keeps restarting can be
                        // diagnosed from the dashboard without reading server logs.
                        // 515 ("restart required") is a normal step right after a QR scan and 408 is a QR that timed out: neither is a problem
                        // to show the owner, so they are not kept as an error.
                        $code = $payload['statusCode'] ?? null;
                        $worthShowing = $code !== null && ! in_array((int) $code, [515, 408], true);
                        $connection->update([
                            'status' => 'reconnecting',
                            'last_error' => $worthShowing ? 'WhatsApp closed the connection (code '.(int) $code.').' : $connection->last_error,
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
            Log::error('Error processing gateway event', ['event_id' => $eventId, 'error' => SensitiveDataRedactor::redactException($e)]);
            throw $e;
        }
    }

    /** A failed audit row, or a "processing" row nobody has touched for a while, is safe to process again. */
    private function isRetryableAudit(WhatsAppGatewayEvent $audit): bool
    {
        if ($audit->status === 'failed') {
            return true;
        }

        return $audit->status === 'processing'
            && $audit->updated_at !== null
            && $audit->updated_at->lt(now()->subMinutes(10));
    }

    /**
     * Keep bytes whose real type is not the one the sender claimed as an opaque, download-only file so the
     * message itself is not lost. It is never served as an image or audio, and is never fed to the AI.
     */
    private function storeOpaqueMedia(string $prefix, string $businessId, string $whatsappMessageId, string $bytes, string $privateMediaDir, array &$metadata): void
    {
        $fileName = "{$prefix}_{$businessId}_{$whatsappMessageId}.bin";
        file_put_contents("{$privateMediaDir}/{$fileName}", $bytes);
        app(InboundMediaStorage::class)->mirror("whatsapp_media/{$businessId}/{$fileName}", $bytes);

        $metadata['media_path'] = "whatsapp_media/{$businessId}/{$fileName}";
        $metadata['media_type'] = 'file';
        $metadata['media_rejected'] = true;
        Log::warning('Inbound media content does not match the claimed type; stored as opaque download', [
            'business_id' => $businessId,
            'claimed' => $prefix,
        ]);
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
        $existingMessage = Message::where('business_id', $businessId)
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
                // Savepoint: a unique violation must not abort the outer PostgreSQL transaction.
                $customer = DB::transaction(fn () => Customer::create([
                    'business_id' => $businessId,
                    'phone' => $cleanPhone,
                    'whatsapp_jid' => $remoteJid,
                    'name' => $displayName,
                    'last_active_at' => now(),
                ]));
            } catch (UniqueConstraintViolationException $e) {
                // Two first messages from the same new phone raced: the other one won, use its customer.
                $customer = Customer::where('business_id', $businessId)
                    ->where(function ($q) use ($cleanPhone, $remoteJid) {
                        if ($cleanPhone) {
                            $q->where('phone', $cleanPhone);
                        }
                        if ($remoteJid) {
                            $q->orWhere('whatsapp_jid', $remoteJid);
                        }
                    })
                    ->first();
                if (! $customer) {
                    throw $e;
                }
            }
        }

        if (! $customer->wasRecentlyCreated) {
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
                $audioType = MediaSniffer::detect($audioBytes);
                if (MediaSniffer::matchesKind($audioType, MediaSniffer::KIND_AUDIO)) {
                    $fileName = "voice_{$businessId}_{$whatsappMessageId}.ogg";
                    $voiceFilePath = "{$privateMediaDir}/{$fileName}";
                    file_put_contents($voiceFilePath, $audioBytes);

                    $metadata['media_path'] = "whatsapp_media/{$businessId}/{$fileName}";
                    $metadata['voice_file_path'] = $voiceFilePath;
                    $metadata['audio_base64'] = $rawAudioBase64;
                    $metadata['media_type'] = 'audio';
                    $metadata['audio_mime_type'] = $payload['audio']['mimeType'] ?? $payload['mime_type'] ?? 'audio/ogg';
                    $metadata['audio_seconds'] = $payload['audio']['seconds'] ?? 0;
                } else {
                    $this->storeOpaqueMedia('voice', $businessId, $whatsappMessageId, $audioBytes, $privateMediaDir, $metadata);
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to store voice note file', ['error' => SensitiveDataRedactor::redactException($e)]);
            }
        }

        // Store Inbound Images Privately
        $rawImageBase64 = $payload['image']['base64'] ?? $payload['image_base64'] ?? null;
        if (! empty($rawImageBase64)) {
            try {
                $imageBytes = base64_decode($rawImageBase64);
                // The type comes from the bytes, never from the sender's claim or file name.
                $imageType = MediaSniffer::detect($imageBytes);
                if (MediaSniffer::matchesKind($imageType, MediaSniffer::KIND_IMAGE)) {
                    $mimeType = $imageType['mime'];
                    $fileName = "image_{$businessId}_{$whatsappMessageId}.{$imageType['ext']}";
                    $imageFilePath = "{$privateMediaDir}/{$fileName}";
                    file_put_contents($imageFilePath, $imageBytes);
                    // Workers run in another task on ECS: keep a durable copy where they can read it.
                    app(InboundMediaStorage::class)->mirror("whatsapp_media/{$businessId}/{$fileName}", $imageBytes);

                    $metadata['media_path'] = "whatsapp_media/{$businessId}/{$fileName}";
                    $metadata['media_url'] = "storage/payment_receipts/{$fileName}";
                    $metadata['media_type'] = 'image';
                    $metadata['image_mime_type'] = $mimeType;
                } else {
                    $this->storeOpaqueMedia('image', $businessId, $whatsappMessageId, $imageBytes, $privateMediaDir, $metadata);
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to store inbound image file', ['error' => SensitiveDataRedactor::redactException($e)]);
            }
        }

        // Store Inbound Document Privately
        $rawDocBase64 = $payload['document']['base64'] ?? $payload['doc_base64'] ?? null;
        if (! empty($rawDocBase64)) {
            try {
                $docBytes = base64_decode($rawDocBase64);
                $mimeType = $payload['document']['mimeType'] ?? $payload['mime_type'] ?? 'application/pdf';
                $docType = MediaSniffer::detect($docBytes);
                $docExt = ($docType['mime'] ?? null) === 'application/pdf' ? 'pdf' : 'bin';
                $fileName = "doc_{$businessId}_{$whatsappMessageId}.{$docExt}";
                $docFilePath = "{$privateMediaDir}/{$fileName}";
                file_put_contents($docFilePath, $docBytes);
                app(InboundMediaStorage::class)->mirror("whatsapp_media/{$businessId}/{$fileName}", $docBytes);

                $metadata['media_path'] = "whatsapp_media/{$businessId}/{$fileName}";
                $metadata['media_type'] = 'document';
                $metadata['doc_mime_type'] = $mimeType;
                $metadata['file_name'] = $payload['document']['fileName'] ?? $payload['file_name'] ?? 'document.pdf';
            } catch (\Throwable $e) {
                Log::warning('Failed to store inbound document file', ['error' => SensitiveDataRedactor::redactException($e)]);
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
            ProcessConversationMessage::dispatch($conversation->id, $message->id)->afterCommit();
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
            // Monotonic: advance 'queued' to 'sent' (never downgrade 'delivered' or 'read')
            if ($message->status === 'queued') {
                $updates['status'] = 'sent';
            }
            if (! empty($updates)) {
                $message->update($updates);
                event(new MessageCreated($message));
            }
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

        if ($message && ! in_array($message->status, ['delivered', 'read'])) {
            $message->update(['status' => 'failed']);
            event(new MessageCreated($message));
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

        $ranks = [
            'queued' => 0,
            'sent' => 1,
            'delivered' => 2,
            'read' => 3,
            'failed' => 4,
        ];

        // Read is terminal success; cannot downgrade to delivered, sent, or queued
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

        return $this->stripPersonalData($sanitized);
    }

    /** Customer text, names, captions, the raw Meta object and media links are never kept in the audit trail. */
    private const AUDIT_DROP_KEYS = [
        'content', 'text', 'body', 'caption', 'push_name', 'pushName', 'profile_name', 'name', 'raw',
        'media_url', 'link', 'url', 'file_name', 'fileName', 'filename', 'vcard', 'contacts', 'location',
    ];

    /** Phone numbers and WhatsApp ids are kept only in masked form. */
    private const AUDIT_PHONE_KEYS = [
        'from_phone', 'phone', 'wa_id', 'from', 'to', 'recipient', 'recipient_id', 'remote_jid', 'from_jid',
        'sender_jid', 'canonical_reply_jid', 'jid',
    ];

    private function stripPersonalData(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, self::AUDIT_DROP_KEYS, true)) {
                $clean[$key] = '[removed]';

                continue;
            }
            if (is_array($value)) {
                $clean[$key] = $this->stripPersonalData($value);
            } elseif (is_string($value)) {
                $clean[$key] = is_string($key) && in_array($key, self::AUDIT_PHONE_KEYS, true)
                    ? SensitiveDataRedactor::maskPhone($value)
                    : SensitiveDataRedactor::maskPhonesIn($value);
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
