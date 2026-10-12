<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessAiCredential extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    public const PROVIDER_GEMINI = 'gemini';

    public const TYPE_API_KEY = 'api_key';

    public const STATUS_UNVERIFIED = 'unverified';

    public const STATUS_VALID = 'valid';

    public const STATUS_INVALID = 'invalid';

    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'business_id',
        'provider',
        'credential_type',
        'encrypted_secret',
        'key_last_four',
        'status',
        'verified_at',
        'configured_by_type',
        'configured_by_id',
        'rotated_at',
    ];

    protected $hidden = [
        'encrypted_secret',
    ];

    protected function casts(): array
    {
        return [
            'encrypted_secret' => 'encrypted',
            'verified_at' => 'datetime',
            'rotated_at' => 'datetime',
        ];
    }

    public function configuredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'configured_by_id');
    }
}
