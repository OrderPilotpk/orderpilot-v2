<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use App\Support\StorefrontHostname;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessStorefrontDomain extends Model
{
    use HasFactory, HasUuid;

    protected $table = 'business_storefront_domains';

    protected $fillable = ['business_id', 'hostname', 'is_active', 'is_verified', 'is_primary', 'verified_at'];

    protected static function booted(): void
    {
        static::saving(function (self $domain): void {
            $domain->hostname = StorefrontHostname::normalize((string) $domain->hostname);
        });
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'is_verified' => 'boolean', 'is_primary' => 'boolean', 'verified_at' => 'datetime'];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
