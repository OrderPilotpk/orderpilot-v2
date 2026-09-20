<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use App\Enums\BusinessType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Business extends Model
{
    use HasFactory, HasUuid, SoftDeletes;

    protected $fillable = [
        'name',
        'slug',
        'type',
        'phone',
        'currency',
        'timezone',
        'is_active',
        'approval_status',
        'requested_plan',
        'trial_ends_at',
        'ai_enabled',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'type' => BusinessType::class,
            'is_active' => 'boolean',
            'ai_enabled' => 'boolean',
            'trial_ends_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function isPendingApproval(): bool
    {
        return ($this->approval_status ?? 'approved') === 'pending';
    }

    public function isTrialExpired(): bool
    {
        if (!$this->trial_ends_at) {
            return false;
        }

        // If there's an active paid subscription, trial expiration doesn't block access
        $activeSub = $this->relationLoaded('activeSubscription')
            ? $this->activeSubscription
            : $this->activeSubscription()->with('plan')->first();

        if ($activeSub && $activeSub->status === 'active' && $activeSub->amount > 0) {
            return false;
        }

        return now()->greaterThan($this->trial_ends_at);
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

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function latestSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)->latestOfMany();
    }

    public function activeSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)
            ->whereIn('status', ['active', 'trialing', 'grace_period'])
            ->latestOfMany();
    }

    public function hasFeature(string $featureKey): bool
    {
        // 1. Explicit Admin Override has highest precedence
        $override = $this->getFeatureOverride($featureKey);
        if ($override !== null) {
            return $override;
        }

        // 2. Dynamic DB Active Subscription Plan check
        $activeSub = $this->relationLoaded('activeSubscription')
            ? $this->activeSubscription
            : $this->activeSubscription()->with('plan')->first();

        if ($activeSub && $activeSub->plan) {
            return $activeSub->plan->hasFeature($featureKey);
        }

        // 3. Broadcast and voice ordering require explicit plan support or override
        if ($featureKey === 'broadcast' || $featureKey === 'voice_ordering') {
            return false;
        }

        // 4. Vertical capability or metadata capability fallback
        if (in_array($featureKey, $this->capabilities(), true)) {
            return true;
        }

        // 5. Subscription plan metadata fallback
        $plan = $this->metadata['plan'] ?? 'Pro';
        return match ($plan) {
            'Starter' => in_array($featureKey, ['baileys_gateway', 'catalog_sync', 'order_placement', 'whatsapp_gateway']),
            'Pro' => in_array($featureKey, ['baileys_gateway', 'meta_cloud_api', 'ai_bot', 'catalog_sync', 'order_placement', 'analytics', 'knowledge_faqs', 'whatsapp_gateway']),
            'Business' => true,
            default => true,
        };
    }

    public function isAiEnabled(): bool
    {
        // 1. If subscription is expired, auto-pause AI bot
        $latestSub = $this->relationLoaded('latestSubscription')
            ? $this->latestSubscription
            : $this->latestSubscription()->first();

        if ($latestSub && $latestSub->status === 'expired') {
            return false;
        }

        // 2. If AI bot feature is disabled via admin override or plan, force disable AI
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
