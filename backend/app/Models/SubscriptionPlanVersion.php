<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SubscriptionPlanVersion extends Model
{
    use HasUuid;

    protected $fillable = ['plan_id', 'version', 'price_minor', 'currency', 'staff_limit', 'features_snapshot', 'effective_from', 'effective_until', 'created_by', 'reason'];
    protected function casts(): array { return ['price_minor' => 'integer', 'staff_limit' => 'integer', 'features_snapshot' => 'array', 'effective_from' => 'datetime', 'effective_until' => 'datetime']; }
    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('SUBSCRIPTION_PLAN_VERSION_IMMUTABLE: Create a new plan version instead of modifying historical terms.');
        });
    }
    public function plan(): BelongsTo { return $this->belongsTo(Plan::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }

    /**
     * Check if a feature is enabled in the immutable plan version snapshot.
     */
    public function hasFeature(string $featureKey): bool
    {
        $features = $this->features_snapshot;
        if (! is_array($features)) {
            return false;
        }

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
}
