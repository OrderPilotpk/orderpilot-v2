<?php

namespace App\Jobs;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppOutboundClaim;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SendWhatsAppMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [2, 5, 10];

    public function __construct(
        public string $businessId,
        public string $toPhone,
        public string $content,
        public array $options = []
    ) {}

    public function handle(WhatsAppGateway $gateway): void
    {
        // Safety Guard: NEVER call external WhatsApp gateway for test conversations
        if (
            ($this->options['transport'] ?? null) === 'test' ||
            str_contains($this->toPhone, '@test.local') ||
            str_starts_with($this->toPhone, 'TEST-')
        ) {
            Log::info('SendWhatsAppMessage: Skipped sending to external gateway for test conversation.');

            return;
        }

        $clientMessageId = $this->options['client_message_id'] ?? null;
        $messageModel = null;

        if ($clientMessageId) {
            $messageModel = Message::where('business_id', $this->businessId)
                ->where('client_message_id', $clientMessageId)
                ->first();
        }

        $targetConnectionId = $this->options['connection_id']
            ?? $messageModel?->metadata['connection_id']
            ?? null;

        if (! $targetConnectionId && $messageModel?->conversation_id) {
            $convMeta = Conversation::where('id', $messageModel->conversation_id)->value('metadata');
            $targetConnectionId = is_array($convMeta) ? ($convMeta['connection_id'] ?? null) : null;
        }

        if (! $targetConnectionId && $clientMessageId) {
            $targetConnectionId = WhatsAppOutboundClaim::where('business_id', $this->businessId)
                ->where('client_message_id', $clientMessageId)
                ->value('connection_id');
        }

        $connection = null;
        if ($targetConnectionId) {
            $connection = WhatsAppConnection::where('business_id', $this->businessId)->find($targetConnectionId);
            if (! $connection) {
                Log::warning("SendWhatsAppMessage: Specified target connection {$targetConnectionId} not found for business {$this->businessId}.");
                if ($messageModel && ! in_array($messageModel->status, ['delivered', 'read'])) {
                    $messageModel->update([
                        'status' => 'failed',
                        'metadata' => array_merge($messageModel->metadata ?? [], [
                            'failure_reason' => 'whatsapp_disconnected',
                            'failed_at' => now()->toIso8601String(),
                        ]),
                    ]);
                }

                return;
            }
        } else {
            $allConnections = WhatsAppConnection::where('business_id', $this->businessId)->get();
            if ($allConnections->isEmpty()) {
                $connection = null;
            } elseif ($allConnections->count() === 1) {
                $connection = $allConnections->first();
            } else {
                Log::warning("SendWhatsAppMessage: Ambiguous connection ownership for business {$this->businessId} with {$allConnections->count()} connections and no target connection_id.");
                if ($messageModel && ! in_array($messageModel->status, ['delivered', 'read'])) {
                    $messageModel->update([
                        'status' => 'failed',
                        'metadata' => array_merge($messageModel->metadata ?? [], [
                            'failure_reason' => 'ambiguous_connection_ownership',
                            'failed_at' => now()->toIso8601String(),
                        ]),
                    ]);
                }

                return;
            }
        }

        // 1. Pre-send check on Message model
        if ($messageModel) {
            // A. If already reconciled or sent, skip gateway dispatch completely
            if (in_array($messageModel->status, ['sent', 'delivered', 'read']) || ! empty($messageModel->whatsapp_message_id)) {
                Log::info("SendWhatsAppMessage: Message {$messageModel->id} is already in '{$messageModel->status}' state or has whatsapp_message_id; skipping duplicate dispatch.");

                return;
            }

            // B. If uncertain, prohibit automatic blind retry
            if ($messageModel->status === 'uncertain') {
                Log::info("SendWhatsAppMessage: Message {$messageModel->id} is in 'uncertain' state; automatic resend prohibited.");

                return;
            }
        }

        // 2. Recheck current conversation handling mode before sending queued AI messages
        if ($messageModel && $messageModel->sender_type === 'ai') {
            $conversation = Conversation::find($messageModel->conversation_id);
            $isHandoffAck = ! empty($messageModel->metadata['is_handoff_acknowledgement']);
            if ($conversation && ($conversation->isBlocked() || ($conversation->handling_mode !== 'ai' && ! $isHandoffAck))) {
                Log::info("SendWhatsAppMessage: Suppressing queued AI message {$messageModel->id} because conversation {$conversation->id} is in '{$conversation->handling_mode}' mode or blocked.");
                if (! in_array($messageModel->status, ['delivered', 'read'])) {
                    $messageModel->update([
                        'status' => 'failed',
                        'metadata' => array_merge($messageModel->metadata ?? [], [
                            'failure_reason' => 'suppressed_human_takeover',
                            'suppressed_at' => now()->toIso8601String(),
                        ]),
                    ]);
                }

                return;
            }

            // Agent kernel conversations: a queued message goes out only while the router still
            // serves the conversation (staging pilot on, number allowlisted), and a message that
            // follows a checkout summary only once WhatsApp accepted that summary.
            $kernelSuppression = null;
            if ($conversation && AgentKernelRouting::isSuspended($conversation)) {
                $kernelSuppression = 'suppressed_agent_kernel_inactive';
            } elseif ($required = array_values(array_unique((array) ($messageModel->metadata['requires_sent_message_ids'] ?? [])))) {
                $accepted = Message::where('business_id', $this->businessId)
                    ->where('conversation_id', $messageModel->conversation_id)
                    ->whereIn('id', $required)
                    ->whereIn('status', ['sent', 'delivered', 'read'])
                    ->count();
                if ($accepted !== count($required)) {
                    $kernelSuppression = 'prerequisite_message_not_sent';
                }
            }
            if ($kernelSuppression !== null) {
                Log::info("SendWhatsAppMessage: Suppressing queued AI message {$messageModel->id}: {$kernelSuppression}.");
                if (! in_array($messageModel->status, ['delivered', 'read'])) {
                    $messageModel->update([
                        'status' => 'failed',
                        'metadata' => array_merge($messageModel->metadata ?? [], [
                            'failure_reason' => $kernelSuppression,
                            'suppressed_at' => now()->toIso8601String(),
                        ]),
                    ]);
                }
                $conversation?->update(['ai_status' => 'needs_attention']);

                return;
            }

            // A menu flyer is browse-only. If a newer customer turn has already
            // started an order, do not let a delayed media job arrive in the
            // middle of that order and confuse the customer.
            if (! empty($messageModel->metadata['flyer_id'])) {
                $sourceId = $messageModel->metadata['source_message_id'] ?? null;
                $source = $sourceId ? Message::find($sourceId) : null;
                $hasNewerInboundTurn = $source?->turn_sequence !== null
                    && Message::where('conversation_id', $messageModel->conversation_id)
                        ->where('direction', 'inbound')
                        ->where('turn_sequence', '>', $source->turn_sequence)
                        ->exists();
                $hasActiveCart = $conversation
                    && \App\Models\Cart::where('conversation_id', $conversation->id)
                        ->where('status', 'active')
                        ->whereHas('items')
                        ->exists();

                if ($hasNewerInboundTurn && $hasActiveCart) {
                    $messageModel->update([
                        'status' => 'failed',
                        'metadata' => array_merge($messageModel->metadata ?? [], [
                            'failure_reason' => 'superseded_menu_flyer',
                            'suppressed_at' => now()->toIso8601String(),
                        ]),
                    ]);

                    return;
                }
            }
        }

        $business = Business::find($this->businessId);
        $transportFeature = ($connection && $connection->isMetaCloud()) ? 'meta_cloud_api' : 'baileys_gateway';
        if ($business && ! $business->hasFeature($transportFeature)) {
            Log::warning("Cannot send WhatsApp message: Business {$this->businessId} does not have {$transportFeature} feature enabled");
            if ($messageModel && ! in_array($messageModel->status, ['delivered', 'read'])) {
                $messageModel->update([
                    'status' => 'failed',
                    'metadata' => array_merge($messageModel->metadata ?? [], [
                        'failure_reason' => 'transport_feature_disabled',
                        'failed_at' => now()->toIso8601String(),
                    ]),
                ]);
            }

            return;
        }

        $isConnected = $connection && $connection->status === 'connected';
        if ($connection && $connection->isMetaCloud()) {
            $isConnected = $isConnected && ! empty($connection->meta_phone_number_id) && ! empty($connection->meta_access_token);
        }
        if (! $isConnected) {
            $failureReason = ($connection && $connection->status === 'paused') ? 'whatsapp_paused' : 'whatsapp_disconnected';
            Log::warning("Cannot send WhatsApp message: Business {$this->businessId} connection is not connected ({$failureReason})");
            if ($messageModel && ! in_array($messageModel->status, ['delivered', 'read'])) {
                $messageModel->update([
                    'status' => 'failed',
                    'metadata' => array_merge($messageModel->metadata ?? [], [
                        'failure_reason' => $failureReason,
                        'failed_at' => now()->toIso8601String(),
                    ]),
                ]);
            }

            return;
        }

        // Supplementary short-lived cache lock to serialize queue workers
        $lock = null;
        if ($clientMessageId) {
            $lockKey = "whatsapp:send_worker:{$this->businessId}:{$clientMessageId}";
            $lock = Cache::lock($lockKey, 30);
            if (! $lock->get()) {
                Log::info("SendWhatsAppMessage: Could not acquire cache lock for client_message_id {$clientMessageId}; worker is already executing.");

                return;
            }
        }

        try {
            // 3. Durable Database Claim Acquisition
            $claimResult = null;
            $connectionId = (string) ($connection->id ?? "business_{$this->businessId}");

            if ($clientMessageId) {
                $claimResult = DB::transaction(function () use ($connectionId, $clientMessageId, $messageModel) {
                    $existingClaim = WhatsAppOutboundClaim::where('business_id', $this->businessId)
                        ->where('connection_id', $connectionId)
                        ->where('client_message_id', $clientMessageId)
                        ->lockForUpdate()
                        ->first();

                    if ($existingClaim) {
                        if ($existingClaim->status === 'sent') {
                            return ['action' => 'skip', 'reason' => 'already_sent', 'claim' => $existingClaim];
                        }
                        if ($existingClaim->status === 'uncertain') {
                            return ['action' => 'skip', 'reason' => 'uncertain', 'claim' => $existingClaim];
                        }
                        if ($existingClaim->status === 'failed') {
                            return ['action' => 'skip', 'reason' => 'failed', 'claim' => $existingClaim];
                        }
                        if ($existingClaim->status === 'sending') {
                            if ($existingClaim->lease_until && now()->lt($existingClaim->lease_until)) {
                                return ['action' => 'skip', 'reason' => 'sending_in_progress', 'claim' => $existingClaim];
                            }
                            // Expired lease without acknowledgment transitions to uncertain!
                            $existingClaim->update([
                                'status' => 'uncertain',
                                'last_error' => 'lease_expired_without_acknowledgment',
                                'lease_until' => null,
                            ]);

                            return ['action' => 'skip', 'reason' => 'lease_expired_uncertain', 'claim' => $existingClaim];
                        }

                        if ($existingClaim->status === 'pending_retry') {
                            // Definitive pre-send failure: safely resume send under existing claim
                            $existingClaim->update([
                                'status' => 'sending',
                                'lease_until' => now()->addSeconds(30),
                                'attempts' => $existingClaim->attempts + 1,
                            ]);

                            return ['action' => 'proceed', 'claim' => $existingClaim];
                        }
                    }

                    // Grant new claim in sending state using a nested savepoint to isolate constraint races on PostgreSQL
                    $token = (string) Str::uuid();
                    try {
                        $newClaim = DB::transaction(function () use ($connectionId, $clientMessageId, $messageModel, $token) {
                            return WhatsAppOutboundClaim::create([
                                'business_id' => $this->businessId,
                                'connection_id' => $connectionId,
                                'message_id' => $messageModel?->id,
                                'client_message_id' => $clientMessageId,
                                'status' => 'sending',
                                'lease_until' => now()->addSeconds(30),
                                'claim_token' => $token,
                                'attempts' => 1,
                            ]);
                        });

                        return ['action' => 'proceed', 'claim' => $newClaim];
                    } catch (UniqueConstraintViolationException $e) {
                        $racedClaim = WhatsAppOutboundClaim::where('business_id', $this->businessId)
                            ->where('connection_id', $connectionId)
                            ->where('client_message_id', $clientMessageId)
                            ->lockForUpdate()
                            ->first();

                        if (! $racedClaim) {
                            throw $e;
                        }

                        return ['action' => 'skip', 'reason' => 'concurrent_claim_race', 'claim' => $racedClaim];
                    }
                });

                if ($claimResult['action'] === 'skip') {
                    $c = $claimResult['claim'];
                    if (($claimResult['reason'] === 'already_sent' || $c?->status === 'sent') && $messageModel) {
                        $messageModel->update([
                            'status' => 'sent',
                            'whatsapp_message_id' => $c->provider_message_id ?? $messageModel->whatsapp_message_id,
                        ]);
                    } elseif (in_array($claimResult['reason'], ['uncertain', 'lease_expired_uncertain']) && $messageModel) {
                        $messageModel->update(['status' => 'uncertain']);
                    }
                    Log::info("SendWhatsAppMessage: Claim check returned '{$claimResult['reason']}' for client_message_id {$clientMessageId}; skipping send.");

                    return;
                }
            }

            $target = $this->options['to_jid'] ?? $this->toPhone;
            $result = $gateway->sendMessage($connection, $target, $this->content, $this->options);

            $claimModel = $claimResult['claim'] ?? null;
            $isSuccess = ! empty($result['success']);
            $statusCode = (int) ($result['status_code'] ?? ($isSuccess ? 200 : 500));
            $isDefinitivePreSend = ! empty($result['definitive_pre_send']) && ! empty($result['retryable']);
            $isUncertain = ! $isDefinitivePreSend && (! empty($result['uncertain']) || in_array($statusCode, [408, 409, 429, 500, 502, 503, 504], true));

            if ($isSuccess) {
                $canonicalMessageId = $result['message_id'] ?? $result['messageId'] ?? $messageModel?->whatsapp_message_id;
                if ($claimModel) {
                    $claimUpdates = ['lease_until' => null];
                    if ($canonicalMessageId) {
                        $claimUpdates['provider_message_id'] = $canonicalMessageId;
                    }
                    WhatsAppOutboundClaim::whereKey($claimModel->id)
                        ->whereNotIn('status', ['delivered', 'read'])
                        ->update(array_merge($claimUpdates, ['status' => 'sent']));
                }
                if ($messageModel) {
                    DB::transaction(function () use ($messageModel, $canonicalMessageId) {
                        $freshMessage = Message::whereKey($messageModel->id)->lockForUpdate()->first();
                        if ($freshMessage) {
                            $updates = [];
                            if ($canonicalMessageId && ! $freshMessage->whatsapp_message_id) {
                                $updates['whatsapp_message_id'] = $canonicalMessageId;
                            }
                            if (in_array($freshMessage->status, ['queued', 'sending', 'uncertain'])) {
                                $updates['status'] = 'sent';
                            }
                            if (! empty($updates)) {
                                $freshMessage->update($updates);
                            }
                        }
                    });
                }
            } elseif ($isUncertain) {
                if ($claimModel) {
                    // Atomic conditional update: NEVER downgrade if already reconciled to sent, delivered, or read
                    WhatsAppOutboundClaim::whereKey($claimModel->id)
                        ->whereNotIn('status', ['sent', 'delivered', 'read'])
                        ->update([
                            'status' => 'uncertain',
                            'last_error' => $result['error'] ?? 'gateway_timeout_or_uncertain',
                            'lease_until' => null,
                        ]);
                }
                if ($messageModel) {
                    DB::transaction(function () use ($messageModel, $result) {
                        $freshMessage = Message::whereKey($messageModel->id)->lockForUpdate()->first();
                        if ($freshMessage && ! in_array($freshMessage->status, ['sent', 'delivered', 'read'])) {
                            $freshMessage->update([
                                'status' => 'uncertain',
                                'metadata' => array_merge($freshMessage->metadata ?? [], [
                                    'last_gateway_error' => $result['error'] ?? 'uncertain_outcome',
                                    'uncertain_at' => now()->toIso8601String(),
                                ]),
                            ]);
                        }
                    });
                }
            } elseif ($isDefinitivePreSend) {
                $error = (string) ($result['error'] ?? 'definitive_pre_send_failure');
                if ($claimModel) {
                    // Transition claim to pending_retry; NEVER delete the claim!
                    WhatsAppOutboundClaim::whereKey($claimModel->id)
                        ->whereNotIn('status', ['sent', 'delivered', 'read', 'uncertain'])
                        ->update([
                            'status' => 'pending_retry',
                            'last_error' => $error,
                            'lease_until' => null,
                        ]);
                }
                if ($messageModel) {
                    DB::transaction(function () use ($messageModel, $error) {
                        $freshMessage = Message::whereKey($messageModel->id)->lockForUpdate()->first();
                        if ($freshMessage && ! in_array($freshMessage->status, ['delivered', 'read'])) {
                            $freshMessage->update([
                                'status' => 'queued',
                                'metadata' => array_merge($freshMessage->metadata ?? [], [
                                    'failure_reason' => 'gateway_send_retryable_failure',
                                    'gateway_error' => $error,
                                    'failed_at' => now()->toIso8601String(),
                                ]),
                            ]);
                        }
                    });
                }

                if ($this->job instanceof \Illuminate\Queue\Jobs\SyncJob) {
                    \Illuminate\Support\Facades\Log::warning("SendWhatsAppMessage: Retryable definitive pre-send failure on sync queue; leaving message queued.");

                    return;
                }

                throw new \RuntimeException("Retryable WhatsApp gateway failure (definitive pre-send): {$error}");
            } else {
                $error = (string) ($result['error'] ?? 'unknown_gateway_error');
                if ($claimModel) {
                    // Atomic conditional update: NEVER downgrade if sent, delivered, read, or uncertain
                    WhatsAppOutboundClaim::whereKey($claimModel->id)
                        ->whereNotIn('status', ['sent', 'delivered', 'read', 'uncertain'])
                        ->update([
                            'status' => 'failed',
                            'last_error' => $error,
                            'lease_until' => null,
                        ]);
                }
                if ($messageModel) {
                    DB::transaction(function () use ($messageModel, $error) {
                        $freshMessage = Message::whereKey($messageModel->id)->lockForUpdate()->first();
                        if ($freshMessage && ! in_array($freshMessage->status, ['sent', 'delivered', 'read', 'uncertain'])) {
                            $freshMessage->update([
                                'status' => 'failed',
                                'metadata' => array_merge($freshMessage->metadata ?? [], [
                                    'failure_reason' => 'gateway_send_failed',
                                    'gateway_error' => $error,
                                    'failed_at' => now()->toIso8601String(),
                                ]),
                            ]);
                        }
                    });
                }
            }
        } finally {
            try {
                $lock?->release();
            } catch (\Throwable) {
            }
        }
    }
}
