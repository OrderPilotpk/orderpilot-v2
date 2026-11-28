<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** One immutable version of an add-on SKU's commercial terms (Phase 6). See AddonCatalogService. */
class AddonCatalogVersion extends Model
{
    use HasUuid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_RETIRED = 'retired';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_APPROVED, self::STATUS_RETIRED];

    public $timestamps = false;

    protected $table = 'addon_catalog_versions';

    protected $fillable = ['sku', 'version', 'name', 'features', 'price_minor', 'currency', 'period_days', 'status', 'effective_from', 'approval_reference', 'notes', 'recorded_by_id', 'created_at'];

    protected function casts(): array
    {
        return ['features' => 'array', 'version' => 'integer', 'price_minor' => 'integer', 'period_days' => 'integer', 'effective_from' => 'datetime', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('ADDON_CATALOG_IMMUTABLE: Record a new version of the SKU instead.'));
        static::deleting(fn () => throw new \LogicException('ADDON_CATALOG_IMMUTABLE: Catalog history cannot be deleted.'));
    }
}
