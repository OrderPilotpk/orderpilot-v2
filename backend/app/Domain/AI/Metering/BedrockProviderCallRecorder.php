<?php

namespace App\Domain\AI\Metering;

use App\Domain\AI\Accounting\AiSpendReservationSettlementService;
use App\Domain\AI\Financial\AiProviderCallFinancializer;
use App\Domain\AI\Financial\ManagedFeePolicyResolver;
use App\Domain\AI\Pricing\ProviderCallPricingService;
use App\Models\AiProviderCall;
use App\Models\BusinessAiSetting;
use App\Services\SensitiveDataRedactor;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Throwable;

class BedrockProviderCallRecorder
{
    public function prepare(
        AiProviderCallContext $context,
        string $requestedModel,
        int $attemptIndex,
        CarbonInterface $startedAt,
    ): AiProviderCall {
        try {
            return $this->createPreparedCall($context, $requestedModel, $attemptIndex, $startedAt);
        } catch (Throwable $e) {
            $this->releaseBeforeProviderAttempt($context->spendReservationId);
            Log::error('AI provider attempt preparation failed: '.SensitiveDataRedactor::redact($e->getMessage()), [
                'business_id' => $context->businessId,
                'provider' => 'bedrock',
                'provider_mode' => $context->providerMode ?: BusinessAiSetting::PROVIDER_MODE_MANAGED,
                'requested_model' => $requestedModel,
                'reservation_id' => $context->spendReservationId,
                'failure_stage' => 'prepare_failed',
            ]);

            throw new AiMeteringUnavailableException();
        }
    }

    /** @param array<string, mixed>|null $usageMetadata @param array<string, mixed>|null $responseMetadata */
    public function finalize(
        AiProviderCall $call,
        string $status,
        ?int $httpStatus,
        ?int $latencyMs,
        CarbonInterface $completedAt,
        ?array $usageMetadata = null,
        ?array $responseMetadata = null,
        ?string $actualModel = null,
        ?string $responseId = null,
        ?string $errorCode = null,
        ?string $errorMessage = null,
    ): AiProviderCall {
        if ($call->metering_state === AiProviderCall::METERING_STATE_FINALIZED) {
            return $call;
        }

        $values = [
            'status' => $status,
            'metering_state' => AiProviderCall::METERING_STATE_FINALIZED,
            'failure_stage' => $status === AiProviderCall::STATUS_FAILED ? 'provider_failed' : null,
            'http_status' => $httpStatus,
            'provider_error_code' => $this->bounded($errorCode),
            'provider_error_message' => $this->bounded($errorMessage),
            'latency_ms' => $latencyMs,
            'input_tokens' => $this->integer($usageMetadata['inputTokens'] ?? $usageMetadata['input_tokens'] ?? null),
            'output_tokens' => $this->integer($usageMetadata['outputTokens'] ?? $usageMetadata['output_tokens'] ?? null),
            'total_tokens' => $this->integer($usageMetadata['totalTokens'] ?? $usageMetadata['total_tokens'] ?? null),
            'cached_input_tokens' => $this->integer($usageMetadata['cacheReadInputTokens'] ?? null),
            'raw_usage_metadata' => $usageMetadata === null ? null : SensitiveDataRedactor::redactArray($usageMetadata),
            'raw_response_metadata' => $responseMetadata === null ? null : SensitiveDataRedactor::redactArray($responseMetadata),
            'actual_model' => $actualModel ?: $call->requested_model,
            'response_id' => $responseId,
            'completed_at' => $completedAt,
            'cost_status' => 'unresolved',
            'pricing_error' => 'Bedrock pricing is not enabled in Phase 2.',
        ];

        try {
            $call = $this->persistFinalizationWithRetry($call, $values);
            $feeSnapshot = app(ManagedFeePolicyResolver::class)->snapshot($call->business_id, $call->provider_mode);
            $call->forceFill([
                'managed_fee_mode_snapshot' => $feeSnapshot['mode'],
                'managed_fee_percent_snapshot' => $feeSnapshot['percent'],
            ])->save();
            app(ProviderCallPricingService::class)->price($call);
            $call = $call->refresh();
            app(AiProviderCallFinancializer::class)->financialize($call);
            app(AiSpendReservationSettlementService::class)->settleForProviderCall($call->refresh());
            return $call->refresh();
        } catch (Throwable $e) {
            $this->markIncomplete($call);
            Log::critical('AI provider attempt finalization failed', [
                'attempt_id' => $call->id,
                'business_id' => $call->business_id,
                'provider' => $call->provider,
                'provider_mode' => $call->provider_mode,
                'requested_model' => $call->requested_model,
                'reservation_id' => $call->spend_reservation_id,
                'response_id' => $responseId,
                'http_status' => $httpStatus,
                'failure_stage' => 'finalize_failed',
                'error' => SensitiveDataRedactor::redact($e->getMessage()),
            ]);

            throw new AiProviderAttemptFinalizationException($call->id, $e);
        }
    }

