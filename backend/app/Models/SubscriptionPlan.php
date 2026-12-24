<?php

namespace App\Models;

use App\Domain\CommercialBilling\Plans\PlanException;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A SuperAdmin-managed monthly plan. Price, features and limits live in immutable versions; this row holds presentation and state. */
class SubscriptionPlan extends Model
{
    use HasUuid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_ARCHIVED = 'archived';

    public const VISIBILITY_PUBLIC = 'public';

    public const VISIBILITY_PRIVATE = 'private';

    protected $fillable = ['slug', 'internal_name', 'status', 'visibility', 'display_order', 'is_recommended', 'current_version_id', 'ever_published', 'archived_at', 'created_by'];

    protected function casts(): array
    {
        return ['display_order' => 'integer', 'is_recommended' => 'boolean', 'ever_published' => 'boolean', 'archived_at' => 'datetime'];
    }

    public function versions(): HasMany
    {
        return $this->hasMany(SubscriptionPlanVersion::class, 'plan_id')->orderByDesc('version');
    }

    protected static function booted(): void
    {
        static::updating(function (self $plan): void {
            if ($plan->getOriginal('ever_published') && $plan->isDirty('slug')) {
                throw new PlanException('PLAN_IMMUTABLE', 'The slug of a published plan cannot change.', 409);
            }
        });
        static::deleting(function (self $plan): void {
            if ($plan->ever_published) {
                throw new PlanException('PLAN_ALREADY_PUBLISHED', 'A plan that was published can never be deleted; archive it instead.', 409);
            }
        });
    }
}
