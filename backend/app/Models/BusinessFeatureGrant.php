<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** A complimentary feature grant: reason and expiry required; inert once expired or revoked (spec 7.5). */
class BusinessFeatureGrant extends Model
{
    use HasUuid;

    protected $fillable = ['business_id', 'feature_key', 'reason', 'expires_at', 'granted_by_id', 'revoked_at', 'revoked_by_id', 'revoke_reason'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'revoked_at' => 'datetime'];
    }
}
