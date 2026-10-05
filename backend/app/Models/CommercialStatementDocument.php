<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class CommercialStatementDocument extends Model
{
    use HasFactory, HasUuids;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_GENERATING = 'generating';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    public const TYPE_WEEKLY_BILL_PDF = 'weekly_bill_pdf';

    protected $table = 'commercial_statement_documents';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'business_id',
        'business_billing_statement_id',
        'document_type',
        'status',
        'snapshot',
        'storage_disk',
        'storage_path',
        'content_sha256',
        'requested_at',
        'generated_at',
        'failed_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'requested_at' => 'datetime',
            'generated_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function ($model): void {
            if (empty($model->id)) {
                $model->id = (string) Str::uuid();
            }
            if (empty($model->requested_at)) {
                $model->requested_at = now();
            }
            if (empty($model->document_type)) {
                $model->document_type = self::TYPE_WEEKLY_BILL_PDF;
            }
            if (empty($model->status)) {
                $model->status = self::STATUS_QUEUED;
            }
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(BusinessBillingStatement::class, 'business_billing_statement_id');
    }
}
