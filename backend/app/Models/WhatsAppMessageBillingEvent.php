<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A minimal billing fact from one signed Meta Cloud status webhook (see the migration and MetaBillingStatusRecorder).
 * Evidence only: it carries no amount and is never charged to anyone. Rows are written once and never updated. Phase 5: a
 * later signed event with the same status is kept as a further row only when it carries evidence no stored row has
 * (unique per message, status and evidence fingerprint); see MetaBillingStatusRecorder.
 */
class WhatsAppMessageBillingEvent extends Model
{
    use BelongsToBusiness, HasUuid;

    public const CAPTURE_VERSION = 'v1';

    protected $table = 'whatsapp_message_billing_events';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'billable' => 'boolean',
        'error_codes' => 'array',
        'provider_status_at' => 'datetime',
        'conversation_expires_at' => 'datetime',
        'received_at' => 'datetime',
    ];

    /** The signed evidence fields of a status (Phase 5). Received time, ids and capture metadata are not evidence. */
    public const EVIDENCE_FIELDS = [
        'provider_status_at', 'billable', 'pricing_model', 'pricing_category', 'pricing_type', 'conversation_id',
        'conversation_origin_type', 'conversation_expires_at', 'recipient_hash', 'recipient_country_code', 'error_codes',
    ];

    /**
     * The evidence of a row in one canonical form, from an insert array or a raw database row (SQLite and PostgreSQL return
     * booleans, timestamps and JSON differently). Used for the fingerprint and to decide whether a later event adds evidence.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, bool|string|null>
     */
    public static function evidenceOf(array $row): array
    {
        $out = [];
        foreach (self::EVIDENCE_FIELDS as $field) {
            $value = $row[$field] ?? null;
            $out[$field] = match (true) {
                $value === null || $value === '' => null,
                $field === 'billable' => (bool) $value,
                in_array($field, ['provider_status_at', 'conversation_expires_at'], true) => CarbonImmutable::parse($value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : (string) $value, 'UTC')->format('Y-m-d H:i:s'),
                $field === 'error_codes' => json_encode(is_array($value) ? array_values($value) : json_decode((string) $value, true)),
                default => (string) $value,
            };
        }

        return $out;
    }

    /** @param  array<string, mixed>  $row */
    public static function evidenceHash(array $row): string
    {
        return hash('sha256', json_encode(self::evidenceOf($row), JSON_THROW_ON_ERROR));
    }
}
