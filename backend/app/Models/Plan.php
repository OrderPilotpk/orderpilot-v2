<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    use HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'name',
        'slug',
        'price_monthly',
        'price_yearly',
        'currency',
        'max_staff_users',
        'max_monthly_conversations',
        'features',
        'description',
        'is_active',
        'is_public',
    ];

    protected function casts(): array
    {
        return [
            'price_monthly' => 'float',
            'price_yearly' => 'float',
            'max_staff_users' => 'integer',
            'max_monthly_conversations' => 'integer',
            'features' => 'array',
            'is_active' => 'boolean',
            'is_public' => 'boolean',
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(SubscriptionPlanVersion::class);
    }

    public function resolveRouteBinding($value, $field = null)
    {
        return $this->where('id', $value)->orWhere('slug', $value)->firstOrFail();
    }

    public function hasFeature(string $featureKey): bool
    {
        $features = $this->features ?? [];

        if (isset($features[$featureKey])) {
            return (bool) $features[$featureKey];
        }

        // Map route capability keys to plan feature keys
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
                if (isset($features[$aliasKey]) && (bool) $features[$aliasKey]) {
                    return true;
                }
            }
        }

        return in_array($featureKey, $features, true);
    }
}
