<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiSpendReservation extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    protected $table = 'business_ai_spend_reservations';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_RELEASED = 'released';

    public const STATUS_EXPIRED = 'expired';

    protected $fillable = [
        'business_id', 'ai_run_id', 'conversation_id', 'provider', 'provider_mode', 'billing_type',
        'reserved_amount_pkr', 'actual_billable_amount_pkr', 'status', 'expires_at', 'settled_at',
        'released_at', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'reserved_amount_pkr' => 'decimal:12',
            'actual_billable_amount_pkr' => 'decimal:12',
            'expires_at' => 'datetime', 'settled_at' => 'datetime', 'released_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function providerCalls(): HasMany
    {
        return $this->hasMany(AiProviderCall::class, 'spend_reservation_id');
    }
}
