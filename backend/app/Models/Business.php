<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use App\Enums\BusinessType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Business extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'name',
        'slug',
        'type',
        'phone',
        'currency',
        'timezone',
        'is_active',
        'ai_enabled',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'type' => BusinessType::class,
            'is_active' => 'boolean',
            'ai_enabled' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function isAiEnabled(): bool
    {
        if (isset($this->metadata['ai_active'])) {
            return (bool) $this->metadata['ai_active'];
        }
        return (bool) ($this->ai_enabled ?? $this->metadata['ai_enabled'] ?? true);
    }

    public function members(): HasMany
    {
        return $this->hasMany(BusinessMember::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'business_members')
            ->withPivot('role', 'is_active')
            ->withTimestamps();
    }

    public function hours(): HasMany
    {
        return $this->hasMany(BusinessHour::class);
    }

    public function whatsappConnection(): HasOne
    {
        return $this->hasOne(WhatsAppConnection::class);
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function menuCategories(): HasMany
    {
        return $this->hasMany(MenuCategory::class);
    }

    public function menuItems(): HasMany
    {
        return $this->hasMany(MenuItem::class);
    }

    public function knowledgeSources(): HasMany
    {
        return $this->hasMany(KnowledgeSource::class);
    }

    public function knowledgeFaqs(): HasMany
    {
        return $this->hasMany(KnowledgeFaq::class);
    }

    /**
     * Get all active capabilities for this business based on its vertical and metadata overrides.
     */
    public function capabilities(): array
    {
        $defaultCaps = $this->type instanceof BusinessType
            ? $this->type->capabilities()
            : BusinessType::from($this->type)->capabilities();

        if (isset($this->metadata['capabilities']) && is_array($this->metadata['capabilities'])) {
            return array_values(array_unique(array_merge($defaultCaps, $this->metadata['capabilities'])));
        }

        return $defaultCaps;
    }

    public function hasCapability(string $capability): bool
    {
        return in_array($capability, $this->capabilities(), true);
    }
}
