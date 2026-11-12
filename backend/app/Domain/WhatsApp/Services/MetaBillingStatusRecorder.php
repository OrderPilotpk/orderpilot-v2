<?php

namespace App\Domain\WhatsApp\Services;

use App\Domain\WhatsApp\Billing\CallingCode;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppMessageBillingEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Keeps the billing facts of a signed Meta Cloud status webhook (plan V1.1 §21.2 D7) — capture only.
 *
 * Called by MetaWebhookController after the signature is verified and the event is attributed to exactly one connection.
 * It is independent of GatewayEventProcessor on purpose: a status that arrives before its Message row exists (which the
 * processor ignores as "unknown_message") is still recorded here, and the gateway-audit cleanup does not remove it.
 *
 * Only whitelisted fields are kept: no message content, no customer name, no recipient number (a keyed hash instead),
 * no Meta error text (codes only). Nothing is priced or charged. Replays and duplicates are ignored by a unique key, so the
 * first delivery of a (message, status) pair wins and webhook retries never create a second row.
 */
final class MetaBillingStatusRecorder
{
    public const CAPTURED = 'captured';

    public const DUPLICATE = 'duplicate';

    public const DISABLED = 'disabled';

    public const INVALID = 'invalid';

    public function enabled(): bool
    {
        return (bool) config('services.meta.billing_capture_enabled', false);
    }

    /** @param  array<string, mixed>  $status  one element of Meta's value.statuses[] */
    public function record(WhatsAppConnection $connection, ?string $phoneNumberId, array $status): string
    {
        if (! $this->enabled()) {
            return self::DISABLED;
        }

        $messageId = $this->string($status['id'] ?? null, 255);
        $state = $this->string($status['status'] ?? null, 32);
        $number = $this->string($phoneNumberId ?? $connection->meta_phone_number_id ?? $connection->phone_number_id, 64);
        if ($messageId === null || $state === null || $number === null || $connection->business_id === null) {
            return self::INVALID;
        }

        $pricing = is_array($status['pricing'] ?? null) ? $status['pricing'] : [];
        $conversation = is_array($status['conversation'] ?? null) ? $status['conversation'] : [];
        $origin = is_array($conversation['origin'] ?? null) ? $conversation['origin'] : [];

        // Its own transaction (a savepoint when nested): on PostgreSQL a failed statement aborts the enclosing transaction,
        // so a capture failure must roll back only itself and never break the webhook's own processing.
        $inserted = DB::transaction(fn (): int => WhatsAppMessageBillingEvent::withoutGlobalScopes()->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'business_id' => (string) $connection->business_id,
            'whatsapp_connection_id' => (string) $connection->id,
            'phone_number_id' => $number,
            'provider_message_id' => $messageId,
            'status' => strtolower($state),
            'provider_status_at' => $this->timestamp($status['timestamp'] ?? null),
            'billable' => array_key_exists('billable', $pricing) && is_bool($pricing['billable']) ? $pricing['billable'] : null,
            'pricing_model' => $this->string($pricing['pricing_model'] ?? null, 32),
            'pricing_category' => $this->string($pricing['category'] ?? null, 64),
            'pricing_type' => $this->string($pricing['type'] ?? null, 64),
            'conversation_id' => $this->string($conversation['id'] ?? null, 255),
            'conversation_origin_type' => $this->string($origin['type'] ?? null, 64),
            'conversation_expires_at' => $this->timestamp($conversation['expiration_timestamp'] ?? null),
            'recipient_hash' => $this->recipientHash($status['recipient_id'] ?? null),
            // Phase 5: the market Meta prices the message in (calling code only, e.g. "92"), never the number itself.
            'recipient_country_code' => CallingCode::of(is_string($status['recipient_id'] ?? null) ? $status['recipient_id'] : null),
            'error_codes' => $this->errorCodes($status['errors'] ?? null),
            'capture_version' => WhatsAppMessageBillingEvent::CAPTURE_VERSION,
            'received_at' => now(),
        ]));

        return $inserted > 0 ? self::CAPTURED : self::DUPLICATE;
    }

    private function string(mixed $value, int $max): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private function timestamp(mixed $value): ?string
    {
        if (! is_numeric($value) || (int) $value <= 0) {
            return null;
        }

        return CarbonImmutable::createFromTimestampUTC((int) $value)->toDateTimeString();
    }

    /** A keyed hash, so the same customer can be correlated per business without storing the number. */
    private function recipientHash(mixed $recipient): ?string
    {
        $recipient = $this->string($recipient, 64);

        return $recipient === null ? null : hash_hmac('sha256', $recipient, (string) config('app.key'));
    }

    /** Meta error codes only; titles and messages may echo customer content and are not kept. */
    private function errorCodes(mixed $errors): ?string
    {
        if (! is_array($errors)) {
            return null;
        }
        $codes = array_values(array_filter(array_map(
            fn ($error) => is_array($error) && is_numeric($error['code'] ?? null) ? (int) $error['code'] : null,
            $errors,
        ), fn ($code) => $code !== null));

        return $codes === [] ? null : json_encode(array_slice($codes, 0, 10));
    }
}
