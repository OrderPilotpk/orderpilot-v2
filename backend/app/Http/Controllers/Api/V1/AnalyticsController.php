<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\Restaurant\Services\RestaurantOrderStateMachine;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnalyticsController extends Controller
{
    /**
     * Get high-level operational performance analytics for current restaurant tenant.
     */
    public function overview(Request $request): JsonResponse
    {
        $businessId = CurrentBusinessResolver::id();
        $business = Business::find($businessId);

        // Feature freeze / unsupported vertical guard: analytics is only for restaurant workspaces
        if ($business && $business->type !== 'restaurant' && (is_string($business->type) ? $business->type : $business->type->value) !== 'restaurant') {
            return ApiResponse::error(
                'VERTICAL_ANALYTICS_UNSUPPORTED',
                'Operational analytics is currently only supported for restaurant workspaces.',
                422
            );
        }

        $timezone = $business?->timezone ?: 'Asia/Karachi';
        $nowTz = Carbon::now($timezone);

        $preset = $request->query('preset');
        $startDateInput = $request->query('start_date');
        $endDateInput = $request->query('end_date');

        // Allowed presets
        $allowedPresets = ['today', 'yesterday', '7days', '30days', 'thisMonth', 'all', 'custom'];

        if ($preset !== null && ! in_array($preset, $allowedPresets, true)) {
            return ApiResponse::error(
                'VALIDATION_ERROR',
                "Invalid preset '{$preset}'. Allowed presets: ".implode(', ', $allowedPresets),
                422
            );
        }

        // Custom date validation
        if ($startDateInput !== null || $endDateInput !== null || $preset === 'custom') {
            if ($startDateInput === null || $endDateInput === null || $startDateInput === '' || $endDateInput === '') {
                return ApiResponse::error(
                    'VALIDATION_ERROR',
                    'Both start_date and end_date are required for custom date range.',
                    422
                );
            }

            try {
                $startParsed = Carbon::parse($startDateInput, $timezone)->startOfDay();
                $endParsed = Carbon::parse($endDateInput, $timezone)->startOfDay();
            } catch (\Throwable) {
                return ApiResponse::error(
                    'VALIDATION_ERROR',
                    'Invalid date format for start_date or end_date.',
                    422
                );
            }

            if ($startParsed->gt($endParsed)) {
                return ApiResponse::error(
                    'VALIDATION_ERROR',
                    'start_date must be before or equal to end_date.',
                    422
                );
            }

            // Half-open interval: [start_date 00:00, end_date + 1 day 00:00)
            $currentStart = $startParsed;
            $currentEnd = $endParsed->copy()->addDay();
            $durationSeconds = (int) abs($currentEnd->diffInSeconds($currentStart, true));
            $activePreset = 'custom';
        } else {
            $activePreset = $preset ?: 'today';

            if ($activePreset === 'yesterday') {
                $currentStart = $nowTz->copy()->subDay()->startOfDay();
                $currentEnd = $currentStart->copy()->addDay();
                $durationSeconds = 86400;
            } elseif ($activePreset === '7days') {
                $currentEnd = $nowTz->copy()->startOfDay()->addDay();
                $currentStart = $currentEnd->copy()->subDays(7);
                $durationSeconds = 7 * 86400;
            } elseif ($activePreset === '30days') {
                $currentEnd = $nowTz->copy()->startOfDay()->addDay();
                $currentStart = $currentEnd->copy()->subDays(30);
                $durationSeconds = 30 * 86400;
            } elseif ($activePreset === 'thisMonth') {
                $currentStart = $nowTz->copy()->startOfMonth()->startOfDay();
                $currentEnd = $nowTz->copy()->startOfDay()->addDay();
                $durationSeconds = (int) abs($currentEnd->diffInSeconds($currentStart, true));
            } elseif ($activePreset === 'all') {
                $currentStart = Carbon::parse('2020-01-01', $timezone)->startOfDay();
                $currentEnd = $nowTz->copy()->startOfDay()->addDay();
                $durationSeconds = (int) abs($currentEnd->diffInSeconds($currentStart, true));
            } else {
                // Default 'today'
                $currentStart = $nowTz->copy()->startOfDay();
                $currentEnd = $currentStart->copy()->addDay();
                $durationSeconds = 86400;
            }
        }

        // Previous period: exact equal duration ending at currentStart [currentStart - durationSeconds, currentStart)
        $prevEnd = $currentStart->copy();
        $prevStart = $prevEnd->copy()->subSeconds($durationSeconds);

        $currentStartUtc = $currentStart->copy()->setTimezone('UTC');
        $currentEndUtc = $currentEnd->copy()->setTimezone('UTC');
        $prevStartUtc = $prevStart->copy()->setTimezone('UTC');
        $prevEndUtc = $prevEnd->copy()->setTimezone('UTC');

        // Helper for percentage comparison without fake +100% on zero baseline
        $calcComparison = function (float $current, float $previous): array {
            if ($previous > 0.0) {
                $pct = round((($current - $previous) / $previous) * 100, 1);

                return [
                    'change_pct' => $pct,
                    'changePct' => $pct,
                    'state' => $pct >= 0 ? 'growth' : 'decline',
                    'is_positive' => $pct >= 0,
                ];
            }

            if ($previous == 0.0 && $current > 0.0) {
                return [
                    'change_pct' => null,
                    'changePct' => null,
                    'state' => 'new_activity',
                    'is_positive' => true,
                ];
            }

            return [
                'change_pct' => 0.0,
                'changePct' => 0.0,
                'state' => 'neutral',
                'is_positive' => true,
            ];
        };

        // 1. Orders Placed in Period (cohort: created_at / placed_at in selected window)
        $ordersToday = RestaurantOrder::where('business_id', $businessId)
            ->where('is_test', false)
            ->where('status', '!=', 'cancelled')
            ->where('created_at', '>=', $currentStartUtc)
            ->where('created_at', '<', $currentEndUtc)
            ->count();

        $ordersYesterday = RestaurantOrder::where('business_id', $businessId)
            ->where('is_test', false)
            ->where('status', '!=', 'cancelled')
            ->where('created_at', '>=', $prevStartUtc)
            ->where('created_at', '<', $prevEndUtc)
            ->count();

        // 2. Revenue Earned in Period (earning event: payment_verified_at for non-COD, completed_at for COD)
        // Legacy paid orders with NULL payment_verified_at have unproven settlement dates and are excluded from date-attributed revenue.
        $revenueEarningExpr = "CASE WHEN LOWER(payment_method) = 'cod' AND (payment_status IS NULL OR payment_status != 'paid') THEN completed_at ELSE payment_verified_at END";

        $currentRevenueAggregates = RestaurantOrder::where('business_id', $businessId)
            ->where('is_test', false)
            ->where('status', '!=', 'cancelled')
            ->where(function ($q) {
                $q->where('payment_status', 'paid')
                    ->orWhere(function ($sub) {
                        $sub->whereRaw("LOWER(payment_method) = 'cod'")
                            ->where('status', 'completed');
                    });
            })
            ->whereRaw("({$revenueEarningExpr}) >= ?", [$currentStartUtc->format('Y-m-d H:i:s')])
            ->whereRaw("({$revenueEarningExpr}) < ?", [$currentEndUtc->format('Y-m-d H:i:s')])
            ->selectRaw('COUNT(*) as settled_count, SUM(total) as revenue')
            ->first();

        $revenueToday = (float) ($currentRevenueAggregates->revenue ?? 0);
        $settledOrdersToday = (int) ($currentRevenueAggregates->settled_count ?? 0);

        $prevRevenueAggregates = RestaurantOrder::where('business_id', $businessId)
            ->where('is_test', false)
            ->where('status', '!=', 'cancelled')
            ->where(function ($q) {
                $q->where('payment_status', 'paid')
                    ->orWhere(function ($sub) {
                        $sub->whereRaw("LOWER(payment_method) = 'cod'")
                            ->where('status', 'completed');
                    });
            })
            ->whereRaw("({$revenueEarningExpr}) >= ?", [$prevStartUtc->format('Y-m-d H:i:s')])
            ->whereRaw("({$revenueEarningExpr}) < ?", [$prevEndUtc->format('Y-m-d H:i:s')])
            ->selectRaw('COUNT(*) as settled_count, SUM(total) as revenue')
            ->first();

        $revenueYesterday = (float) ($prevRevenueAggregates->revenue ?? 0);

        $ordersComparison = $calcComparison((float) $ordersToday, (float) $ordersYesterday);
        $revenueComparison = $calcComparison($revenueToday, $revenueYesterday);

        // 3. Customers Calculations (distinct non-test customers with order OR inbound message activity)
        $currentOrderCust = RestaurantOrder::where('business_id', $businessId)
            ->where('is_test', false)
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('customer_id')
            ->where('created_at', '>=', $currentStartUtc)
            ->where('created_at', '<', $currentEndUtc)
            ->pluck('customer_id');

        $currentInboundMsgCust = Message::query()
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->where('conversations.business_id', $businessId)
            ->where('conversations.channel', '!=', 'test')
            ->where(function ($q) {
                $q->where('messages.direction', 'inbound')
                    ->orWhere('messages.sender_type', 'customer');
            })
            ->whereNotNull('conversations.customer_id')
            ->where('messages.created_at', '>=', $currentStartUtc)
            ->where('messages.created_at', '<', $currentEndUtc)
            ->pluck('conversations.customer_id');

        $allCurrentCustIds = $currentOrderCust->concat($currentInboundMsgCust)->unique()->filter()->values()->all();
        $customersToday = empty($allCurrentCustIds)
            ? 0
            : Customer::whereIn('id', $allCurrentCustIds)->where('is_test', false)->count();

        $prevOrderCust = RestaurantOrder::where('business_id', $businessId)
            ->where('is_test', false)
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('customer_id')
            ->where('created_at', '>=', $prevStartUtc)
            ->where('created_at', '<', $prevEndUtc)
            ->pluck('customer_id');

        $prevInboundMsgCust = Message::query()
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->where('conversations.business_id', $businessId)
            ->where('conversations.channel', '!=', 'test')
            ->where(function ($q) {
                $q->where('messages.direction', 'inbound')
                    ->orWhere('messages.sender_type', 'customer');
            })
            ->whereNotNull('conversations.customer_id')
            ->where('messages.created_at', '>=', $prevStartUtc)
            ->where('messages.created_at', '<', $prevEndUtc)
            ->pluck('conversations.customer_id');

        $allPrevCustIds = $prevOrderCust->concat($prevInboundMsgCust)->unique()->filter()->values()->all();
        $customersYesterday = empty($allPrevCustIds)
            ? 0
            : Customer::whereIn('id', $allPrevCustIds)->where('is_test', false)->count();

        $customersComparison = $calcComparison((float) $customersToday, (float) $customersYesterday);

        // 4. Pending & Active Orders Count (all-time operational backlog using canonical active statuses)
        $pendingOrdersCount = RestaurantOrder::where('business_id', $businessId)
            ->where('is_test', false)
            ->whereIn('status', RestaurantOrderStateMachine::activeStatuses())
            ->count();

        $activeOrders = $pendingOrdersCount;

        // 5. Completed Orders & Fulfillment Duration in Selected Period
        $completedOrders = RestaurantOrder::where('business_id', $businessId)
            ->where('is_test', false)
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', $currentStartUtc)
            ->where('completed_at', '<', $currentEndUtc)
            ->get(['placed_at', 'created_at', 'completed_at']);

        $completedToday = $completedOrders->count();
        $deliveredToday = $completedToday;

        if ($completedToday > 0) {
            $validDurations = $completedOrders->map(function ($order) {
                $start = $order->placed_at ?? $order->created_at;
                if (! $start || ! $order->completed_at) {
                    return null;
                }
                $diff = (int) $start->diffInMinutes($order->completed_at, false);

                return $diff >= 0 ? $diff : null;
            })->filter(fn ($d) => $d !== null);

            $avgFulfillmentMinutes = $validDurations->count() > 0
                ? (int) round($validDurations->avg())
                : null;
        } else {
            $avgFulfillmentMinutes = null;
        }

        // 6. Conversation AI / Human Takeover Autonomy (period-aware message activity)
        $convStats = Message::query()
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->where('conversations.business_id', $businessId)
            ->where('conversations.channel', '!=', 'test')
            ->where('messages.created_at', '>=', $currentStartUtc)
            ->where('messages.created_at', '<', $currentEndUtc)
            ->selectRaw("
                messages.conversation_id,
                MAX(CASE WHEN LOWER(messages.sender_type) IN ('operator', 'staff', 'user', 'agent') AND messages.direction = 'outbound' THEN 1 ELSE 0 END) as has_human,
                MAX(CASE WHEN LOWER(messages.sender_type) IN ('ai', 'bot', 'assistant') AND messages.direction = 'outbound' THEN 1 ELSE 0 END) as has_ai
            ")
            ->groupBy('messages.conversation_id')
            ->get();

        $totalConversations = $convStats->count();

        $humanConversations = 0;
        $aiConversations = 0;

        foreach ($convStats as $row) {
            if ((int) $row->has_human === 1) {
                $humanConversations++;
            } elseif ((int) $row->has_ai === 1) {
                $aiConversations++;
            }
        }

        $handledConversations = $humanConversations + $aiConversations;

        if ($handledConversations > 0) {
            $aiHandledPercentage = (int) round(($aiConversations / $handledConversations) * 100);
            $humanTakeoverPercentage = 100 - $aiHandledPercentage;
        } else {
            $aiHandledPercentage = null;
            $humanTakeoverPercentage = null;
        }

        // 7. Order Source Split (coherent single denominator via DB aggregation, zero fabricated other)
        $sourceAggregates = RestaurantOrder::where('business_id', $businessId)
            ->where('is_test', false)
            ->where('status', '!=', 'cancelled')
            ->where('created_at', '>=', $currentStartUtc)
            ->where('created_at', '<', $currentEndUtc)
            ->selectRaw("
                SUM(CASE WHEN LOWER(source) IN ('whatsapp', 'whatsapp_ai', 'whatsapp_human') THEN 1 ELSE 0 END) as wa_count,
                SUM(CASE WHEN LOWER(source) = 'qr_menu' THEN 1 ELSE 0 END) as qr_count,
                SUM(CASE WHEN LOWER(source) IN ('web', 'storefront', 'online') THEN 1 ELSE 0 END) as web_count,
                SUM(CASE WHEN LOWER(source) IN ('manual', 'pos', 'dashboard') OR source IS NULL THEN 1 ELSE 0 END) as manual_count,
                SUM(CASE WHEN source IS NOT NULL AND LOWER(source) NOT IN ('whatsapp', 'whatsapp_ai', 'whatsapp_human', 'qr_menu', 'web', 'storefront', 'online', 'manual', 'pos', 'dashboard') THEN 1 ELSE 0 END) as other_count
            ")
            ->first();

        $waOrders = (int) ($sourceAggregates->wa_count ?? 0);
        $qrOrders = (int) ($sourceAggregates->qr_count ?? 0);
        $webOrders = (int) ($sourceAggregates->web_count ?? 0);
        $manualOrders = (int) ($sourceAggregates->manual_count ?? 0);
        $otherOrders = (int) ($sourceAggregates->other_count ?? 0);
        $totalSourceOrders = $waOrders + $qrOrders + $webOrders + $manualOrders + $otherOrders;

        if ($totalSourceOrders > 0) {
            $waPct = (int) round(($waOrders / $totalSourceOrders) * 100);
            $qrPct = (int) round(($qrOrders / $totalSourceOrders) * 100);
            $webPct = (int) round(($webOrders / $totalSourceOrders) * 100);
            $manualPct = (int) round(($manualOrders / $totalSourceOrders) * 100);
            $otherPct = (int) round(($otherOrders / $totalSourceOrders) * 100);

            $channelSplit = [
                ['channel' => 'WhatsApp', 'source' => 'whatsapp', 'count' => $waOrders, 'percentage' => $waPct, 'color' => '#16A34A'],
                ['channel' => 'QR Menu', 'source' => 'qr_menu', 'count' => $qrOrders, 'percentage' => $qrPct, 'color' => '#8B5CF6'],
                ['channel' => 'Web Storefront', 'source' => 'web', 'count' => $webOrders, 'percentage' => $webPct, 'color' => '#0EA5E9'],
                ['channel' => 'Manual Entry', 'source' => 'manual', 'count' => $manualOrders, 'percentage' => $manualPct, 'color' => '#2563EB'],
            ];

            if ($otherOrders > 0) {
                $channelSplit[] = [
                    'channel' => 'Other',
                    'source' => 'other',
                    'count' => $otherOrders,
                    'percentage' => $otherPct,
                    'color' => '#64748B',
                ];
            }
        } else {
            $channelSplit = [];
        }

        // 8. Orders Over Time (Database-side aggregation per bucket, zero order row hydration)
        $diffInDays = max(1, (int) round(abs($currentEnd->diffInDays($currentStart, true))));
        $buckets = [];

        if ($diffInDays <= 1) {
            // 6 fixed 4-hour intervals for single-day view
            $timeSlots = [
                '00:00 - 04:00' => [0, 4],
                '04:00 - 08:00' => [4, 8],
                '08:00 - 12:00' => [8, 12],
                '12:00 - 16:00' => [12, 16],
                '16:00 - 20:00' => [16, 20],
                '20:00 - 24:00' => [20, 24],
            ];

            foreach ($timeSlots as $label => [$startHour, $endHour]) {
                $slotStartUtc = $currentStart->copy()->addHours($startHour)->setTimezone('UTC');
                $slotEndUtc = $currentStart->copy()->addHours($endHour)->setTimezone('UTC');
                $buckets[] = [$slotStartUtc, $slotEndUtc, $label];
            }
        } else {
            // Multi-day aggregation (bounded to at most 12 discrete buckets)
            $stepDays = max(1, (int) ceil($diffInDays / 12));
            $cursor = $currentStart->copy();
            while ($cursor->lt($currentEnd)) {
                $slotEnd = $cursor->copy()->addDays($stepDays);
                if ($slotEnd->gt($currentEnd)) {
                    $slotEnd = $currentEnd->copy();
                }

                $label = $stepDays === 1
                    ? $cursor->format('M d')
                    : ($cursor->format('M d').' - '.$slotEnd->copy()->subDay()->format('M d'));

                $buckets[] = [
                    $cursor->copy()->setTimezone('UTC'),
                    $slotEnd->copy()->setTimezone('UTC'),
                    $label,
                ];

                $cursor = $cursor->addDays($stepDays);
            }
        }

        // Execute single SQL query with conditional aggregation for each bucket
        $bucketSelects = [];
        $bindings = [];
        foreach ($buckets as $idx => [$bStart, $bEnd, $bLabel]) {
            $bucketSelects[] = "COUNT(CASE WHEN created_at >= ? AND created_at < ? THEN 1 END) as b{$idx}_orders";
            $bucketSelects[] = "SUM(CASE WHEN ({$revenueEarningExpr}) >= ? AND ({$revenueEarningExpr}) < ? AND (payment_status = 'paid' OR (LOWER(payment_method) = 'cod' AND status = 'completed')) THEN total ELSE 0 END) as b{$idx}_revenue";
            $bindings[] = $bStart->format('Y-m-d H:i:s');
            $bindings[] = $bEnd->format('Y-m-d H:i:s');
            $bindings[] = $bStart->format('Y-m-d H:i:s');
            $bindings[] = $bEnd->format('Y-m-d H:i:s');
        }

        $rawSelect = implode(', ', $bucketSelects);
        $timeSeriesRow = RestaurantOrder::where('business_id', $businessId)
            ->where('is_test', false)
            ->where('status', '!=', 'cancelled')
            ->selectRaw($rawSelect, $bindings)
            ->first();

        $ordersOverTime = [];
        foreach ($buckets as $idx => [$bStart, $bEnd, $bLabel]) {
            $slotOrders = (int) ($timeSeriesRow->{"b{$idx}_orders"} ?? 0);
            $slotRevenue = (float) ($timeSeriesRow->{"b{$idx}_revenue"} ?? 0);
            $ordersOverTime[] = [
                'time' => $bLabel,
                'orders' => $slotOrders,
                'revenue' => round($slotRevenue, 2),
            ];
        }

        // 9. Top Items In Selected Period (only non-test, financially eligible settled orders earned in period)
        $topItemsQuery = RestaurantOrderItem::query()
            ->join('restaurant_orders', 'restaurant_orders.id', '=', 'restaurant_order_items.restaurant_order_id')
            ->where('restaurant_orders.business_id', $businessId)
            ->where('restaurant_orders.is_test', false)
            ->where('restaurant_orders.status', '!=', 'cancelled')
            ->where(function ($q) {
                $q->where('restaurant_orders.payment_status', 'paid')
                    ->orWhere(function ($sub) {
                        $sub->whereRaw("LOWER(restaurant_orders.payment_method) = 'cod'")
                            ->where('restaurant_orders.status', 'completed');
                    });
            })
            ->whereRaw("(CASE WHEN LOWER(restaurant_orders.payment_method) = 'cod' AND (restaurant_orders.payment_status IS NULL OR restaurant_orders.payment_status != 'paid') THEN restaurant_orders.completed_at ELSE restaurant_orders.payment_verified_at END) >= ?", [$currentStartUtc->format('Y-m-d H:i:s')])
            ->whereRaw("(CASE WHEN LOWER(restaurant_orders.payment_method) = 'cod' AND (restaurant_orders.payment_status IS NULL OR restaurant_orders.payment_status != 'paid') THEN restaurant_orders.completed_at ELSE restaurant_orders.payment_verified_at END) < ?", [$currentEndUtc->format('Y-m-d H:i:s')])
            ->selectRaw('restaurant_order_items.item_name_snapshot as name, SUM(restaurant_order_items.quantity) as count, SUM(restaurant_order_items.line_total) as revenue')
            ->groupBy('restaurant_order_items.item_name_snapshot')
            ->orderByDesc('count')
            ->orderByDesc('revenue')
            ->limit(5)
            ->get();

        if ($topItemsQuery->count() > 0) {
            $topItems = $topItemsQuery->map(fn ($item) => [
                'name' => $item->name,
                'count' => (int) $item->count,
                'revenue' => round((float) $item->revenue, 2),
            ])->values()->all();
        } else {
            $topItems = [];
        }

        return ApiResponse::success([
            // Primary structured objects
            'orders_today' => [
                'count' => $ordersToday,
                'change_pct' => $ordersComparison['change_pct'],
                'changePct' => $ordersComparison['changePct'],
                'state' => $ordersComparison['state'],
                'is_positive' => $ordersComparison['is_positive'],
            ],
            'revenue_today' => [
                'amount' => round($revenueToday, 2),
                'change_pct' => $revenueComparison['change_pct'],
                'changePct' => $revenueComparison['changePct'],
                'state' => $revenueComparison['state'],
                'is_positive' => $revenueComparison['is_positive'],
            ],
            'customers_today' => [
                'count' => $customersToday,
                'change_pct' => $customersComparison['change_pct'],
                'changePct' => $customersComparison['changePct'],
                'state' => $customersComparison['state'],
                'is_positive' => $customersComparison['is_positive'],
            ],
            'pending_orders_count' => $pendingOrdersCount,
            'open_orders_count' => $pendingOrdersCount,
            'settled_orders_count' => $settledOrdersToday,
            'settledOrdersCount' => $settledOrdersToday,

            // CamelCase equivalents for JS frontend
            'ordersTodayData' => [
                'count' => $ordersToday,
                'changePct' => $ordersComparison['changePct'],
                'change_pct' => $ordersComparison['change_pct'],
                'state' => $ordersComparison['state'],
                'isPositive' => $ordersComparison['is_positive'],
            ],
            'revenueTodayData' => [
                'amount' => round($revenueToday, 2),
                'changePct' => $revenueComparison['changePct'],
                'change_pct' => $revenueComparison['change_pct'],
                'state' => $revenueComparison['state'],
                'isPositive' => $revenueComparison['is_positive'],
            ],
            'customersTodayData' => [
                'count' => $customersToday,
                'changePct' => $customersComparison['changePct'],
                'change_pct' => $customersComparison['change_pct'],
                'state' => $customersComparison['state'],
                'isPositive' => $customersComparison['is_positive'],
            ],
            'pendingOrdersCount' => $pendingOrdersCount,

            // Direct scalars
            'revenueToday' => round($revenueToday, 2),
            'revenueYesterday' => round($revenueYesterday, 2),
            'revenueChangePct' => $revenueComparison['change_pct'],
            'revenueChangeState' => $revenueComparison['state'],
            'ordersToday' => $ordersToday,
            'ordersYesterday' => $ordersYesterday,
            'ordersChangePct' => $ordersComparison['change_pct'],
            'ordersChangeState' => $ordersComparison['state'],
            'customersToday' => $customersToday,
            'customersYesterday' => $customersYesterday,
            'customersChangePct' => $customersComparison['change_pct'],
            'customersChangeState' => $customersComparison['state'],
            'activeOrders' => $activeOrders,
            'deliveredToday' => $deliveredToday,
            'completedToday' => $completedToday,
            'totalConversations' => $totalConversations,
            'avgFulfillmentMinutes' => $avgFulfillmentMinutes,
            'aiHandledPercentage' => $aiHandledPercentage,
            'humanTakeoverPercentage' => $humanTakeoverPercentage,
            'ordersOverTime' => $ordersOverTime,
            'topItems' => $topItems,
            'channelSplit' => $channelSplit,
            'orderSources' => $channelSplit,
            'period' => [
                'start' => $currentStart->toIso8601String(),
                'end' => $currentEnd->toIso8601String(),
                'preset' => $activePreset,
            ],
        ]);
    }
}
