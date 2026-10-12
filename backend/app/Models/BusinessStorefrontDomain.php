<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use App\Support\StorefrontHostname;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Model;

class BusinessStorefrontDomain extends Model
{
    use HasFactory, HasUuid;

    protected $table = 'business_storefront_domains';
    protected $fillable = [
        'business_id',
        'hostname',
        'status',
        'dns_target',
        'provider',
        'provider_resource_id',
        'provider_connection_group_id',
        'certificate_reference',
        'domain_ownership_status',
        'certificate_status',
        'deployment_status',
        'provider_metadata',
        'is_active',
        'is_verified',
        'is_primary',
        'verified_at',
        'last_checked_at',
        'last_error',
    ];

    public const STATUS_PENDING_PROVISIONING = 'pending_provisioning';
    public const STATUS_PENDING_DNS = 'pending_dns';
    public const STATUS_PENDING_CERTIFICATE = 'pending_certificate';
    public const STATUS_PENDING_DEPLOYMENT = 'pending_deployment';
    public const STATUS_PENDING_REVALIDATION = 'pending_revalidation';
    public const STATUS_PENDING_DEACTIVATION = 'pending_deactivation';
    public const STATUS_PENDING_DELETION = 'pending_deletion';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_FAILED = 'failed';

    protected static function booted(): void
    {
        static::saving(function (self $domain): void {
            $domain->hostname = StorefrontHostname::normalize((string) $domain->hostname);
        });
    }

    protected function casts(): array
    {
        return [
            'provider_metadata' => 'array',
            'is_active' => 'boolean',
            'is_verified' => 'boolean',
            'is_primary' => 'boolean',
            'verified_at' => 'datetime',
            'last_checked_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->is_active && $this->is_verified;
    }

    public function isReadyForTraffic(): bool
    {
        return $this->isActive();
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
