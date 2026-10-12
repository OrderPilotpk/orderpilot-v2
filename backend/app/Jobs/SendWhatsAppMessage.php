<?php

namespace App\Jobs;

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
        $messageModel = null;

        if ($clientMessageId) {
            $messageModel = Message::where('business_id', $this->businessId)
                ->where('client_message_id', $clientMessageId)
                ->first();
        }

        // 1. Recheck current conversation handling mode before sending queued AI messages
        if ($messageModel && $messageModel->sender_type === 'ai') {
            $conversation = \App\Models\Conversation::find($messageModel->conversation_id);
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

        $isConnected = $connection && ($connection->status === 'connected' || ($connection->isMetaCloud() && ! empty($connection->meta_phone_number_id)));
        if (! $isConnected) {
            Log::warning("Cannot send WhatsApp message: Business {$this->businessId} connection is not connected");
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

        $target = $this->options['to_jid'] ?? $this->toPhone;
        $result = $gateway->sendMessage($connection, $target, $this->content, $this->options);

        if ($messageModel) {
            if (! empty($result['success'])) {
                $canonicalMessageId = $result['message_id'] ?? $result['messageId'] ?? $messageModel->whatsapp_message_id;
                $updates = ['whatsapp_message_id' => $canonicalMessageId];
                if ($messageModel->status === 'queued') {
                    $updates['status'] = 'sent';
                }
                $messageModel->update($updates);
            } else {
                if (! in_array($messageModel->status, ['delivered', 'read'])) {
                    $messageModel->update([
                        'status' => 'failed',
                        'metadata' => array_merge($messageModel->metadata ?? [], [
                            'failure_reason' => 'gateway_send_failed',
                            'gateway_error' => $result['error'] ?? 'unknown_gateway_error',
                            'failed_at' => now()->toIso8601String(),
                        ]),
                    ]);
                }
            }
        }
    }
}
