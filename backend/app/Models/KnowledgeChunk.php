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
        'embedding_dimension',
        'content',
        'chunk_index',
        'metadata',
        'embedding',
        'embedding_vector',
        'embedding_vector_1024',
    ];

    protected function casts(): array
    {
        return [
            'chunk_index' => 'integer',
            'embedding_dimension' => 'integer',
            'metadata' => 'array',
            'embedding' => 'array',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(KnowledgeSource::class, 'source_id');
    }
}
