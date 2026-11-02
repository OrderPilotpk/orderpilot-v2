<?php

namespace App\Models;

use App\Domain\Billing\BillingContractResolver;
use App\Domain\MultiTenancy\Traits\HasUuid;
use App\Enums\BusinessType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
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
        'commercial_billing_status',
        'approval_status',
        'requested_plan',
        'trial_ends_at',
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
            'commercial_billing_status' => 'string',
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
        if (! $this->trial_ends_at) {
            return false;
        }

        if (in_array($this->approval_status, ['pending', 'rejected'], true)) {
            return false;
        }

        // If there's an active paid subscription, trial expiration doesn't block access
        $activeSub = $this->relationLoaded('activeSubscription')
            ? $this->activeSubscription
            : $this->activeSubscription()->with('plan')->first();

        if ($activeSub && $activeSub->status === 'active' && $activeSub->amount > 0) {
            return false;
        }

        return now()->greaterThanOrEqualTo($this->trial_ends_at);
    }

    public function isTrialActive(): bool
    {
        if (! $this->trial_ends_at) {
            return false;
        }

        if (($this->approval_status ?? 'approved') !== 'approved') {
            return false;
        }

        if (! $this->is_active) {
            return false;
        }

        $activeSub = $this->relationLoaded('activeSubscription')
            ? $this->activeSubscription
            : $this->activeSubscription()->with('plan')->first();

        if ($activeSub && $activeSub->status === 'active' && $activeSub->amount > 0) {
            return false;
        }

        return now()->lessThan($this->trial_ends_at);
    }

    public function scopeTrialActive(Builder $query): Builder
    {
        return $query->where(function ($q) {
                $q->where('approval_status', 'approved')->orWhereNull('approval_status');
            })
            ->where('is_active', true)
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '>', now())
            ->whereDoesntHave('subscriptions', function ($subQuery) {
                $subQuery->where('status', 'active')->where('amount', '>', 0);
            });
    }

    public function scopeTrialExpired(Builder $query): Builder
    {
        return $query->where(function ($q) {
                $q->where('approval_status', 'approved')->orWhereNull('approval_status');
            })
            ->where('is_active', true)
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '<=', now())
            ->whereDoesntHave('subscriptions', function ($subQuery) {
                $subQuery->where('status', 'active')->where('amount', '>', 0);
            });
    }

    public function getExplicitAdminFeatureOverride(string $featureKey): ?bool
    {
        $overrides = $this->metadata['feature_overrides'] ?? [];
        if (isset($overrides[$featureKey]) && is_array($overrides[$featureKey])) {
            $val = $overrides[$featureKey]['enabled'] ?? null;
            if (is_bool($val)) {
                return $val;
            }
            if ($val === true || $val === 1 || $val === '1' || $val === 'true') {
                return true;
            }
            if ($val === false || $val === 0 || $val === '0' || $val === 'false') {
                return false;
            }

            return null;
        }

        if (array_key_exists($featureKey, $overrides)) {
            $val = $overrides[$featureKey];
            if (is_bool($val)) {
                return $val;
            }
            if ($val === true || $val === 1 || $val === '1' || $val === 'true') {
                return true;
            }
            if ($val === false || $val === 0 || $val === '0' || $val === 'false') {
                return false;
            }
        }

        return null;
    }

    public function getLegacyFeatureOverride(string $featureKey): ?bool
    {
        if (isset($this->attributes['features'])) {
            $features = is_array($this->attributes['features'])
                ? $this->attributes['features']
                : json_decode((string) $this->attributes['features'], true);
            if (is_array($features) && array_key_exists($featureKey, $features)) {
                return (bool) $features[$featureKey];
            }
        }

        if (isset($this->metadata['features']) && is_array($this->metadata['features'])) {
            if (array_key_exists($featureKey, $this->metadata['features'])) {
                return (bool) $this->metadata['features'][$featureKey];
            }
        }

        return null;
    }

    public function getFeatureOverride(string $featureKey): ?bool
    {
        return $this->getExplicitAdminFeatureOverride($featureKey) ?? $this->getLegacyFeatureOverride($featureKey);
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

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** New isolated monthly financial ledger; legacy subscriptions remain for compatibility. */
    public function monthlySubscriptions(): HasMany
    {
        return $this->hasMany(BusinessSubscription::class);
    }

    public function subscriptionInvoices(): HasMany
    {
        return $this->hasMany(SubscriptionInvoice::class);
    }

    public function commercialPricingVersions(): HasMany
    {
        return $this->hasMany(BusinessBillingPricingVersion::class);
    }

    public function commercialBillingEntries(): HasMany
    {
        return $this->hasMany(OrderBillingEntry::class);
    }

    public function commercialStatements(): HasMany
    {
        return $this->hasMany(BusinessBillingStatement::class);
    }

    public function commercialPayments(): HasMany
    {
        return $this->hasMany(CommercialPayment::class);
    }

    public function commercialReminderEvents(): HasMany
    {
        return $this->hasMany(CommercialBillingReminderEvent::class);
    }

    public function aiProviderCalls(): HasMany
    {
        return $this->hasMany(AiProviderCall::class);
    }

    public function latestSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)->latest('created_at');
    }

    public function activeSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)
            ->whereIn('status', ['active', 'trialing', 'grace_period'])
            ->latest('created_at');
    }

    public function resolveBillingContract(?CarbonImmutable $at = null): ?BusinessBillingContract
    {
        return app(BillingContractResolver::class)->resolveForBusinessAt($this->id, $at ?? CarbonImmutable::now());
    }

    private function resolveStrictFeatureFromSnapshot(array $features, string $featureKey): bool
    {
        // 1. Direct key match in associative snapshot (must be strict boolean)
        if (array_key_exists($featureKey, $features)) {
            $val = $features[$featureKey];

            return is_bool($val) ? $val : false;
        }

        // 2. Map route capability keys to plan feature keys
        $aliases = [
            'orders' => ['order_placement', 'orders'],
            'menu' => ['catalog_sync', 'menu'],
            'inbox' => ['whatsapp_gateway', 'ai_bot', 'inbox'],
            'customers' => ['customers'],
            'knowledge' => ['knowledge_faqs', 'knowledge'],
            'analytics' => ['analytics'],
        ];

        if (isset($aliases[$featureKey])) {
            foreach ($aliases[$featureKey] as $aliasKey) {
                if (array_key_exists($aliasKey, $features)) {
                    $val = $features[$aliasKey];
                    if ($val === true) {
                        return true;
                    }
                }
            }
        }

        // 3. Sequential string list fallback (e.g. ['ai_bot', 'order_placement'])
        if (in_array($featureKey, $features, true)) {
            return true;
        }

        return false;
    }

    public function hasFeature(string $featureKey): bool
    {
        // 1. Explicit Admin Override has highest precedence
        $adminOverride = $this->getExplicitAdminFeatureOverride($featureKey);
        if ($adminOverride !== null) {
            return $adminOverride;
        }

        // 2. Authoritative Monthly Billing Contract Check
        $contract = $this->resolveBillingContract();
        if ($contract?->billing_model === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
            $monthlySub = $this->relationLoaded('monthlySubscriptions')
                ? $this->monthlySubscriptions->whereIn('status', BusinessSubscription::NON_TERMINAL_STATUSES)->sortByDesc('created_at')->first()
                : $this->monthlySubscriptions()
                    ->whereIn('status', BusinessSubscription::NON_TERMINAL_STATUSES)
                    ->with('planVersion')
                    ->orderByDesc('created_at')
                    ->first();

            if (! $monthlySub) {
                return false;
            }

            $accessPolicy = app(\App\Domain\SubscriptionBilling\BusinessServiceAccessPolicy::class);
            if (! $accessPolicy->hasCurrentMonthlyAccess($monthlySub, \Carbon\CarbonImmutable::now())) {
                return false;
            }

            $planVersion = $monthlySub->relationLoaded('planVersion')
                ? $monthlySub->planVersion
                : $monthlySub->planVersion()->first();

            if (! $planVersion) {
                return false;
            }

            return $planVersion->hasFeature($featureKey);
        }

        // 3. Legacy feature override for non-monthly contracts
        $legacyOverride = $this->getLegacyFeatureOverride($featureKey);
        if ($legacyOverride !== null) {
            return $legacyOverride;
        }

        // 4. Dynamic DB Active Subscription Plan check
        $activeSub = $this->relationLoaded('activeSubscription')
            ? $this->activeSubscription
            : $this->activeSubscription()->with('plan')->first();

        if ($activeSub && $activeSub->plan) {
            return $activeSub->plan->hasFeature($featureKey);
        }

        // 5. Broadcast and voice ordering require explicit plan support or override
        if ($featureKey === 'broadcast' || $featureKey === 'voice_ordering') {
            return false;
        }

        // 6. Subscription plan entitlement - missing plan or unknown plan MUST fail closed
        $plan = $this->plan ?? ($this->metadata['plan'] ?? null);
        if ($plan === null) {
            if (in_array($featureKey, ['ai_bot', 'analytics', 'voice_ordering', 'broadcast', 'menu_flyer_processing'], true)) {
                return false;
            }

            return in_array($featureKey, ['baileys_gateway', 'meta_cloud_api', 'whatsapp_gateway', 'catalog_sync', 'order_placement'], true);
        }

        return match ($plan) {
            'Starter' => in_array($featureKey, ['baileys_gateway', 'meta_cloud_api', 'ai_bot', 'catalog_sync', 'order_placement', 'whatsapp_gateway'], true),
            'Pro' => in_array($featureKey, ['baileys_gateway', 'meta_cloud_api', 'ai_bot', 'catalog_sync', 'order_placement', 'analytics', 'menu_flyer_processing', 'knowledge_faqs', 'whatsapp_gateway'], true),
            'Business' => true,
            default => false,
        };
    }

    public function isAiEnabled(): bool
    {
        $contract = $this->resolveBillingContract();
        $isMonthly = $contract?->billing_model === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION;

        // 1. If subscription is expired, auto-pause AI bot (for non-monthly contracts)
        if (! $isMonthly) {
            $latestSub = $this->relationLoaded('latestSubscription')
                ? $this->latestSubscription
                : $this->latestSubscription()->first();

            if ($latestSub && $latestSub->status === 'expired') {
                return false;
            }
        }

        // 1b. An expired trial pauses the bot, the same way it blocks the dashboard login. A paid active
        // subscription, or a business with no trial date, is never affected (see isTrialExpired()).
        if ($this->isTrialExpired()) {
            return false;
        }

        // 2. AI bot feature must be entitled and not disabled via admin override
        if (! $this->hasFeature('ai_bot')) {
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

        if (isset($current['payment_settings']) && ! array_key_exists('payment_settings', $new)) {
            $new['payment_settings'] = $current['payment_settings'];
        }
        if (isset($current['feature_overrides']) && ! array_key_exists('feature_overrides', $new)) {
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

    public function aiSetting(): HasOne
    {
        return $this->hasOne(BusinessAiSetting::class);
    }

    public function aiCredential(): HasOne
    {
        return $this->hasOne(BusinessAiCredential::class);
    }

    public function aiBillingSetting(): HasOne
    {
        return $this->hasOne(BusinessAiBillingSetting::class);
    }

    public function aiBudgetEntries(): HasMany
    {
        return $this->hasMany(BusinessAiBudgetEntry::class);
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function tableSessions(): HasMany
    {
        return $this->hasMany(RestaurantTableSession::class);
    }

    public function tableServiceRequests(): HasMany
    {
        return $this->hasMany(RestaurantTableServiceRequest::class);
    }

    public function orderChangeRequests(): HasMany { return $this->hasMany(RestaurantOrderChangeRequest::class); }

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

    public function commercialBillingAccountControl(): HasOne
    {
        return $this->hasOne(CommercialBillingAccountControl::class);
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
