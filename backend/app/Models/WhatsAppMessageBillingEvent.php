<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * A minimal billing fact from one signed Meta Cloud status webhook (see the migration and MetaBillingStatusRecorder).
 * Evidence only: it carries no amount and is never charged to anyone. Rows are written once and never updated.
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
}
