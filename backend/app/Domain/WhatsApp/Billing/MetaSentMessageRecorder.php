<?php

namespace App\Domain\WhatsApp\Billing;

use App\Models\WhatsAppConnection;
use App\Models\WhatsAppMessageSend;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes the one-line record of a message Meta has just accepted (see the whatsapp_message_sends migration). It must never get in the
 * way of sending: it swallows every failure (logged without any message content), and a message Meta did not accept is never recorded.
 */
class MetaSentMessageRecorder
{
    public function record(WhatsAppConnection $connection, ?string $providerMessageId, bool $isTemplate): void
    {
        try {
            $phoneNumberId = (string) ($connection->meta_phone_number_id ?: $connection->phone_number_id);
            if ($providerMessageId === null || $providerMessageId === '' || $phoneNumberId === '' || $connection->business_id === null) {
                return;
            }
            // Its own transaction (a savepoint when nested): on PostgreSQL a failed statement aborts the enclosing transaction, so a
            // failure here (or a duplicate from a retry) must roll back only itself and never disturb the caller.
            DB::transaction(fn () => WhatsAppMessageSend::query()->firstOrCreate(
                ['phone_number_id' => $phoneNumberId, 'provider_message_id' => $providerMessageId],
                ['business_id' => (string) $connection->business_id, 'kind' => $isTemplate ? WhatsAppMessageSend::KIND_TEMPLATE : WhatsAppMessageSend::KIND_SERVICE, 'sent_at' => now()],
            ));
        } catch (Throwable $e) {
            Log::warning('Could not record a sent WhatsApp message for usage counting', ['connection_id' => $connection->id ?? null, 'error' => class_basename($e)]);
        }
    }
}
