<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentConfirmationRequest extends Model
{
    use HasUuids;

    /** Created; the summary has not been delivered to the customer yet. */
    public const STATUS_PENDING_ISSUE = 'pending_issue';

    /** Summary delivered; awaiting the customer's decision. */
    public const STATUS_ISSUED = 'issued';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_DECLINED = 'declined';

    /** Replaced because the order changed or a newer summary was requested. */
    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUS_EXPIRED = 'expired';

    protected $fillable = [
        'business_id', 'conversation_id', 'transaction_id', 'transaction_version', 'fingerprint',
        'summary', 'summary_text', 'requested_by_message_id', 'issued_message_id', 'issued_at', 'preexisting_inbound_ids',
        'expires_at', 'status', 'consumed_by_message_id', 'decision', 'decision_reason', 'order_id', 'active_key',
    ];

    protected function casts(): array
    {
        return [
            'summary' => 'array',
            'preexisting_inbound_ids' => 'array',
            'issued_at' => 'datetime',
            'expires_at' => 'datetime',
            'transaction_version' => 'integer',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(AgentTransaction::class, 'transaction_id');
    }
}
