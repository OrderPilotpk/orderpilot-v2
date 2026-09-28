<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class KnowledgeSource extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    protected $fillable = [
        'business_id',
        'name',
        'type',
        'status',
        'current_generation_id',
        'pending_generation_id',
        'config',
    ];

    protected $casts = [
        'config' => 'array',
    ];

    protected $appends = [
        'active_chunk_count',
    ];

    public function faqs(): HasMany
    {
        return $this->hasMany(KnowledgeFaq::class, 'source_id');
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(KnowledgeChunk::class, 'source_id');
    }

    public function activeChunks(): HasMany
    {
        return $this->hasMany(KnowledgeChunk::class, 'source_id')
            ->whereColumn('knowledge_chunks.generation_id', 'knowledge_sources.current_generation_id');
    }

    public function getActiveChunkCountAttribute(): int
    {
        if (empty($this->current_generation_id)) {
            return 0;
        }

        return KnowledgeChunk::where('source_id', $this->id)
            ->where('business_id', $this->business_id)
            ->where('generation_id', $this->current_generation_id)
            ->count();
    }
}
