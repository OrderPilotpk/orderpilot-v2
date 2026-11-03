<?php

namespace App\Models\Concerns;

use App\Domain\Restaurant\Services\MenuCache;
use Illuminate\Database\Eloquent\Model;

/**
 * Any save or delete of a menu record throws away the cached menu of its business.
 * A model that has no business_id of its own names the relation that leads to one in menuCacheBusinessId().
 */
trait InvalidatesMenuCache
{
    public static function bootInvalidatesMenuCache(): void
    {
        $bump = static function (Model $model): void {
            MenuCache::bump(method_exists($model, 'menuCacheBusinessId') ? $model->menuCacheBusinessId() : $model->getAttribute('business_id'));
        };

        static::saved($bump);
        static::deleted($bump);
    }
}
