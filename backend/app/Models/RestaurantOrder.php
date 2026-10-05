<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class RestaurantOrder extends Model
{
    use BelongsToBusiness, HasFactory, HasUuids;

    protected $fillable = [
        'business_id',
        'order_number',
        'customer_id',
        'conversation_id',
        'status',
        'fulfillment_type',
        'delivery_address',
        'area',
        'subtotal',
        'delivery_fee',
        'discount',
        'total',
        'payment_method',
        'payment_status',
        'payment_receipt_path',
        'payment_reference',
        'payment_verified_at',
        'payment_verified_by',
        'payment_rejected_at',
        'payment_rejection_reason',
        'table_number',
        'table_session_id',
        'source',
        'is_test',
        'idempotency_key',
        'tracking_token_hash',
        'encrypted_tracking_token',
        'notes',
        'placed_at',
        'completed_at',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'kitchen_handed_off_at',
        'kitchen_handed_off_by',
    ];

    protected $casts = [
        'subtotal' => 'float',
        'delivery_fee' => 'float',
        'discount' => 'float',
        'total' => 'float',
        'is_test' => 'boolean',
        'placed_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'kitchen_handed_off_at' => 'datetime',
        'payment_verified_at' => 'datetime',
        'payment_rejected_at' => 'datetime',
    ];

    public function statusEvents(): HasMany
    {
        return $this->hasMany(RestaurantOrderStatusEvent::class, 'order_id')->orderBy('created_at', 'asc');
    }

    public function cancelledByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function kitchenHandedOffBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'kitchen_handed_off_by');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(RestaurantOrderItem::class);
    }

    public function tableSession(): BelongsTo
    {
        return $this->belongsTo(RestaurantTableSession::class, 'table_session_id');
    }

    public function changeRequests(): HasMany
    {
        return $this->hasMany(RestaurantOrderChangeRequest::class, 'restaurant_order_id');
    }

    public function billingEntry(): HasOne
    {
        return $this->hasOne(OrderBillingEntry::class, 'restaurant_order_id');
    }

    /**
     * Scope query to exclude test/sandbox orders.
     */
    public function scopeNonTest($query)
    {
        return $query->where('is_test', false);
    }

    /**
     * Scope query to legitimate non-test operational placed orders (excludes cancelled).
     */
    public function scopeOperational($query)
    {
        return $query->where('is_test', false)
            ->where('status', '!=', 'cancelled');
    }

    /**
     * Scope query to settled/earned revenue eligible orders.
     * Rule: non-test, non-cancelled, and either paid OR completed COD.
     */
    public function scopeRevenueEligible($query)
    {
        return $query->where('is_test', false)
            ->where('status', '!=', 'cancelled')
            ->where(function ($q) {
                $q->where('payment_status', 'paid')
                    ->orWhere(function ($sub) {
                        $sub->whereRaw('LOWER(payment_method) = ?', ['cod'])
                            ->where('status', 'completed');
                    });
            });
    }
}
