<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiProviderCall extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    public const STATUS_PREPARED = 'prepared';

    public const METERING_STATE_PREPARED = 'prepared';

    public const METERING_STATE_FINALIZED = 'finalized';

    public const METERING_STATE_INCOMPLETE = 'incomplete';

    protected $fillable = [
        'business_id', 'spend_reservation_id', 'ai_run_id', 'conversation_id', 'provider', 'call_type', 'provider_mode',
        'requested_model', 'actual_model', 'response_id', 'turn_index', 'attempt_index', 'status', 'metering_state', 'failure_stage',
        'http_status', 'provider_error_code', 'provider_error_message', 'latency_ms', 'input_tokens',
        'output_tokens', 'thinking_tokens', 'cached_input_tokens', 'tool_use_prompt_tokens',
        'audio_input_tokens', 'audio_output_tokens', 'total_tokens', 'raw_usage_metadata',
        'raw_response_metadata', 'pricing_version_id', 'provider_cost_usd', 'cost_status',
        'cost_breakdown', 'priced_at', 'pricing_error', 'fx_rate_snapshot_id', 'provider_cost_pkr',
        'managed_fee_mode_snapshot', 'managed_fee_percent_snapshot', 'managed_service_fee_pkr',
        'billable_ai_total_pkr', 'financial_status', 'financial_breakdown', 'financialized_at',
        'financial_error', 'started_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'turn_index' => 'integer', 'attempt_index' => 'integer', 'http_status' => 'integer',
            'latency_ms' => 'integer', 'input_tokens' => 'integer', 'output_tokens' => 'integer',
            'thinking_tokens' => 'integer', 'cached_input_tokens' => 'integer',
            'tool_use_prompt_tokens' => 'integer', 'audio_input_tokens' => 'integer',
            'audio_output_tokens' => 'integer', 'total_tokens' => 'integer',
            'provider_cost_usd' => 'decimal:12', 'provider_cost_pkr' => 'decimal:12',
            'managed_fee_percent_snapshot' => 'decimal:3',
            'managed_service_fee_pkr' => 'decimal:12', 'billable_ai_total_pkr' => 'decimal:12',
            'cost_breakdown' => 'array', 'financial_breakdown' => 'array',
            'raw_usage_metadata' => 'array', 'raw_response_metadata' => 'array',
            'priced_at' => 'datetime', 'started_at' => 'datetime', 'completed_at' => 'datetime',
        ];
    }

    public function getMeteringStateAttribute(?string $value): string
    {
        // Rows created before the additive lifecycle migration are completed
        // historical attempts and must remain eligible for pricing/accounting.
        return $value ?: self::METERING_STATE_FINALIZED;
    }

    public function aiRun(): BelongsTo
    {
        return $this->belongsTo(AiRun::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function pricingVersion(): BelongsTo
    {
        return $this->belongsTo(AiModelPricingVersion::class, 'pricing_version_id');
    }

    public function fxRateSnapshot(): BelongsTo
    {
        return $this->belongsTo(FxRateSnapshot::class, 'fx_rate_snapshot_id');
    }

    public function spendReservation(): BelongsTo
    {
        return $this->belongsTo(AiSpendReservation::class, 'spend_reservation_id');
    }
}
