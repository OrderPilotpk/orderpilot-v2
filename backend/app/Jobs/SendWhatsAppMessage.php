<?php

namespace App\Jobs;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Models\Business;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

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

        $connection = WhatsAppConnection::where('business_id', $this->businessId)->first();

        $clientMessageId = $this->options['client_message_id'] ?? null;
        $messageId = $this->options['message_id'] ?? null;
        $hasExplicitMessageRef = ($clientMessageId !== null && $clientMessageId !== '') || ($messageId !== null && $messageId !== '');
        $messageModel = null;

        if ($clientMessageId) {
            $messageModel = Message::withTrashed()
                ->where('business_id', $this->businessId)
                ->where('client_message_id', $clientMessageId)
                ->first();
        } elseif ($messageId) {
            $messageModel = Message::withTrashed()
                ->where('business_id', $this->businessId)
                ->where('id', $messageId)
                ->first();
        }

        // Safety Guard: Explicitly referenced message must exist for this tenant, otherwise suppress to prevent block policy bypass
        if ($hasExplicitMessageRef && ! $messageModel) {
            Log::warning("SendWhatsAppMessage: Referenced message was not found for business {$this->businessId}. Suppressing delivery to prevent block policy bypass.");

            return;
        }

        // Retry Safety Guard: If message was already terminal failed due to conversation block suppression, do not send
        if ($messageModel && ($messageModel->metadata['failure_reason'] ?? null) === 'conversation_blocked') {
            Log::info("SendWhatsAppMessage: Skipping retry for message {$messageModel->id} previously suppressed because conversation is blocked.");

            return;
        }

        // Duplicate Send Guard: Avoid re-sending messages with confirmed terminal successful statuses (sent, delivered, read)
        if ($messageModel && in_array($messageModel->status, ['sent', 'delivered', 'read'])) {
            Log::info("SendWhatsAppMessage: Message {$messageModel->id} is already in '{$messageModel->status}' state. Suppressing duplicate gateway send.");

            return;
        }

        $conversationId = $messageModel?->conversation_id ?? ($this->options['conversation_id'] ?? null);
        $conversation = null;

        if ($conversationId) {
            $conversation = \App\Models\Conversation::where('business_id', $this->businessId)
                ->where('id', $conversationId)
                ->first();
        }

        // 1. Conversation Block Safety Guard: Suppress delivery whenever conversation is blocked, regardless of sender type
        if ($conversation && $conversation->isBlocked()) {
            Log::info("SendWhatsAppMessage: Suppressing queued message " . ($messageModel?->id ?? 'unknown') . " because conversation {$conversation->id} is blocked.");
            if ($messageModel && ! in_array($messageModel->status, ['sent', 'delivered', 'read'])) {
                $messageModel->update([
                    'status' => 'failed',
                    'metadata' => array_merge($messageModel->metadata ?? [], [
                        'failure_reason' => 'conversation_blocked',
                        'suppressed_at' => now()->toIso8601String(),
                    ]),
                ]);
            }

            return;
        }

        // 1b. Local development on a shared live number: nothing leaves this machine except to allowlisted testers.
        if ($conversation && AgentKernelRouting::localRecipientBlocked($conversation)) {
            Log::info('SendWhatsAppMessage: Suppressing queued message '.($messageModel?->id ?? 'unknown').' because the recipient is not an allowlisted local tester.');
            if ($messageModel && ! in_array($messageModel->status, ['sent', 'delivered', 'read'])) {
                $messageModel->update([
                    'status' => 'failed',
                    'metadata' => array_merge($messageModel->metadata ?? [], [
                        'failure_reason' => 'suppressed_local_recipient_not_allowlisted',
                        'suppressed_at' => now()->toIso8601String(),
                    ]),
                ]);
            }

            return;
        }

        // 2. Recheck current conversation handling mode before sending queued AI messages
        if ($messageModel && $messageModel->sender_type === 'ai') {
            $isHandoffAck = ! empty($messageModel->metadata['is_handoff_acknowledgement']);
            if ($conversation && ($conversation->handling_mode !== 'ai' && ! $isHandoffAck)) {
                Log::info("SendWhatsAppMessage: Suppressing queued AI message {$messageModel->id} because conversation {$conversation->id} is in '{$conversation->handling_mode}' mode.");
                if (! in_array($messageModel->status, ['sent', 'delivered', 'read'])) {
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
                    $stillQueued = Message::where('business_id', $this->businessId)
                        ->where('conversation_id', $messageModel->conversation_id)
                        ->whereIn('id', $required)
                        ->where('status', 'queued')
                        ->exists();
                    if ($stillQueued && $this->attempts() < $this->tries) {
                        // The summary this message follows is still being (re)sent: wait for it.
                        $this->release($this->retryDelaySeconds());

                        return;
                    }
                    $kernelSuppression = 'prerequisite_message_not_sent';
                }
            }
            if ($kernelSuppression !== null) {
                Log::info("SendWhatsAppMessage: Suppressing queued AI message {$messageModel->id}: {$kernelSuppression}.");
                if (! in_array($messageModel->status, ['sent', 'delivered', 'read'])) {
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
        }

        $business = Business::find($this->businessId);
        $transportFeature = ($connection && $connection->isMetaCloud()) ? 'meta_cloud_api' : 'baileys_gateway';
        if ($business && ! $business->hasFeature($transportFeature)) {
            Log::warning("Cannot send WhatsApp message: Business {$this->businessId} does not have {$transportFeature} feature enabled");
            if ($messageModel && ! in_array($messageModel->status, ['sent', 'delivered', 'read'])) {
                $messageModel->update([
                    'status' => 'failed',
                    'metadata' => array_merge($messageModel->metadata ?? [], [
                        'failure_reason' => 'transport_feature_disabled',
                        'failed_at' => now()->toIso8601String(),
                    ]),
                ]);
                $this->flagForAttention($conversation, $messageModel);
            }

            return;
        }

        $isConnected = $connection && ($connection->status === 'connected' || ($connection->isMetaCloud() && ! empty($connection->meta_phone_number_id)));
        if (! $isConnected) {
            Log::warning("Cannot send WhatsApp message: Business {$this->businessId} connection is not connected");
            if ($messageModel && ! in_array($messageModel->status, ['sent', 'delivered', 'read'])) {
                $messageModel->update([
                    'status' => 'failed',
                    'metadata' => array_merge($messageModel->metadata ?? [], [
                        'failure_reason' => 'whatsapp_disconnected',
                        'failed_at' => now()->toIso8601String(),
                    ]),
                ]);
                $this->flagForAttention($conversation, $messageModel);
            }

            return;
        }

        $target = $this->options['to_jid'] ?? $this->toPhone;
        $result = $gateway->sendMessage($connection, $target, $this->content, $this->options);

        // A temporary failure (rate limit, Meta error, connection problem) is tried again after the backoff;
        // the message stays queued meanwhile. Only the last attempt, or a failure that will not change,
        // marks the message failed.
        if (empty($result['success']) && ($result['retryable'] ?? false) === true && $this->attempts() < $this->tries) {
            Log::warning("SendWhatsAppMessage: temporary send failure for business {$this->businessId} (attempt {$this->attempts()} of {$this->tries}); retrying.", [
                'status_code' => $result['status_code'] ?? null,
            ]);
            $this->release($this->retryDelaySeconds());

            return;
        }

        if ($messageModel) {
            if (! empty($result['success'])) {
                $canonicalMessageId = $result['message_id'] ?? $result['messageId'] ?? $messageModel->whatsapp_message_id;
                $updates = ['whatsapp_message_id' => $canonicalMessageId];
                if ($messageModel->status === 'queued') {
                    $updates['status'] = 'sent';
                }
                $messageModel->update($updates);
            } else {
                if (! in_array($messageModel->status, ['sent', 'delivered', 'read'])) {
                    $messageModel->update([
                        'status' => 'failed',
                        'metadata' => array_merge($messageModel->metadata ?? [], [
                            'failure_reason' => 'gateway_send_failed',
                            'gateway_error' => $result['error'] ?? 'unknown_gateway_error',
                            'failed_at' => now()->toIso8601String(),
                        ]),
                    ]);
                    $this->flagForAttention($conversation, $messageModel);
                }
            }
        }
    }

    private function retryDelaySeconds(): int
    {
        return (int) ($this->backoff[$this->attempts() - 1] ?? end($this->backoff));
    }

    /**
     * A reply the customer will never receive must not go unnoticed: flag the chat so the restaurant
     * sees it. Operator-written messages already show their failed state to the operator who sent them.
     */
    private function flagForAttention(?\App\Models\Conversation $conversation, Message $message): void
    {
        if ($conversation && in_array($message->sender_type, ['ai', 'agent', 'system'], true)) {
            $conversation->update(['ai_status' => 'needs_attention']);
        }
    }
}
