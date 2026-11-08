<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A problem one restaurant is having (bot error, bot switched off, ...). For the platform owner, never shown to the restaurant. */
class BusinessIncident extends Model
{
    use HasUuid;

    protected $fillable = [
        'business_id', 'conversation_id', 'kind', 'summary', 'technical_detail', 'occurrences',
        'first_seen_at', 'last_seen_at', 'last_notified_at', 'resolved_at', 'resolved_by',
    ];

    protected function casts(): array
    {
        return [
            'occurrences' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_notified_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class)->withoutGlobalScopes();
    }
}
