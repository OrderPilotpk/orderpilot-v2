<?php

namespace App\Models;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\BillingModeService;
use App\Models\BusinessCommercialModel;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\MultiTenancy\Traits\HasUuid;
use App\Enums\BusinessType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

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
            'trial_started_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    /**
     * Trial dates written by an approval are final (billing contract §3, D3: no trial extension by any path). Once
     * trial_started_at is set, neither it nor trial_ends_at can change. Businesses approved before this rule (NULL
     * trial_started_at) keep their legacy behaviour.
     */
    protected static function booted(): void
    {
        static::updating(function (Business $business): void {
            if ($business->getOriginal('trial_started_at') !== null && $business->isDirty(['trial_started_at', 'trial_ends_at'])) {
                throw new \LogicException('TRIAL_DATES_IMMUTABLE: The free-trial dates of an approved business cannot be changed.');
            }
        });
    }

    /**
     * A prepaid (PAYG) business's trial is governed by its approval dates alone (D4): no Subscription record, paid or not,
     * can keep it open. Legacy weekly businesses keep the historical subscription semantics.
     */
    private function trialIgnoresSubscriptions(): bool
    {
        if (! $this->exists) {
            return false;
        }
        $modes = app(BillingModeService::class);

        // A monthly restaurant has no legacy subscription either: its trial is governed by its dates alone.
        return in_array($modes->modelOrNull((string) $this->id), [BusinessCommercialModel::MODEL_PAYG, BusinessCommercialModel::MODEL_MONTHLY], true);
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

        if ($this->trialIgnoresSubscriptions()) {
            return now()->greaterThanOrEqualTo($this->trial_ends_at);
        }

        // Legacy weekly businesses only: an active paid subscription means trial expiration doesn't block access
        $activeSub = $this->resolvedActiveSubscription();

        if ($activeSub && $activeSub->status === 'active' && $activeSub->amount > 0) {
            return false;
        }

        return now()->greaterThanOrEqualTo($this->trial_ends_at);
    }

    /**
     * True when the business has paid OrderPilot money that still stands, for SuperAdmin trial reporting only:
     *  - a legacy AI budget top-up entry, or
     *  - a prepaid wallet top-up a SuperAdmin verified that is still verified. Pending and rejected claims were never
     *    funds, and a reversed verification is money that was not received, so none of those count.
     * Spending the wallet down does not undo the payment: whether the wallet can fund new AI orders is a separate state
     * (BusinessAccessPolicy wallet_state). Access control (isTrialExpired) and the trial date are not affected.
     */
    public function hasPaidTopUp(): bool
    {
        return $this->aiBudgetEntries()
            ->where('entry_type', BusinessAiBudgetEntry::ENTRY_TYPE_TOP_UP)
            ->exists()
            || DB::table('wallet_topups')
                ->where('business_id', $this->id)
                ->where('status', WalletTopUp::STATUS_VERIFIED)
                ->exists();
    }

    /**
     * Trial-expired state for super admin display: a paying (topped-up) business is not "trial expired".
     */
    public function isTrialExpiredForDisplay(): bool
    {
        return $this->isTrialExpired() && ! $this->hasPaidTopUp();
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

        if ($this->trialIgnoresSubscriptions()) {
            return now()->lessThan($this->trial_ends_at);
        }

        $activeSub = $this->resolvedActiveSubscription();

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

    /** Trial-expired businesses with no standing payment (see hasPaidTopUp), for SuperAdmin display and counts. */
    public function scopeTrialExpiredUnpaid(Builder $query): Builder
    {
        return $query->trialExpired()
            ->whereDoesntHave('aiBudgetEntries', function ($q) {
                $q->where('entry_type', BusinessAiBudgetEntry::ENTRY_TYPE_TOP_UP);
            })
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('wallet_topups')
                    ->whereColumn('wallet_topups.business_id', 'businesses.id')
                    ->where('wallet_topups.status', WalletTopUp::STATUS_VERIFIED);
            });
    }

    public function getFeatureOverride(string $featureKey): ?bool
    {
        $overrides = $this->metadata['feature_overrides'] ?? [];
        if (isset($overrides[$featureKey]) && is_array($overrides[$featureKey])) {
            return $overrides[$featureKey]['enabled'] ?? null;
        }

        if (isset($overrides[$featureKey])) {
            return (bool) $overrides[$featureKey];
        }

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

    /** The legacy active subscription (with its plan): the loaded relation, else one lookup per read snapshot (EntitlementSnapshot). */
    private function resolvedActiveSubscription(): ?Subscription
    {
        if ($this->relationLoaded('activeSubscription')) {
            return $this->activeSubscription;
        }

        return \App\Domain\CommercialBilling\Entitlements\EntitlementSnapshot::remember('legacy-sub:'.$this->id, fn () => $this->activeSubscription()->with('plan')->first());
    }

    public function activeSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)
            ->whereIn('status', ['active', 'trialing', 'grace_period'])
            ->latest('created_at');
    }

    /**
     * Whether the restaurant may use a feature. The single canonical decision (Phase 6): EntitlementResolver. PAYG restaurants
     * get canonical entitlements (core / trial / paid add-on), never plan tiers; legacy weekly restaurants keep their plan
     * semantics (legacyPlanHasFeature). Every guard — API, AI bot and tools, queue workers, dashboard flags — goes through here.
     */
    public function hasFeature(string $featureKey): bool
    {
        return app(EntitlementResolver::class)->allows($this, $featureKey);
    }

    /**
     * The historical plan/override semantics, kept unchanged for the legacy weekly cohort (contract S-4). Not an entitlement
     * decision on its own: only EntitlementResolver calls it.
     */
    public function legacyPlanHasFeature(string $featureKey): bool
    {
        // 1. Explicit Admin Override has highest precedence
        $override = $this->getFeatureOverride($featureKey);
        if ($override !== null) {
            return $override;
        }

        // The online ordering page was never plan-gated for weekly restaurants: it stays open to them (Phase 2 adds the key).
        // Phase 7: the public page and its customization were never plan-gated for weekly restaurants either.
        if (in_array($featureKey, ['web_ordering', 'public_storefront', 'website_customization', 'whatsapp_gateway'], true)) {
            return true;
        }

        // 2. Dynamic DB Active Subscription Plan check
        $activeSub = $this->resolvedActiveSubscription();

        if ($activeSub && $activeSub->plan) {
            return $activeSub->plan->hasFeature($featureKey);
        }

        // 3. Broadcast and voice ordering require explicit plan support or override
        if ($featureKey === 'broadcast' || $featureKey === 'voice_ordering') {
            return false;
        }

        // 4. Subscription plan entitlement - missing plan or unknown plan MUST fail closed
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
        // A monthly restaurant (spec §10.2): the bot runs while the subscription is entitled (trialing, active, grace) and `ai_bot` is in the
        // plan, and stops when it is expired or cancelled. No wallet admission and no legacy subscription row is consulted. A monthly
        // restaurant without a subscription keeps the Phase 1 compatibility behaviour through hasFeature().
        if ($this->exists && app(BillingModeService::class)->isMonthly((string) $this->id)) {
            return $this->hasFeature('ai_bot') && $this->aiRequestedActive();
        }

        // A prepaid restaurant whose trial ended keeps the bot while its verified wallet funds cover an order. That is the one
        // case in which an old expired-subscription record or the expired trial does not pause it; weekly restaurants never get it.
        $trialExpired = $this->isTrialExpired();
        $policy = app(BusinessAccessPolicy::class);
        $prepaidFunded = $trialExpired && ($policy->expiredPrepaidMayTakeAiOrders($this) || $policy->monthlyCompatibilityOpen($this));

        // 1. A legacy (weekly) restaurant whose subscription expired: auto-pause the AI bot. A PAYG restaurant never depends on
        // a subscription record or its expiry (contract S-5); its trial and wallet admission decide below.
        if (! $this->trialIgnoresSubscriptions()) {
            $latestSub = $this->relationLoaded('latestSubscription')
                ? $this->latestSubscription
                : $this->latestSubscription()->first();

            if ($latestSub && $latestSub->status === 'expired') {
                return false;
            }
        }

        // 1b. An expired trial pauses the bot, the same way it blocks the dashboard login. A paid active
        // subscription, or a business with no trial date, is never affected (see isTrialExpired()).
        if ($trialExpired && ! $prepaidFunded) {
            return false;
        }

        // 2. AI bot feature must be entitled (canonical entitlement; core for PAYG) and not disabled via admin override
        if (! $this->hasFeature('ai_bot')) {
            return false;
        }

        return $this->aiRequestedActive();
    }

    /** The owner's own AI switch (the last step of isAiEnabled(); Phase 8 reads it to explain why AI is off). */
    public function aiRequestedActive(): bool
    {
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

    /**
     * The member whose role is owner (the first member when an older business has no owner row). Uses the loaded `users` relation
     * when there is one, so a list that eager-loads users stays one query. `users->first()` alone could name a manager as owner.
     */
    public function ownerMember(): ?User
    {
        $users = $this->relationLoaded('users') ? $this->users : $this->users()->get();

        return $users->first(fn ($user) => ($user->pivot->role ?? null) === 'owner') ?? $users->first();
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

    public function orderChangeRequests(): HasMany
    {
        return $this->hasMany(RestaurantOrderChangeRequest::class);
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
