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
            Log::info("SendWhatsAppMessage: Skipped sending to external gateway for test conversation.");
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

        $isConnected = $connection && ($connection->status === 'connected' || ($connection->isMetaCloud() && !empty($connection->meta_phone_number_id)));
        if (!$isConnected) {
            Log::warning("Cannot send WhatsApp message: Business {$this->businessId} connection is not connected");
            if ($messageModel) {
                $messageModel->update(['status' => 'failed']);
            }
            return;
        }

        $target = $this->options['to_jid'] ?? $this->toPhone;
        $result = $gateway->sendMessage($connection, $target, $this->content, $this->options);

        if ($messageModel) {
            if (!empty($result['success'])) {
                $canonicalMessageId = $result['message_id'] ?? $result['messageId'] ?? $messageModel->whatsapp_message_id;
                $messageModel->update([
                    'status' => 'sent',
                    'whatsapp_message_id' => $canonicalMessageId,
                ]);
            } else {
                $messageModel->update(['status' => 'failed']);
            }
        }
    }
}
