<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FxRateSnapshot extends Model
{
    use HasFactory, HasUuid;

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_PROVIDER = 'provider';

    public const SOURCE_ADMIN = 'admin';

    public const SOURCE_BOOTSTRAP = 'bootstrap';

    protected $fillable = [
        'base_currency', 'quote_currency', 'rate', 'effective_from', 'effective_until',
        'source', 'source_reference', 'captured_at', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'rate' => 'decimal:12',
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
            'captured_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function providerCalls(): HasMany
    {
        return $this->hasMany(AiProviderCall::class, 'fx_rate_snapshot_id');
    }
}
