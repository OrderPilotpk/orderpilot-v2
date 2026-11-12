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
 * no Meta error text (codes only). Nothing is priced or charged. Replays and duplicates are ignored: an event whose
 * evidence is already held by a stored row of the same (message, status) is a duplicate, and identical concurrent retries
 * collapse on the unique (business, message, status, evidence fingerprint) key. Phase 5 review: a later same-status event
 * that ADDS evidence (e.g. pricing or a recipient the first lacked) is kept as a further immutable row, at most
 * MAX_VARIANTS per (message, status). Rows are never updated.
 */
final class MetaBillingStatusRecorder
{
    public const CAPTURED = 'captured';

    public const DUPLICATE = 'duplicate';

    public const DISABLED = 'disabled';

    public const INVALID = 'invalid';

    /** A later same-status event with evidence no stored row had (Phase 5 review). */
    public const ENRICHED = 'enriched';

    /** Too many distinct variants of one (message, status); not stored. */
    public const VARIANT_LIMIT = 'variant_limit';

    public const MAX_VARIANTS = 5;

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

        $row = [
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
        ];
        $row['evidence_hash'] = WhatsAppMessageBillingEvent::evidenceHash($row);

        // Its own transaction (a savepoint when nested): on PostgreSQL a failed statement aborts the enclosing transaction,
        // so a capture failure (lookup or insert) must roll back only itself and never break the webhook's own processing.
        return DB::transaction(function () use ($row, $messageId): string {
            // Phase 5 review: a later signed event with the same status is kept only if it adds evidence that no stored row
            // of that (message, status) already has. Identical retries and less informative repeats are duplicates. A
            // variant is a further immutable row; the ledger counts per message, never per row, so nothing counts twice.
            $stored = WhatsAppMessageBillingEvent::withoutGlobalScopes()->where('business_id', $row['business_id'])
                ->where('provider_message_id', $messageId)->where('status', $row['status'])->toBase()->get();
            $evidence = WhatsAppMessageBillingEvent::evidenceOf($row);
            foreach ($stored as $existing) {
                $known = WhatsAppMessageBillingEvent::evidenceOf((array) $existing);
                if (array_filter($evidence, fn ($value, $field) => $value !== null && $known[$field] !== $value, ARRAY_FILTER_USE_BOTH) === []) {
                    return self::DUPLICATE;
                }
            }
            if ($stored->count() >= self::MAX_VARIANTS) {
                return self::VARIANT_LIMIT; // bounded storage; the disagreement is already visible in the stored variants
            }
            $inserted = WhatsAppMessageBillingEvent::withoutGlobalScopes()->insertOrIgnore($row);

            return match (true) {
                $inserted === 0 => self::DUPLICATE,
                $stored->isEmpty() => self::CAPTURED,
                default => self::ENRICHED,
            };
        });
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
