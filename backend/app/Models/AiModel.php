<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiModel extends Model
{
    use HasFactory, HasUuid;

    public const PROVIDER_GEMINI = 'gemini';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_DISABLED = 'disabled';

    public const STATUS_DEPRECATED = 'deprecated';

    public const APPROVAL_DISCOVERED = 'discovered';

    public const APPROVAL_APPROVED = 'approved';

    protected $fillable = [
        'provider',
        'provider_model_id',
        'display_name',
        'tier',
        'status',
        'enabled_for_businesses',
        'is_default',
        'capabilities',
        'metadata',
        'approval_status', 'is_preview', 'is_internal', 'fallback_only',
        'runtime_compatible', 'business_selectable', 'discovered_at',
    ];

    protected function casts(): array
    {
        return [
            'enabled_for_businesses' => 'boolean',
            'is_default' => 'boolean',
            'capabilities' => 'array',
            'metadata' => 'array',
            'is_preview' => 'boolean', 'is_internal' => 'boolean', 'fallback_only' => 'boolean',
            'runtime_compatible' => 'boolean', 'business_selectable' => 'boolean',
            'discovered_at' => 'datetime',
        ];
    }

    public function isRuntimeCompatible(): bool
    {
        if ($this->runtime_compatible !== null) {
            return (bool) $this->runtime_compatible;
        }

        return ($this->capabilities ?? []) === [] || in_array('function_calling', $this->capabilities ?? [], true);
    }

    public function isBusinessSelectable(): bool
    {
        if ($this->business_selectable !== null) {
            return (bool) $this->business_selectable;
        }

        return (bool) $this->enabled_for_businesses && $this->isRuntimeCompatible() && $this->status === self::STATUS_ACTIVE;
    }

    public function isRuntimeEligibleForBusiness(): bool
    {
        return $this->provider === self::PROVIDER_GEMINI
            && $this->status === self::STATUS_ACTIVE
            && $this->approval_status === self::APPROVAL_APPROVED
            && (bool) ($this->runtime_compatible ?? $this->isRuntimeCompatible())
            && (bool) ($this->business_selectable ?? $this->isBusinessSelectable())
            && (bool) $this->enabled_for_businesses
            && ! (bool) $this->is_internal
            && ! (bool) $this->fallback_only;
    }

    public function pricingVersions(): HasMany
    {
        return $this->hasMany(AiModelPricingVersion::class);
    }

    public function businessAiSettings(): HasMany
    {
        return $this->hasMany(BusinessAiSetting::class, 'selected_model_id');
    }
}
