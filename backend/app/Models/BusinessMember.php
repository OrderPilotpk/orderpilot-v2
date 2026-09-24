<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use App\Enums\BusinessMemberRole;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessMember extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'business_id',
        'user_id',
        'role',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    protected function role(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: fn ($value) => $value instanceof BusinessMemberRole
                ? $value
                : (BusinessMemberRole::tryFrom(strtolower(trim((string) $value))) ?? BusinessMemberRole::OPERATOR),
            set: fn ($value) => $value instanceof BusinessMemberRole
                ? $value->value
                : strtolower(trim((string) $value))
        );
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
