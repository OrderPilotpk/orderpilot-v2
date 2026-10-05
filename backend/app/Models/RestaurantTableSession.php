<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RestaurantTableSession extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = [
        'business_id', 'table_number', 'primary_customer_id', 'status', 'active_slot',
        'session_token_hash', 'encrypted_session_token', 'opened_at', 'last_activity_at', 'closed_at',
        'settled_at', 'settled_by', 'closed_by',
    ];

    protected $hidden = ['session_token_hash', 'encrypted_session_token'];

    protected $casts = [
        'opened_at' => 'datetime',
        'last_activity_at' => 'datetime',
        'closed_at' => 'datetime',
        'settled_at' => 'datetime',
        'active_slot' => 'integer',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function primaryCustomer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'primary_customer_id');
    }

    public function settledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'settled_by');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(RestaurantOrder::class, 'table_session_id');
    }

    public function serviceRequests(): HasMany
    {
        return $this->hasMany(RestaurantTableServiceRequest::class, 'table_session_id');
    }

    public function orderChangeRequests(): HasMany { return $this->hasMany(RestaurantOrderChangeRequest::class, 'table_session_id'); }
}
