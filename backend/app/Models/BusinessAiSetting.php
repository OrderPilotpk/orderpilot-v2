<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessAiSetting extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    public const PROVIDER_GEMINI = 'gemini';

    public const PROVIDER_MODE_MANAGED = 'managed';

    public const PROVIDER_MODE_BUSINESS_API = 'business_api';

    public const CONFIGURED_BY_OWNER = 'owner';

    public const CONFIGURED_BY_SUPER_ADMIN = 'super_admin';

    public const CONFIGURED_BY_SYSTEM = 'system';

    public const CONNECTION_UNVERIFIED = 'unverified';

    public const CONNECTION_CONNECTED = 'connected';

    public const CONNECTION_ERROR = 'error';

    public const CONNECTION_DISABLED = 'disabled';

    protected $fillable = [
        'business_id',
        'provider',
        'provider_mode',
        'selected_model_id',
        'configured_by_type',
        'configured_by_id',
        'connection_status',
        'last_verified_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'last_verified_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function selectedModel(): BelongsTo
    {
        return $this->belongsTo(AiModel::class, 'selected_model_id');
    }

    public function configuredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'configured_by_id');
    }
}
