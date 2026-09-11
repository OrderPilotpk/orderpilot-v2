<?php

namespace App\Domain\MultiTenancy\Traits;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Models\Business;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

trait BelongsToBusiness
{
    public static function bootBelongsToBusiness(): void
    {
        // Auto-assign primary UUID if not set
        static::creating(function ($model) {
            if (empty($model->{$model->getKeyName()})) {
                $model->{$model->getKeyName()} = (string) Str::uuid();
            }

            // Auto-assign business_id from current context if not explicitly set
            if (empty($model->business_id) && CurrentBusinessResolver::id()) {
                $model->business_id = CurrentBusinessResolver::id();
            }
        });

        // Global tenant scope
        static::addGlobalScope('tenant', function (Builder $builder) {
            if ($businessId = CurrentBusinessResolver::id()) {
                $builder->where($builder->getModel()->getTable() . '.business_id', $businessId);
            }
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
