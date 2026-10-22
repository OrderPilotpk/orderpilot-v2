<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AgentTransaction extends Model
{
    use HasUuids;

    public const TYPE_RESTAURANT_ORDER = 'restaurant_order';

    public const STATE_OPEN = 'open';

    public const STATE_AWAITING_CONFIRMATION = 'awaiting_confirmation';

    public const STATE_COMMITTED = 'committed';

    public const STATE_CANCELLED = 'cancelled';

    public const ACTIVE = 'active';

    protected $fillable = [
        'business_id', 'conversation_id', 'type', 'state', 'version', 'cart_id',
        'fulfillment_type', 'delivery_address', 'payment_method', 'committed_order_id', 'active_key',
    ];

    protected function casts(): array
    {
        return ['version' => 'integer'];
    }

    public function isLive(): bool
    {
        return in_array($this->state, [self::STATE_OPEN, self::STATE_AWAITING_CONFIRMATION], true);
    }

    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }

    public function confirmationRequests(): HasMany
    {
        return $this->hasMany(AgentConfirmationRequest::class, 'transaction_id');
    }
}
