<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CommercialBillingPlatformSetting extends Model
{
    use HasFactory;

    public const SINGLETON_ID = '00000000-0000-0000-0000-000000000001';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'commercial_billing_platform_settings';

    protected $fillable = [
        'id',
        'default_rate_basis_points',
        'default_billable_sources',
        'default_eligible_components',
        'default_discount_treatment',
        'payment_terms_days',
        'pdf_generation_enabled',
        'reminders_enabled',
    ];

    protected function casts(): array
    {
        return [
            'default_rate_basis_points' => 'integer',
            'default_billable_sources' => 'array',
            'default_eligible_components' => 'array',
            'payment_terms_days' => 'integer',
            'pdf_generation_enabled' => 'boolean',
            'reminders_enabled' => 'boolean',
        ];
    }
}
