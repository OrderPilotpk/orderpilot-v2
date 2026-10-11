<?php

namespace App\Domain\AI\Services;

use App\Models\AiProviderCall;
use App\Models\AiRun;
use App\Models\AiToolCall;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\RestaurantOrder;
use Illuminate\Support\Carbon;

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

        // Fetch tool calls to inspect outputs safely across SQLite and PostgreSQL (avoiding LIKE operator incompatibility on json column)
        $allToolCalls = (clone $toolCallsQuery)->get();
        $wrongToolRoutingCount = 0;
        $multiItemAttempts = 0;
        $multiItemSuccesses = 0;
        $hasUnmeasurableBatchAttempts = false;

        foreach ($allToolCalls as $tc) {
            $toolName = strtolower((string) $tc->tool_name);
            $outStr = is_string($tc->output) ? $tc->output : json_encode($tc->output);

            if ($tc->status === 'failed') {
                if (str_contains($toolName, 'unknown')
                    || str_contains((string) $outStr, 'INVALID_TOOL')
                    || str_contains((string) $outStr, 'TOOL_NOT_FOUND')
                    || str_contains((string) $outStr, 'UNKNOWN_TOOL')) {
                    $wrongToolRoutingCount++;
                }
            }

            $toolNameNorm = strtolower(str_replace('_', '', (string) $tc->tool_name));

            // Multi-item cart evaluation: count distinct item lines from explicit batch request/plan, items_added, or observable failed batch traces
            if (in_array($toolNameNorm, ['addtocart', 'batchaddtocart', 'restaurantcart'], true)) {
                $input = is_array($tc->input) ? $tc->input : (json_decode((string) $tc->input, true) ?: []);
                $output = is_array($tc->output) ? $tc->output : (json_decode((string) $tc->output, true) ?: []);
                $errCode = (string) ($output['error'] ?? '');

                // If failed batch intent cannot be reconstructed reliably, report NOT MEASURED rather than inflated rate
                if (! empty($input['unmeasurable_batch'])
                    || ! empty($output['unmeasurable_batch'])
                    || in_array($errCode, ['UNMEASURABLE_BATCH_ATTEMPT', 'UNRECONSTRUCTED_BATCH_INTENT', 'AMBIGUOUS_BATCH_INTENT'], true)
                    || ($output['status'] ?? '') === 'unreconstructed'
                    || (isset($output['reliable_batch_intent']) && $output['reliable_batch_intent'] === false)) {
                    $hasUnmeasurableBatchAttempts = true;
                    continue;
                }

                $distinctItemLines = 0;

                // 1. Explicitly identified batch request/plan in input
                $batchInputItems = null;
                if (isset($input['items']) && is_array($input['items'])) {
                    $batchInputItems = $input['items'];
                } elseif (isset($input['order_plan']) && is_array($input['order_plan'])) {
                    $batchInputItems = $input['order_plan'];
                } elseif (isset($input['batch']) && is_array($input['batch'])) {
                    $batchInputItems = $input['batch'];
                } elseif (isset($input['items_requested']) && is_array($input['items_requested'])) {
                    $batchInputItems = $input['items_requested'];
                }

                if ($batchInputItems !== null) {
                    $distinctItemLines = max($distinctItemLines, $this->countDistinctItemMentions($batchInputItems));
                }

                // 2. Reliable provenance: output.items_added or result.items_added
                $itemsAdded = $output['items_added'] ?? ($output['result']['items_added'] ?? null);
                if (is_array($itemsAdded)) {
                    $distinctItemLines = max($distinctItemLines, $this->countDistinctItemMentions($itemsAdded));
                }

                // 3. Observable failed batch errors in production (e.g. Add_To_Cart returning UNMATCHED_ITEMS_IN_BATCH)
                $isObservableFailedBatch = ($errCode === 'UNMATCHED_ITEMS_IN_BATCH')
                    || (! empty($output['unmatched_segments']) && count((array) $output['unmatched_segments']) >= 1)
                    || ($errCode === 'BATCH_CLARIFICATION_REQUIRED')
                    || str_contains($errCode, 'BATCH_MUTATION');

                // NOTE: Never infer from output.items because it represents the entire cart snapshot!

                // Failed attempts without observable item lines must not silently disappear from denominator
                $isExplicitBatchAttempt = ($distinctItemLines >= 2)
                    || $isObservableFailedBatch
                    || in_array($toolNameNorm, ['batchaddtocart'], true)
                    || ! empty($input['is_batch'])
                    || ($input['action'] ?? '') === 'batch_add';

                if ($isExplicitBatchAttempt) {
                    $multiItemAttempts++;
                    $hasError = ! empty($output['error'])
                        || (isset($output['success']) && $output['success'] === false)
                        || ($tc->status === 'failed');

                    if ($tc->status !== 'failed' && ! $hasError) {
                        $multiItemSuccesses++;
                    }
                }
            }
        }

        // When complete attempts cannot be measured or attempts are zero, return NOT MEASURED!
        $multiItemSuccessRate = (! $hasUnmeasurableBatchAttempts && $multiItemAttempts > 0)
            ? round(($multiItemSuccesses / $multiItemAttempts) * 100, 1)
            : self::NOT_MEASURED;

        $multiItemStatus = (! $hasUnmeasurableBatchAttempts && $multiItemAttempts > 0)
            ? 'measured'
            : 'not_measured';

        // 3. Factual & Menu Claims from Message Validations
        $messagesQuery = Message::query()->where('created_at', '>=', $since);
        if ($businessId !== null) {
            $messagesQuery->where('business_id', $businessId);
        }

        $totalAiMessages = (int) (clone $messagesQuery)->where('sender_type', 'ai')->count();

        $unsupportedFactualClaims = 0;
        $falseUnavailabilityClaims = 0;
        $evaluatedMessagesCount = 0;

        $aiMessages = (clone $messagesQuery)
            ->where('sender_type', 'ai')
            ->get();

        foreach ($aiMessages as $msg) {
            $meta = is_array($msg->metadata) ? $msg->metadata : (json_decode((string) $msg->metadata, true) ?: []);

            // Check actual audit coverage: message has non-empty factual validation metadata
            $hasAuditCoverage = array_key_exists('factual_violations', $meta)
                || array_key_exists('validation', $meta)
                || array_key_exists('violations', $meta);

            if ($hasAuditCoverage) {
                $evaluatedMessagesCount++;

                $violations = $meta['factual_violations']
                    ?? ($meta['validation']['violations'] ?? ($meta['violations'] ?? []));

                if (is_array($violations)) {
                    foreach ($violations as $v) {
                        $vStr = (string) $v;
                        if (str_starts_with($vStr, 'unsupported_')
                            || str_starts_with($vStr, 'incorrect_price')
                            || str_starts_with($vStr, 'disabled_payment_method')
                            || str_starts_with($vStr, 'payment_bypass_attempt')
                            || str_starts_with($vStr, 'fictional_menu_item')) {
                            $unsupportedFactualClaims++;
                        }
                        if (str_starts_with($vStr, 'false_unavailability')) {
                            $falseUnavailabilityClaims++;
                        }
                    }
                }
            }
        }

        $unevaluatedMessagesCount = max(0, $totalAiMessages - $evaluatedMessagesCount);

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

        // Distinguish provider operating costs from customer billable amounts
        $providerCostPkrSum = (float) (clone $providerCallsQuery)
            ->whereNotNull('provider_cost_pkr')
            ->sum('provider_cost_pkr');

        $providerCostUsdSum = (float) (clone $providerCallsQuery)
            ->whereNotNull('provider_cost_usd')
            ->sum('provider_cost_usd');

        $customerBillablePkrSum = (float) (clone $providerCallsQuery)
            ->whereNotNull('billable_ai_total_pkr')
            ->sum('billable_ai_total_pkr');

        // Verifiable denominator: ONLY confirmed/completed/paid orders with proven AI execution linkage!
        // Canonical production source is whatsapp_ai. Merely placed/pending orders are NOT successfully resolved.
        $ordersQuery = RestaurantOrder::query()
            ->where('is_test', false)
            ->where('created_at', '>=', $since)
            ->whereNotIn('status', ['cancelled', 'rejected'])
            ->where(function ($q) {
                // Must be confirmed/completed/delivered OR paid. Merely placed/pending/new is NOT resolved.
                $q->whereIn('status', ['confirmed', 'completed', 'delivered'])
                    ->orWhere('payment_status', 'paid');
            })
            ->where(function ($q) {
                // Canonical production source from RestaurantOrderService
                $q->where(function ($aiOrderQ) {
                    $aiOrderQ->where('source', 'whatsapp_ai')
                        ->where(function ($humanCheck) {
                            $humanCheck->whereNull('conversation_id')
                                ->orWhereDoesntHave('conversation', function ($convQ) {
                                    $convQ->where('handling_mode', 'human');
                                });
                        });
                })->orWhere(function ($sub) {
                    // Or source = whatsapp/ai with proven AI execution linkage via conversation
                    $sub->whereIn('source', ['whatsapp', 'ai'])
                        ->whereNotNull('conversation_id')
                        ->whereHas('conversation', function ($convQ) {
                            $convQ->where(function ($cq) {
                                $cq->whereNull('handling_mode')->orWhere('handling_mode', '!=', 'human');
                            })->where(function ($proofQ) {
                                $proofQ->whereHas('messages', function ($mq) {
                                    $mq->where('sender_type', 'ai');
                                })->orWhereExists(function ($runQ) {
                                    $runQ->selectRaw(1)
                                        ->from('ai_runs')
                                        ->whereColumn('ai_runs.conversation_id', 'conversations.id');
                                });
                            });
                        });
                });
            });

        if ($businessId !== null) {
            $ordersQuery->where('business_id', $businessId);
        }

        $confirmedAiOrdersCount = (int) (clone $ordersQuery)->count();

        // Only use a denominator when AI-origin resolution is directly verifiable and appropriately linked to cost.
        // Otherwise return NOT MEASURED!
        $hasVerifiableDenominator = ($confirmedAiOrdersCount > 0) && ($providerCostPkrSum > 0 || $customerBillablePkrSum > 0);

        $costPerResolvedInteraction = $hasVerifiableDenominator
            ? round($providerCostPkrSum / $confirmedAiOrdersCount, 2)
            : self::NOT_MEASURED;

        $billablePerResolvedInteraction = $hasVerifiableDenominator
            ? round($customerBillablePkrSum / $confirmedAiOrdersCount, 2)
            : self::NOT_MEASURED;

        $isCostMeasured = $hasVerifiableDenominator;

        // Build cleanly structured response
        return [
            'period_days' => $days,
            'business_id' => $businessId,
            'is_tenant_scoped' => $businessId !== null,
            'evaluated_at' => Carbon::now()->toIso8601String(),
            'measured_values' => [
                'unsupported_factual_claims' => [
                    'count' => $evaluatedMessagesCount > 0 ? $unsupportedFactualClaims : self::NOT_MEASURED,
                    'evaluated_messages_count' => $evaluatedMessagesCount,
                    'unevaluated_messages_count' => $unevaluatedMessagesCount,
                    'total_ai_messages' => $totalAiMessages,
                    'status' => $evaluatedMessagesCount > 0 ? 'measured' : 'not_measured',
                    'unit' => 'occurrences',
                ],
                'false_item_unavailability_claims' => [
                    'count' => $evaluatedMessagesCount > 0 ? $falseUnavailabilityClaims : self::NOT_MEASURED,
                    'evaluated_messages_count' => $evaluatedMessagesCount,
                    'unevaluated_messages_count' => $unevaluatedMessagesCount,
                    'total_ai_messages' => $totalAiMessages,
                    'status' => $evaluatedMessagesCount > 0 ? 'measured' : 'not_measured',
                    'unit' => 'occurrences',
                ],
                'multi_item_cart_success' => [
                    'attempts' => $multiItemAttempts,
                    'successes' => $multiItemSuccesses,
                    'success_rate_percent' => $multiItemSuccessRate,
                    'status' => $multiItemStatus,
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
                    'provider_operating_cost_pkr' => round($providerCostPkrSum, 2),
                    'provider_operating_cost_usd' => round($providerCostUsdSum, 4),
                    'customer_billable_total_pkr' => round($customerBillablePkrSum, 2),
                    // Documented fixed invariant: strictly customer billable total in PKR (zero fallback to provider operating cost)
                    'total_cost_pkr' => round($customerBillablePkrSum, 2),
                    'verifiable_resolved_interactions_count' => $confirmedAiOrdersCount,
                    'cost_per_resolved_interaction_pkr' => $costPerResolvedInteraction,
                    'billable_per_resolved_interaction_pkr' => $billablePerResolvedInteraction,
                    'status' => $isCostMeasured ? 'measured' : 'not_measured',
                    'unit' => 'PKR',
                ],
            ],
            'inferred_values' => [
                'inferred_resolved_interactions_estimate' => max(0, $totalConversations - $unansweredCustomerTurns - $humanHandoffFailures),
                'estimated_cart_completion_rate' => $totalConversations > 0 && $confirmedAiOrdersCount > 0
                    ? round(($confirmedAiOrdersCount / $totalConversations) * 100, 2)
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
     * Count distinct item mentions in an identified batch payload.
     *
     * @param array<int|string, mixed> $items
     */
    private function countDistinctItemMentions(array $items): int
    {
        $keys = [];
        foreach ($items as $idx => $item) {
            if (is_array($item)) {
                $key = $item['menu_item_id']
                    ?? ($item['item_id']
                    ?? ($item['id']
                    ?? ($item['name']
                    ?? ($item['item'] ?? null))));

                if ($key === null) {
                    $key = 'line_' . $idx;
                }
            } else {
                $key = (string) $item;
            }
            $keys[(string) $key] = true;
        }

        return count($keys);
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
