<?php

namespace App\Models;

use App\Domain\CommercialBilling\Plans\PlanException;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of a plan. A published version never changes except for the one-way published -> superseded step; the database
 * refuses every other write too (direct, bulk and raw), so this guard is a clear early error, not the only protection.
 */
class SubscriptionPlanVersion extends Model
{
    use HasUuid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_SUPERSEDED = 'superseded';

    protected $fillable = ['plan_id', 'version', 'name', 'description', 'price_minor', 'currency', 'interval', 'features', 'limits', 'status', 'published_at', 'published_by', 'change_reason', 'created_by'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'price_minor' => 'integer', 'features' => 'array', 'limits' => 'array', 'published_at' => 'datetime'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }

    protected static function booted(): void
    {
        static::updating(function (self $version): void {
            $was = $version->getOriginal('status');
            if ($was === self::STATUS_SUPERSEDED) {
                throw new PlanException('PLAN_VERSION_IMMUTABLE', 'A superseded plan version cannot change.', 409);
            }
            if ($was === self::STATUS_PUBLISHED) {
                $changed = array_diff(array_keys($version->getDirty()), ['status', 'updated_at']);
                if ($changed !== [] || $version->status !== self::STATUS_SUPERSEDED) {
                    throw new PlanException('PLAN_VERSION_IMMUTABLE', 'A published plan version can only become superseded.', 409);
                }
            }
        });
        static::deleting(function (self $version): void {
            if ($version->status !== self::STATUS_DRAFT) {
                throw new PlanException('PLAN_VERSION_IMMUTABLE', 'A published plan version can never be deleted.', 409);
            }
        });
    }
}
