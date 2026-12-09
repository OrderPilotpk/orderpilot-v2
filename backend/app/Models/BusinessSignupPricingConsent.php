<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** What an applicant accepted at sign-up: plan, version, the server-quoted price, when, from which address, under which terms text. */
class BusinessSignupPricingConsent extends Model
{
    use HasUuid;

    protected $fillable = ['business_id', 'subscription_plan_id', 'plan_version_id', 'price_minor', 'currency', 'terms_version', 'consented_at', 'consent_ip', 'confirmed_plan_version_id', 'reconsent_required', 'confirmed_at'];

    protected function casts(): array
    {
        return ['price_minor' => 'integer', 'consented_at' => 'datetime', 'confirmed_at' => 'datetime', 'reconsent_required' => 'boolean'];
    }
}
