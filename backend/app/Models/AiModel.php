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
    ];

    protected function casts(): array
    {
        return [
            'enabled_for_businesses' => 'boolean',
            'is_default' => 'boolean',
            'capabilities' => 'array',
            'metadata' => 'array',
        ];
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
