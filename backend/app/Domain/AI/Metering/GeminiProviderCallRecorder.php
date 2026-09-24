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
use Illuminate\Support\Facades\Log;
use Throwable;

class GeminiProviderCallRecorder
{
    /** @param array<string, mixed>|null $usageMetadata @param array<string, mixed>|null $responseMetadata */
    public function record(
        AiProviderCallContext $context,
        string $requestedModel,
        int $attemptIndex,
        string $status,
        ?int $httpStatus,
        ?int $latencyMs,
        CarbonInterface $startedAt,
        CarbonInterface $completedAt,
        ?array $usageMetadata = null,
        ?array $responseMetadata = null,
        ?string $actualModel = null,
        ?string $responseId = null,
        ?string $errorCode = null,
        ?string $errorMessage = null,
    ): void {
        try {
            $call = AiProviderCall::query()->create([
                'business_id' => $context->businessId,
                'spend_reservation_id' => $context->spendReservationId,
                'ai_run_id' => $context->aiRunId,
                'conversation_id' => $context->conversationId,
                'provider' => 'gemini',
                'call_type' => 'generate_content',
                'provider_mode' => $context->providerMode ?: BusinessAiSetting::PROVIDER_MODE_MANAGED,
                'requested_model' => $requestedModel,
                'actual_model' => $actualModel,
                'response_id' => $responseId,
                'turn_index' => $context->turnIndex,
                'attempt_index' => $attemptIndex,
                'status' => $status,
                'http_status' => $httpStatus,
                'provider_error_code' => $this->bounded($errorCode),
                'provider_error_message' => $this->bounded($errorMessage),
                'latency_ms' => $latencyMs,
                ...$this->mapUsage($usageMetadata),
                'raw_usage_metadata' => $usageMetadata === null ? null : SensitiveDataRedactor::redactArray($usageMetadata),
                'raw_response_metadata' => $responseMetadata === null ? null : SensitiveDataRedactor::redactArray($responseMetadata),
                'started_at' => $startedAt,
                'completed_at' => $completedAt,
            ]);
            $feeSnapshot = app(ManagedFeePolicyResolver::class)->snapshot($context->businessId, $call->provider_mode);
            $call->forceFill([
                'managed_fee_mode_snapshot' => $feeSnapshot['mode'],
                'managed_fee_percent_snapshot' => $feeSnapshot['percent'],
            ])->save();
            app(ProviderCallPricingService::class)->price($call);
            $call = $call->refresh();
            app(AiProviderCallFinancializer::class)->financialize($call);
            app(AiSpendReservationSettlementService::class)->settleForProviderCall($call->refresh());
        } catch (Throwable $e) {
            Log::error('AI provider call metering persistence failed: '.SensitiveDataRedactor::redact($e->getMessage()));
        }
    }

    /** @param array<string, mixed>|null $usage */
    private function mapUsage(?array $usage): array
    {
        $audioInput = $this->modalityTokenCount($usage, 'promptTokensDetails', 'AUDIO');
        $audioOutput = $this->modalityTokenCount($usage, 'candidatesTokensDetails', 'AUDIO');

        return [
            'input_tokens' => $this->integer($usage['promptTokenCount'] ?? null),
            'output_tokens' => $this->integer($usage['candidatesTokenCount'] ?? null),
            'thinking_tokens' => $this->integer($usage['thoughtsTokenCount'] ?? null),
            'cached_input_tokens' => $this->integer($usage['cachedContentTokenCount'] ?? null),
            'tool_use_prompt_tokens' => $this->integer($usage['toolUsePromptTokenCount'] ?? null),
            'audio_input_tokens' => $audioInput,
            'audio_output_tokens' => $audioOutput,
            'total_tokens' => $this->integer($usage['totalTokenCount'] ?? null),
        ];
    }

    /** @param array<string, mixed>|null $usage */
    private function modalityTokenCount(?array $usage, string $detailKey, string $modality): ?int
    {
        $details = $usage[$detailKey] ?? null;
        if (! is_array($details)) {
            return null;
        }

        $total = 0;
        $found = false;
        foreach ($details as $detail) {
            if (! is_array($detail) || strtoupper((string) ($detail['modality'] ?? '')) !== $modality) {
                continue;
            }
            if (! is_numeric($detail['tokenCount'] ?? null)) {
                continue;
            }
            $total += max(0, (int) $detail['tokenCount']);
            $found = true;
        }

        return $found ? $total : null;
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
