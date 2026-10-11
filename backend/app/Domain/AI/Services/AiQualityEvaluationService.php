<?php

namespace App\Domain\AI\Services;

use App\Models\AiProviderCall;
use App\Models\AiRun;
use App\Models\AiToolCall;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\RestaurantOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AiQualityEvaluationService
{
    public const NOT_MEASURED = 'NOT MEASURED';

    /**
     * Perform tenant-safe evaluation of AI quality metrics across runs, tool calls,
     * conversations, and provider calls.
     *
     * @param string|null $businessId Optional tenant ID. When null, platform-wide (SuperAdmin only).
     * @param int $days Lookback period in days (default 30).
     * @return array<string, mixed>
     */
    public function evaluate(?string $businessId = null, int $days = 30): array
    {
        $since = Carbon::now()->subDays(max(1, $days));

        // 1. Latency & AI Run Metrics
        $runsQuery = AiRun::query()->where('created_at', '>=', $since);
        if ($businessId !== null) {
            $runsQuery->where('business_id', $businessId);
        }

        $totalRuns = (int) (clone $runsQuery)->count();
        $latencies = (clone $runsQuery)
            ->whereNotNull('latency_ms')
            ->pluck('latency_ms')
            ->map(fn ($l) => (int) $l)
            ->sort()
            ->values()
            ->all();

        $latencyP50 = $this->calculatePercentile($latencies, 50);
        $latencyP95 = $this->calculatePercentile($latencies, 95);
        $latencyAvg = !empty($latencies) ? round(array_sum($latencies) / count($latencies), 1) : null;

        // 2. Tool Metrics & Multi-Item Cart Success
        $runIdsSub = (clone $runsQuery)->select('id');
        $toolCallsQuery = AiToolCall::query()->whereIn('ai_run_id', $runIdsSub);

        $totalToolCalls = (int) (clone $toolCallsQuery)->count();
        $failedToolCalls = (int) (clone $toolCallsQuery)->where('status', 'failed')->count();
        $toolFailureRate = $totalToolCalls > 0 ? round(($failedToolCalls / $totalToolCalls) * 100, 2) : 0.0;

        // Wrong-tool routing: tool calls marked failed with routing or parameter errors
        $wrongToolRoutingCount = (int) (clone $toolCallsQuery)
            ->where('status', 'failed')
            ->where(function ($q) {
                $q->where('tool_name', 'LIKE', '%unknown%')
                    ->orWhere('output', 'LIKE', '%INVALID_TOOL%')
                    ->orWhere('output', 'LIKE', '%TOOL_NOT_FOUND%')
                    ->orWhere('output', 'LIKE', '%UNKNOWN_TOOL%');
            })
            ->count();

        // Multi-item cart success rate
        $cartToolCalls = (clone $toolCallsQuery)
            ->whereIn('tool_name', ['add_to_cart', 'batch_add_to_cart', 'restaurant_cart'])
            ->get();

        $multiItemAttempts = 0;
        $multiItemSuccesses = 0;

        foreach ($cartToolCalls as $tc) {
            $input = is_array($tc->input) ? $tc->input : (json_decode((string) $tc->input, true) ?: []);
            $itemsCount = 0;
            if (isset($input['items']) && is_array($input['items'])) {
                $itemsCount = count($input['items']);
            } elseif (isset($input['quantity']) && (int) $input['quantity'] > 1) {
                $itemsCount = (int) $input['quantity'];
            }

            if ($itemsCount > 1) {
                $multiItemAttempts++;
                if ($tc->status !== 'failed') {
                    $multiItemSuccesses++;
                }
            }
        }

        $multiItemSuccessRate = $multiItemAttempts > 0
            ? round(($multiItemSuccesses / $multiItemAttempts) * 100, 1)
            : ($totalToolCalls > 0 ? 100.0 : null);

        // 3. Factual & Menu Claims from Message Validations
        $messagesQuery = Message::query()->where('created_at', '>=', $since);
        if ($businessId !== null) {
            $messagesQuery->where('business_id', $businessId);
        }

        $totalAiMessages = (int) (clone $messagesQuery)->where('sender_type', 'ai')->count();

        $unsupportedFactualClaims = 0;
        $falseUnavailabilityClaims = 0;

        $validatedMessages = (clone $messagesQuery)
            ->where('sender_type', 'ai')
            ->whereNotNull('metadata')
            ->get();

        foreach ($validatedMessages as $msg) {
            $meta = is_array($msg->metadata) ? $msg->metadata : (json_decode((string) $msg->metadata, true) ?: []);
            $violations = $meta['violations'] ?? ($meta['validation']['violations'] ?? []);

            if (is_array($violations)) {
                foreach ($violations as $v) {
                    $vStr = (string) $v;
                    if (str_starts_with($vStr, 'unsupported_') || str_starts_with($vStr, 'incorrect_price') || str_starts_with($vStr, 'disabled_payment_method')) {
                        $unsupportedFactualClaims++;
                    }
                    if (str_starts_with($vStr, 'false_unavailability')) {
                        $falseUnavailabilityClaims++;
                    }
                }
            }
        }

        // 4. Conversation Turns & Human Handoff
        $convQuery = Conversation::query()->where('created_at', '>=', $since);
        if ($businessId !== null) {
            $convQuery->where('business_id', $businessId);
        }

        $totalConversations = (int) (clone $convQuery)->count();
        $conversations = (clone $convQuery)->with(['messages' => fn ($q) => $q->latest('created_at')->limit(1)])->get();

        $humanHandoffCount = 0;
        $humanHandoffFailures = 0;
        $unansweredCustomerTurns = 0;

        foreach ($conversations as $conv) {
            $handlingMode = $conv->handling_mode ?? 'bot';
            $meta = is_array($conv->metadata) ? $conv->metadata : (json_decode((string) $conv->metadata, true) ?: []);
            $isHandoff = $handlingMode === 'human' || !empty($meta['handoff_required']);

            if ($isHandoff) {
                $humanHandoffCount++;
                if (!empty($meta['handoff_failed'])) {
                    $humanHandoffFailures++;
                }
            }

            // Unanswered customer turns: latest message is from customer
            $lastMsg = $conv->messages->first();
            if ($lastMsg && $lastMsg->sender_type === 'customer') {
                $unansweredCustomerTurns++;
            }
        }

        $handoffFrequency = $totalConversations > 0 ? round(($humanHandoffCount / $totalConversations) * 100, 2) : 0.0;

        // 5. AI Provider Errors, Retries & Tracked Costs
        $providerCallsQuery = AiProviderCall::query()->where('created_at', '>=', $since);
        if ($businessId !== null) {
            $providerCallsQuery->where('business_id', $businessId);
        }

        $totalProviderCalls = (int) (clone $providerCallsQuery)->count();
        $providerErrorsCount = (int) (clone $providerCallsQuery)->where('status', 'failed')->count();
        $providerRetriesCount = (int) (clone $providerCallsQuery)->where('attempt_index', '>', 1)->count();

        $trackedCostPkrSum = (float) (clone $providerCallsQuery)
            ->whereNotNull('billable_ai_total_pkr')
            ->sum('billable_ai_total_pkr');

        // If billable_ai_total_pkr is 0, check provider_cost_pkr
        if ($trackedCostPkrSum === 0.0) {
            $trackedCostPkrSum = (float) (clone $providerCallsQuery)
                ->whereNotNull('provider_cost_pkr')
                ->sum('provider_cost_pkr');
        }

        // Successfully resolved interactions: count confirmed orders or completed conversations
        $ordersQuery = RestaurantOrder::query()->where('created_at', '>=', $since);
        if ($businessId !== null) {
            $ordersQuery->where('business_id', $businessId);
        }
        $confirmedOrdersCount = (int) (clone $ordersQuery)->whereNotIn('status', ['cancelled', 'rejected'])->count();
        $resolvedInteractionsCount = max($confirmedOrdersCount, max(0, $totalConversations - $unansweredCustomerTurns - $humanHandoffFailures));

        $costPerResolvedInteraction = ($resolvedInteractionsCount > 0 && $trackedCostPkrSum > 0)
            ? round($trackedCostPkrSum / $resolvedInteractionsCount, 2)
            : ($totalProviderCalls > 0 && $trackedCostPkrSum > 0 ? round($trackedCostPkrSum / max(1, $totalConversations), 2) : null);

        // Build cleanly structured response
        return [
            'period_days' => $days,
            'business_id' => $businessId,
            'is_tenant_scoped' => $businessId !== null,
            'evaluated_at' => Carbon::now()->toIso8601String(),
            'measured_values' => [
                'unsupported_factual_claims' => [
                    'count' => $unsupportedFactualClaims,
                    'status' => 'measured',
                    'unit' => 'occurrences',
                ],
                'false_item_unavailability_claims' => [
                    'count' => $falseUnavailabilityClaims,
                    'status' => 'measured',
                    'unit' => 'occurrences',
                ],
                'multi_item_cart_success' => [
                    'attempts' => $multiItemAttempts,
                    'successes' => $multiItemSuccesses,
                    'success_rate_percent' => $multiItemSuccessRate,
                    'status' => $multiItemAttempts > 0 ? 'measured' : 'not_measured',
                    'unit' => 'percentage',
                ],
                'tool_failures' => [
                    'total_tool_calls' => $totalToolCalls,
                    'failed_tool_calls' => $failedToolCalls,
                    'failure_rate_percent' => $toolFailureRate,
                    'wrong_tool_routing_count' => $wrongToolRoutingCount,
                    'status' => 'measured',
                    'unit' => 'count',
                ],
                'latest_unanswered_customer_turns' => [
                    'count' => $unansweredCustomerTurns,
                    'status' => 'measured',
                    'unit' => 'conversations',
                ],
                'human_handoff' => [
                    'total_handoffs' => $humanHandoffCount,
                    'frequency_percent' => $handoffFrequency,
                    'handoff_failures' => $humanHandoffFailures,
                    'status' => 'measured',
                    'unit' => 'conversations',
                ],
                'response_latency' => [
                    'total_measured_runs' => count($latencies),
                    'p50_ms' => $latencyP50,
                    'p95_ms' => $latencyP95,
                    'avg_ms' => $latencyAvg,
                    'status' => !empty($latencies) ? 'measured' : 'not_measured',
                    'unit' => 'milliseconds',
                ],
                'ai_provider_reliability' => [
                    'total_provider_calls' => $totalProviderCalls,
                    'error_count' => $providerErrorsCount,
                    'retry_count' => $providerRetriesCount,
                    'status' => 'measured',
                    'unit' => 'calls',
                ],
                'tracked_ai_cost' => [
                    'total_cost_pkr' => round($trackedCostPkrSum, 2),
                    'resolved_interactions' => $resolvedInteractionsCount,
                    'cost_per_resolved_interaction_pkr' => $costPerResolvedInteraction,
                    'status' => $trackedCostPkrSum > 0 ? 'measured' : 'not_measured',
                    'unit' => 'PKR',
                ],
            ],
            'inferred_values' => [
                'estimated_cart_completion_rate' => $totalConversations > 0 && $confirmedOrdersCount > 0
                    ? round(($confirmedOrdersCount / $totalConversations) * 100, 2)
                    : null,
            ],
            'not_measurable' => [
                'customer_sentiment_score' => self::NOT_MEASURED,
                'nuanced_conversation_delight' => self::NOT_MEASURED,
                'unprompted_intent_discovery' => self::NOT_MEASURED,
            ],
        ];
    }

    /**
     * @param array<int, int> $sortedValues
     */
    private function calculatePercentile(array $sortedValues, int $percentile): ?int
    {
        $count = count($sortedValues);
        if ($count === 0) {
            return null;
        }

        $index = (int) ceil(($percentile / 100) * $count) - 1;
        $index = max(0, min($index, $count - 1));

        return $sortedValues[$index];
    }
}
