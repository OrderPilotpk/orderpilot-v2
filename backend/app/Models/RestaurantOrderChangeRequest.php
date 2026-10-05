<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RestaurantOrderChangeRequest extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['business_id', 'table_session_id', 'restaurant_order_id', 'type', 'status', 'active_slot', 'reason_code', 'customer_note', 'requested_at', 'acknowledged_at', 'acknowledged_by', 'rejected_at', 'rejected_by', 'rejection_reason', 'resolved_at', 'resolved_by', 'resolution_note'];

    protected $casts = ['active_slot' => 'integer', 'requested_at' => 'datetime', 'acknowledged_at' => 'datetime', 'rejected_at' => 'datetime', 'resolved_at' => 'datetime'];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function tableSession(): BelongsTo
    {
        return $this->belongsTo(RestaurantTableSession::class, 'table_session_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(RestaurantOrder::class, 'restaurant_order_id');
    }

    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
