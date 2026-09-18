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

    public function getFeatureOverride(string $featureKey): ?bool
    {
        $overrides = $this->metadata['feature_overrides'] ?? [];
        if (isset($overrides[$featureKey]) && is_array($overrides[$featureKey])) {
            return $overrides[$featureKey]['enabled'] ?? null;
        }
        return isset($overrides[$featureKey]) ? (bool) $overrides[$featureKey] : null;
    }

    public function getFeatureOverrideReason(string $featureKey): string
    {
        $overrides = $this->metadata['feature_overrides'] ?? [];
        if (isset($overrides[$featureKey]) && is_array($overrides[$featureKey])) {
            return (string) ($overrides[$featureKey]['reason'] ?? '');
        }
        return '';
    }

    public function hasFeature(string $featureKey): bool
    {
        // 1. Explicit Admin Override has highest precedence
        $override = $this->getFeatureOverride($featureKey);
        if ($override !== null) {
            return $override;
        }

        // 2. Broadcast and voice ordering features require explicit SuperAdmin override or add-on
        if ($featureKey === 'broadcast' || $featureKey === 'voice_ordering') {
            return false;
        }

        // 3. Vertical capability or metadata capability fallback
        if (in_array($featureKey, $this->capabilities(), true)) {
            return true;
        }

        // 4. Subscription plan fallback
        $plan = $this->plan ?? ($this->metadata['plan'] ?? 'Pro');
        return match ($plan) {
            'Starter' => in_array($featureKey, ['baileys_gateway', 'ai_bot', 'catalog_sync', 'order_placement', 'whatsapp_gateway']),
            'Pro' => in_array($featureKey, ['baileys_gateway', 'meta_cloud_api', 'ai_bot', 'catalog_sync', 'order_placement', 'analytics', 'whatsapp_gateway']),
            'Business' => true,
            default => true,
        };
    }

    public function isAiEnabled(): bool
    {
        // If AI bot feature is disabled via admin override, force disable AI
        if (!$this->hasFeature('ai_bot')) {
            return false;
        }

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
        return $this->hasFeature($capability);
    }
}
