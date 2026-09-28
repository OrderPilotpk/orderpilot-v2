<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KnowledgeChunk extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    protected $fillable = [
        'business_id',
        'source_id',
        'generation_id',
        'embedding_provider',
        'embedding_model',
        'content',
        'chunk_index',
        'metadata',
        'embedding',
        'embedding_vector',
    ];

    protected function casts(): array
    {
        return [
            'chunk_index' => 'integer',
            'metadata' => 'array',
            'embedding' => 'array',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(KnowledgeSource::class, 'source_id');
    }
}
