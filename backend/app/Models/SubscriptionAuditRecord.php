<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

class SubscriptionAuditRecord extends Model
{
    use HasUuid;
    protected $fillable = ['business_id','business_subscription_id','event_type','actor_id','old_values','new_values','metadata'];
    protected function casts(): array { return ['old_values'=>'array','new_values'=>'array','metadata'=>'array']; }
}
