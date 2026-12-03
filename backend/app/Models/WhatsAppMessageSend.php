<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** One message OrderPilot sent through Meta's Cloud API (see the migration). Counting only: no text, no recipient. */
class WhatsAppMessageSend extends Model
{
    use HasUuid;

    public const KIND_SERVICE = 'service';

    public const KIND_TEMPLATE = 'template';

    protected $table = 'whatsapp_message_sends';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['sent_at' => 'datetime'];
}
