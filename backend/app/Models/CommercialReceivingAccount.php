<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CommercialReceivingAccount extends Model
{
    use HasFactory, HasUuid;

    public const METHOD_BANK_TRANSFER = 'bank_transfer';

    public const METHOD_RAAST = 'raast';

    public const METHOD_EASYPAISA = 'easypaisa';

    public const METHOD_JAZZCASH = 'jazzcash';

    public const SUPPORTED_METHODS = [
        self::METHOD_BANK_TRANSFER,
        self::METHOD_RAAST,
        self::METHOD_EASYPAISA,
        self::METHOD_JAZZCASH,
    ];

    protected $table = 'commercial_receiving_accounts';

    protected $fillable = [
        'method',
        'label',
        'provider_name',
        'account_title',
        'account_number',
        'iban',
        'raast_id',
        'instructions',
        'is_active',
        'display_order',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'display_order' => 'integer',
        ];
    }
}
