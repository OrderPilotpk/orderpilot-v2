<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnalyticsController extends Controller
{
    /**
     * Get high-level operational performance analytics for current tenant.
     */
    public function overview(Request $request): JsonResponse
    {
        $businessId = CurrentBusinessResolver::id();
        $business = Business::find($businessId);
        $timezone = $business?->timezone ?: 'Asia/Karachi';

        $nowTz = Carbon::now($timezone);

        $preset = $request->query('preset', 'today');
        $startDateInput = $request->query('start_date');
        $endDateInput = $request->query('end_date');

        if ($startDateInput && $endDateInput) {
            $periodStart = Carbon::parse($startDateInput, $timezone)->startOfDay();
            $periodEnd = Carbon::parse($endDateInput, $timezone)->endOfDay();
        } elseif ($preset === 'yesterday') {
            $periodStart = $nowTz->copy()->subDay()->startOfDay();
            $periodEnd = $nowTz->copy()->subDay()->endOfDay();
        } elseif ($preset === '7days') {
            $periodStart = $nowTz->copy()->subDays(6)->startOfDay();
            $periodEnd = $nowTz->copy()->endOfDay();
        } elseif ($preset === '30days') {
            $periodStart = $nowTz->copy()->subDays(29)->startOfDay();
            $periodEnd = $nowTz->copy()->endOfDay();
        } elseif ($preset === 'thisMonth') {
            $periodStart = $nowTz->copy()->startOfMonth()->startOfDay();
            $periodEnd = $nowTz->copy()->endOfDay();
        } elseif ($preset === 'all') {
            $periodStart = Carbon::parse('2020-01-01', $timezone)->startOfDay();
            $periodEnd = $nowTz->copy()->addDay()->endOfDay();
        } else {
            // Default 'today'
            $periodStart = $nowTz->copy()->startOfDay();
            $periodEnd = $nowTz->copy()->endOfDay();
        }

        $diffInDays = max(1, (int) round($periodEnd->diffInDays($periodStart)));
        $prevPeriodEnd = $periodStart->copy()->subSecond();
        $prevPeriodStart = $prevPeriodEnd->copy()->subDays($diffInDays)->startOfDay();

        $periodStartUtc = $periodStart->copy()->setTimezone('UTC');
        $periodEndUtc = $periodEnd->copy()->setTimezone('UTC');
        $prevPeriodStartUtc = $prevPeriodStart->copy()->setTimezone('UTC');
        $prevPeriodEndUtc = $prevPeriodEnd->copy()->setTimezone('UTC');

        // Helper for percentage change comparison
        $calcChangePct = function (float $current, float $previous): float {
            if ($previous <= 0.0) {
                return $current > 0 ? 100.0 : 0.0;
            }
            return round((($current - $previous) / $previous) * 100, 1);
        };

        // 1. Orders Calculations (non-cancelled)
        $ordersToday = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$periodStartUtc, $periodEndUtc])
            ->where('status', '!=', 'cancelled')
            ->count();

        $ordersYesterday = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$prevPeriodStartUtc, $prevPeriodEndUtc])
            ->where('status', '!=', 'cancelled')
            ->count();

        $ordersChangePct = $calcChangePct($ordersToday, $ordersYesterday);

        // 2. Revenue Calculations (non-cancelled)
        $revenueToday = (float) RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$periodStartUtc, $periodEndUtc])
            ->where('status', '!=', 'cancelled')
            ->sum('total');

        $revenueYesterday = (float) RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$prevPeriodStartUtc, $prevPeriodEndUtc])
            ->where('status', '!=', 'cancelled')
            ->sum('total');

        $revenueChangePct = $calcChangePct($revenueToday, $revenueYesterday);

        // 3. Customers Calculations (unique customers from orders & conversations)
        $currentOrderCust = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$periodStartUtc, $periodEndUtc])
            ->where('status', '!=', 'cancelled')
            ->pluck('customer_id')
            ->filter();
        $currentConvCust = Conversation::where('business_id', $businessId)
            ->whereBetween('updated_at', [$periodStartUtc, $periodEndUtc])
            ->pluck('customer_id')
            ->filter();
        $customersToday = $currentOrderCust->concat($currentConvCust)->unique()->count();

        $prevOrderCust = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$prevPeriodStartUtc, $prevPeriodEndUtc])
            ->where('status', '!=', 'cancelled')
            ->pluck('customer_id')
            ->filter();
        $prevConvCust = Conversation::where('business_id', $businessId)
            ->whereBetween('updated_at', [$prevPeriodStartUtc, $prevPeriodEndUtc])
            ->pluck('customer_id')
            ->filter();
        $customersYesterday = $prevOrderCust->concat($prevConvCust)->unique()->count();

        $customersChangePct = $calcChangePct($customersToday, $customersYesterday);

        // 4. Pending & Active Orders Count
        $pendingOrdersCount = RestaurantOrder::where('business_id', $businessId)
            ->whereIn('status', ['pending', 'new', 'preparing', 'confirmed'])
            ->count();

        $activeOrders = $pendingOrdersCount;

        $deliveredToday = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$periodStartUtc, $periodEndUtc])
            ->whereIn('status', ['delivered', 'completed'])
            ->count();

        // 5. Average Fulfillment Minutes
        $completedOrders = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$periodStartUtc, $periodEndUtc])
            ->whereIn('status', ['delivered', 'completed'])
            ->whereNotNull('completed_at')
            ->get();

        if ($completedOrders->count() > 0) {
            $totalMinutes = $completedOrders->sum(function ($order) {
                return $order->placed_at ? $order->completed_at->diffInMinutes($order->placed_at) : $order->completed_at->diffInMinutes($order->created_at);
            });
            $avgFulfillmentMinutes = (int) round($totalMinutes / $completedOrders->count());
        } else {
            $avgFulfillmentMinutes = 15;
        }

        // 6. Conversation AI / Human Takeover Autonomy
        $totalConversations = Conversation::where('business_id', $businessId)->count();
        $aiConversations = Conversation::where('business_id', $businessId)
            ->where('handling_mode', 'ai')
            ->count();

        if ($totalConversations > 0) {
            $aiHandledPercentage = (int) round(($aiConversations / $totalConversations) * 100);
            $humanTakeoverPercentage = 100 - $aiHandledPercentage;
        } else {
            $aiHandledPercentage = 100;
            $humanTakeoverPercentage = 0;
        }

        // 7. Channel Split
        $whatsappOrders = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$periodStartUtc, $periodEndUtc])
            ->whereIn('source', ['whatsapp_ai', 'whatsapp'])
            ->count();
        $manualOrders = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$periodStartUtc, $periodEndUtc])
            ->where('source', 'manual')
            ->count();
        $totalOrdersCount = $whatsappOrders + $manualOrders;

        if ($totalOrdersCount > 0) {
            $waPct = (int) round(($whatsappOrders / $totalOrdersCount) * 100);
            $manualPct = 100 - $waPct;
        } else {
            $waPct = $aiHandledPercentage;
            $manualPct = 0;
        }

        $channelSplit = [
            ['channel' => 'WhatsApp AI', 'percentage' => $waPct, 'color' => '#16A34A'],
            ['channel' => 'Staff Takeover', 'percentage' => $humanTakeoverPercentage, 'color' => '#F59E0B'],
            ['channel' => 'Manual Entry', 'percentage' => $manualPct, 'color' => '#2563EB'],
        ];

        // 8. Orders Over Time
        $ordersOverTime = [];
        if ($diffInDays <= 1) {
            // Hourly breakdown for single day
            $timeSlots = [
                '1:00 AM' => [0, 3],
                '5:00 AM' => [4, 7],
                '9:00 AM' => [8, 11],
                '1:00 PM' => [12, 15],
                '5:00 PM' => [16, 19],
                '9:00 PM' => [20, 23],
            ];

            foreach ($timeSlots as $label => [$startHour, $endHour]) {
                $slotStart = $periodStart->copy()->addHours($startHour)->setTimezone('UTC');
                $slotEnd = $periodStart->copy()->addHours($endHour)->endOfHour()->setTimezone('UTC');

                $slotOrders = RestaurantOrder::where('business_id', $businessId)
                    ->whereBetween('created_at', [$slotStart, $slotEnd])
                    ->where('status', '!=', 'cancelled')
                    ->get();

                $ordersOverTime[] = [
                    'time' => $label,
                    'orders' => $slotOrders->count(),
                    'revenue' => (float) $slotOrders->sum('total'),
                ];
            }
        } else {
            // Multi-day timeline breakdown
            $stepDays = max(1, (int) ceil($diffInDays / 12));
            $cursor = $periodStart->copy();
            while ($cursor <= $periodEnd) {
                $slotEnd = $cursor->copy()->addDays($stepDays - 1)->endOfDay();
                if ($slotEnd > $periodEnd) {
                    $slotEnd = $periodEnd->copy();
                }

                $cursorUtc = $cursor->copy()->setTimezone('UTC');
                $slotEndUtc = $slotEnd->copy()->setTimezone('UTC');

                $slotOrders = RestaurantOrder::where('business_id', $businessId)
                    ->whereBetween('created_at', [$cursorUtc, $slotEndUtc])
                    ->where('status', '!=', 'cancelled')
                    ->get();

                $label = $stepDays === 1 ? $cursor->format('M d') : ($cursor->format('M d') . ' - ' . $slotEnd->format('M d'));

                $ordersOverTime[] = [
                    'time' => $label,
                    'orders' => $slotOrders->count(),
                    'revenue' => (float) $slotOrders->sum('total'),
                ];

                $cursor = $cursor->addDays($stepDays)->startOfDay();
            }
        }

        // 9. Top Items In Selected Period
        $topItemsQuery = RestaurantOrderItem::query()
            ->join('restaurant_orders', 'restaurant_orders.id', '=', 'restaurant_order_items.restaurant_order_id')
            ->where('restaurant_orders.business_id', $businessId)
            ->where('restaurant_orders.status', '!=', 'cancelled')
            ->whereBetween('restaurant_orders.created_at', [$periodStartUtc, $periodEndUtc])
            ->selectRaw('restaurant_order_items.item_name_snapshot as name, SUM(restaurant_order_items.quantity) as count, SUM(restaurant_order_items.line_total) as revenue')
            ->groupBy('restaurant_order_items.item_name_snapshot')
            ->orderByDesc('count')
            ->limit(5)
            ->get();

        if ($topItemsQuery->count() > 0) {
            $topItems = $topItemsQuery->map(fn ($item) => [
                'name' => $item->name,
                'count' => (int) $item->count,
                'revenue' => (float) $item->revenue,
            ])->values()->all();
        } else {
            $menuItems = MenuItem::where('business_id', $businessId)
                ->where('is_available', true)
                ->limit(5)
                ->get();

            $topItems = $menuItems->map(fn ($item) => [
                'name' => $item->name,
                'count' => 0,
                'revenue' => 0.0,
            ])->values()->all();
        }

        return ApiResponse::success([
            // Primary structured objects requested:
            'orders_today' => [
                'count' => $ordersToday,
                'change_pct' => $ordersChangePct,
                'is_positive' => $ordersChangePct >= 0,
            ],
            'revenue_today' => [
                'amount' => $revenueToday,
                'change_pct' => $revenueChangePct,
                'is_positive' => $revenueChangePct >= 0,
            ],
            'customers_today' => [
                'count' => $customersToday,
                'change_pct' => $customersChangePct,
                'is_positive' => $customersChangePct >= 0,
            ],
            'pending_orders_count' => $pendingOrdersCount,

            // CamelCase equivalents for JS frontend:
            'ordersTodayData' => [
                'count' => $ordersToday,
                'changePct' => $ordersChangePct,
                'isPositive' => $ordersChangePct >= 0,
            ],
            'revenueTodayData' => [
                'amount' => $revenueToday,
                'changePct' => $revenueChangePct,
                'isPositive' => $revenueChangePct >= 0,
            ],
            'customersTodayData' => [
                'count' => $customersToday,
                'changePct' => $customersChangePct,
                'isPositive' => $customersChangePct >= 0,
            ],
            'pendingOrdersCount' => $pendingOrdersCount,

            // Direct scalars:
            'revenueToday' => $revenueToday,
            'revenueYesterday' => $revenueYesterday,
            'revenueChangePct' => $revenueChangePct,
            'ordersToday' => $ordersToday,
            'ordersYesterday' => $ordersYesterday,
            'ordersChangePct' => $ordersChangePct,
            'customersToday' => $customersToday,
            'customersYesterday' => $customersYesterday,
            'customersChangePct' => $customersChangePct,
            'activeOrders' => $activeOrders,
            'deliveredToday' => $deliveredToday,
            'totalConversations' => $totalConversations,
            'avgFulfillmentMinutes' => $avgFulfillmentMinutes,
            'aiHandledPercentage' => $aiHandledPercentage,
            'humanTakeoverPercentage' => $humanTakeoverPercentage,
            'ordersOverTime' => $ordersOverTime,
            'topItems' => $topItems,
            'channelSplit' => $channelSplit,
        ]);
    }
}