    protected function createPreparedCall(AiProviderCallContext $context, string $requestedModel, int $attemptIndex, CarbonInterface $startedAt): AiProviderCall
    {
        return AiProviderCall::query()->create([
            'business_id' => $context->businessId,
            'spend_reservation_id' => $context->spendReservationId,
            'ai_run_id' => $context->aiRunId,
            'conversation_id' => $context->conversationId,
            'provider' => 'bedrock',
            'call_type' => 'converse',
            'provider_mode' => $context->providerMode ?: BusinessAiSetting::PROVIDER_MODE_MANAGED,
            'requested_model' => $requestedModel,
            'turn_index' => $context->turnIndex,
            'attempt_index' => $attemptIndex,
            'status' => AiProviderCall::STATUS_PREPARED,
            'metering_state' => AiProviderCall::METERING_STATE_PREPARED,
            'cost_status' => 'unresolved',
            'pricing_error' => 'Bedrock pricing is not enabled in Phase 2.',
            'financial_status' => 'pending',
            'started_at' => $startedAt,
        ]);
    }

    /** @param array<string, mixed> $values */
    protected function persistFinalization(AiProviderCall $call, array $values): AiProviderCall
    {
        $call->forceFill($values)->save();

        return $call->refresh();
    }

    /** @param array<string, mixed> $values */
    private function persistFinalizationWithRetry(AiProviderCall $call, array $values): AiProviderCall
    {
        $attempts = 0;
        while (true) {
            try {
                return $this->persistFinalization($call, $values);
            } catch (Throwable $e) {
                $attempts++;
                if ($attempts >= 2 || ! $this->isTransientPersistenceFailure($e)) {
                    throw $e;
                }
                usleep(50_000);
            }
        }
    }

    private function isTransientPersistenceFailure(Throwable $e): bool
    {
        if (! $e instanceof QueryException) {
            return false;
        }

        $message = strtolower($e->getMessage());
        return str_contains($message, 'deadlock')
            || str_contains($message, 'database is locked')
            || str_contains($message, 'lock wait timeout')
            || str_contains($message, 'connection reset');
    }

    private function markIncomplete(AiProviderCall $call): void
    {
        try {
            AiProviderCall::query()->whereKey($call->id)->update([
                'metering_state' => AiProviderCall::METERING_STATE_INCOMPLETE,
                'failure_stage' => 'finalize_failed',
            ]);
        } catch (Throwable) {
            // The durable prepared row is retained.
        }
    }

    private function releaseBeforeProviderAttempt(?string $reservationId): void
    {
        if ($reservationId === null) {
            return;
        }

        \App\Models\AiSpendReservation::query()
            ->whereKey($reservationId)
            ->where('status', \App\Models\AiSpendReservation::STATUS_ACTIVE)
            ->update(['status' => \App\Models\AiSpendReservation::STATUS_RELEASED, 'released_at' => now()]);
    }

    private function integer(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function bounded(?string $value): ?string
    {
        return $value === null ? null : mb_substr(SensitiveDataRedactor::redact($value), 0, 1000);
    }
}
