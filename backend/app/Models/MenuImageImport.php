<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** One "import menu from image" run (see the migration). Every query also filters by business_id explicitly. */
class MenuImageImport extends Model
{
    use BelongsToBusiness, HasUuid;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_READING = 'reading';

    /** The items are read; the AI is adding their "details for the assistant". The items no longer change, only their details. */
    public const STATUS_ENRICHING = 'enriching';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    public const RUNNING = [self::STATUS_QUEUED, self::STATUS_READING, self::STATUS_ENRICHING];

    protected $fillable = [
        'business_id', 'created_by', 'status', 'items', 'items_count', 'categories_count', 'error_code',
        'enrich_total', 'enriched_count', 'enrich_error_code',
        'images_key', 'image_hashes', 'image_paths', 'image_count', 'read_mode', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'image_hashes' => 'array',
            'image_paths' => 'array',
            'items_count' => 'integer',
            'categories_count' => 'integer',
            'image_count' => 'integer',
            'enrich_total' => 'integer',
            'enriched_count' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function isRunning(): bool
    {
        return in_array($this->status, self::RUNNING, true);
    }
}
