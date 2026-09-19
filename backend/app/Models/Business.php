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
        'plan',
        'payment_settings',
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

    public function setFeatureOverride(string $featureKey, ?bool $enabled, ?string $reason = null): void
    {
        $meta = $this->metadata ?? [];
        $overrides = $meta['feature_overrides'] ?? [];

        if ($enabled === null) {
            unset($overrides[$featureKey]);
        } else {
            $overrides[$featureKey] = [
                'enabled' => $enabled,
                'reason' => $reason ?? '',
                'updated_at' => now()->toIso8601String(),
            ];
        }

        $meta['feature_overrides'] = $overrides;
        $this->metadata = $meta;
        $this->save();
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

        // 3. Subscription plan entitlement - missing plan or unknown plan MUST fail closed (Item 12)
        $plan = $this->plan ?? ($this->metadata['plan'] ?? null);
        if ($plan === null) {
            // High-tier & add-on features strictly fail closed without an explicit plan
            if (in_array($featureKey, ['ai_bot', 'analytics', 'voice_ordering', 'broadcast', 'menu_flyer_processing'], true)) {
                return false;
            }
            // For standard/base connectivity features in unconfigured/legacy setups
            return in_array($featureKey, ['baileys_gateway', 'meta_cloud_api', 'whatsapp_gateway', 'catalog_sync', 'order_placement'], true);
        }

        return match ($plan) {
            'Starter' => in_array($featureKey, ['baileys_gateway', 'ai_bot', 'catalog_sync', 'order_placement', 'whatsapp_gateway'], true),
            'Pro' => in_array($featureKey, ['baileys_gateway', 'meta_cloud_api', 'ai_bot', 'catalog_sync', 'order_placement', 'analytics', 'menu_flyer_processing', 'whatsapp_gateway'], true),
            'Business' => true,
            default => false,
        };
    }

    public function isAiEnabled(): bool
    {
        // AI bot feature must be entitled and not disabled via admin override
        if (!$this->hasFeature('ai_bot')) {
            return false;
        }

        if (isset($this->metadata['ai_active'])) {
            return (bool) $this->metadata['ai_active'];
        }

        return (bool) ($this->ai_enabled ?? $this->metadata['ai_enabled'] ?? false);
    }

    public function setMetadataAttribute($value): void
    {
        $current = is_array($this->metadata) ? $this->metadata : (is_string($this->attributes['metadata'] ?? null) ? (json_decode($this->attributes['metadata'], true) ?: []) : []);
        $new = is_array($value) ? $value : (is_string($value) ? (json_decode($value, true) ?: []) : []);

        if (isset($current['payment_settings']) && !array_key_exists('payment_settings', $new)) {
            $new['payment_settings'] = $current['payment_settings'];
        }
        if (isset($current['feature_overrides']) && !array_key_exists('feature_overrides', $new)) {
            $new['feature_overrides'] = $current['feature_overrides'];
        }

        $this->attributes['metadata'] = json_encode($new);
    }

    public function getPlanAttribute(): ?string
    {
        return $this->attributes['plan'] ?? ($this->metadata['plan'] ?? null);
    }

    public function setPlanAttribute(?string $value): void
    {
        $this->attributes['plan'] = $value;
    }

    public function getPaymentSettingsAttribute(): ?array
    {
        return $this->metadata['payment_settings'] ?? null;
    }

    public function setPaymentSettingsAttribute(?array $value): void
    {
        $meta = is_array($this->metadata) ? $this->metadata : (is_string($this->attributes['metadata'] ?? null) ? (json_decode($this->attributes['metadata'], true) ?: []) : []);
        if ($value === null) {
            unset($meta['payment_settings']);
        } else {
            $meta['payment_settings'] = $value;
        }
        $this->attributes['metadata'] = json_encode($meta);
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
