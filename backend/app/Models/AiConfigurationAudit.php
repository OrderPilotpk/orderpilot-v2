<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

final class AiConfigurationAudit extends Model
{
    use HasUuid;

    protected $fillable = ['business_id', 'action', 'actor_id', 'reason', 'old_values', 'new_values'];

    protected function casts(): array
    {
        return ['old_values' => 'array', 'new_values' => 'array'];
    }
}
