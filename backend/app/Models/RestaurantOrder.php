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
        'commercial_model',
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

    protected static function booted(): void
    {
        // Safety net for any creation path that did not pin explicitly (seeders, factories, future code): the order is pinned to the
        // model in force at creation. An unresolvable model leaves the pin empty, which the resolver treats as "no billing treatment".
        static::creating(function (self $order) {
            if (empty($order->commercial_model) && ! empty($order->business_id)) {
                $order->commercial_model = app(\App\Domain\CommercialBilling\BillingModeService::class)->modelOrNull((string) $order->business_id);
            }
        });
        // The pin is written once, at creation, and never changed (no later switch, retry or backfill may rewrite it).
        static::updating(function (self $order) {
            if ($order->isDirty('commercial_model')) {
                throw new \App\Domain\CommercialBilling\CommercialAccountingException('ORDER_COMMERCIAL_MODEL_IMMUTABLE: The commercial model of an order is fixed when it is created.');
            }
        });
    }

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
