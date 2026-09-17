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

class AnalyticsController extends Controller
{
    /**
     * Get high-level operational performance analytics for current tenant.
     */
    public function overview(): JsonResponse
    {
        $businessId = CurrentBusinessResolver::id();
        $business = Business::find($businessId);
        $timezone = $business?->timezone ?: 'Asia/Karachi';

        // 1. Timezone-aware date boundaries (converted to UTC for database querying)
        $nowTz = Carbon::now($timezone);
        $todayStart = $nowTz->copy()->startOfDay()->setTimezone('UTC');
        $todayEnd = $nowTz->copy()->endOfDay()->setTimezone('UTC');

        $yesterdayStart = $nowTz->copy()->subDay()->startOfDay()->setTimezone('UTC');
        $yesterdayEnd = $nowTz->copy()->subDay()->endOfDay()->setTimezone('UTC');

        // Helper for percentage change comparison vs yesterday
        $calcChangePct = function (float $today, float $yesterday): float {
            if ($yesterday <= 0.0) {
                return $today > 0 ? 100.0 : 0.0;
            }
            return round((($today - $yesterday) / $yesterday) * 100, 1);
        };

        // 2. Orders Calculations (non-cancelled)
        $ordersToday = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$todayStart, $todayEnd])
            ->where('status', '!=', 'cancelled')
            ->count();

        $ordersYesterday = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$yesterdayStart, $yesterdayEnd])
            ->where('status', '!=', 'cancelled')
            ->count();

        $ordersChangePct = $calcChangePct($ordersToday, $ordersYesterday);

        // 3. Revenue Calculations (non-cancelled)
        $revenueToday = (float) RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$todayStart, $todayEnd])
            ->where('status', '!=', 'cancelled')
            ->sum('total');

        $revenueYesterday = (float) RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$yesterdayStart, $yesterdayEnd])
            ->where('status', '!=', 'cancelled')
            ->sum('total');

        $revenueChangePct = $calcChangePct($revenueToday, $revenueYesterday);

        // 4. Customers Calculations (unique customers from orders & conversations)
        $todayOrderCust = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$todayStart, $todayEnd])
            ->where('status', '!=', 'cancelled')
            ->pluck('customer_id')
            ->filter();
        $todayConvCust = Conversation::where('business_id', $businessId)
            ->whereBetween('updated_at', [$todayStart, $todayEnd])
            ->pluck('customer_id')
            ->filter();
        $customersToday = $todayOrderCust->concat($todayConvCust)->unique()->count();

        $yesterdayOrderCust = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$yesterdayStart, $yesterdayEnd])
            ->where('status', '!=', 'cancelled')
            ->pluck('customer_id')
            ->filter();
        $yesterdayConvCust = Conversation::where('business_id', $businessId)
            ->whereBetween('updated_at', [$yesterdayStart, $yesterdayEnd])
            ->pluck('customer_id')
            ->filter();
        $customersYesterday = $yesterdayOrderCust->concat($yesterdayConvCust)->unique()->count();

        $customersChangePct = $calcChangePct($customersToday, $customersYesterday);

        // 5. Pending & Active Orders Count
        $pendingOrdersCount = RestaurantOrder::where('business_id', $businessId)
            ->whereIn('status', ['pending', 'new', 'preparing', 'confirmed'])
            ->count();

        $activeOrders = $pendingOrdersCount;

        $deliveredToday = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$todayStart, $todayEnd])
            ->whereIn('status', ['delivered', 'completed'])
            ->count();

        // 6. Average Fulfillment Minutes
        $completedOrdersToday = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$todayStart, $todayEnd])
            ->whereIn('status', ['delivered', 'completed'])
            ->whereNotNull('completed_at')
            ->get();

        if ($completedOrdersToday->count() > 0) {
            $totalMinutes = $completedOrdersToday->sum(function ($order) {
                return $order->placed_at ? $order->completed_at->diffInMinutes($order->placed_at) : $order->completed_at->diffInMinutes($order->created_at);
            });
            $avgFulfillmentMinutes = (int) round($totalMinutes / $completedOrdersToday->count());
        } else {
            $avgFulfillmentMinutes = 15;
        }

        // 7. Conversation AI / Human Takeover Autonomy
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

        // 8. Channel Split
        $whatsappOrders = RestaurantOrder::where('business_id', $businessId)
            ->whereIn('source', ['whatsapp_ai', 'whatsapp'])
            ->count();
        $manualOrders = RestaurantOrder::where('business_id', $businessId)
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

        // 9. Orders Over Time (6 Time Windows Covering Today)
        $ordersOverTime = [];
        $timeSlots = [
            '1:00 AM' => [0, 3],
            '5:00 AM' => [4, 7],
            '9:00 AM' => [8, 11],
            '1:00 PM' => [12, 15],
            '5:00 PM' => [16, 19],
            '9:00 PM' => [20, 23],
        ];

        foreach ($timeSlots as $label => [$startHour, $endHour]) {
            $slotStart = $nowTz->copy()->startOfDay()->addHours($startHour)->setTimezone('UTC');
            $slotEnd = $nowTz->copy()->startOfDay()->addHours($endHour)->endOfHour()->setTimezone('UTC');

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

        // 10. Top Items Today (or overall for business)
        $topItemsQuery = RestaurantOrderItem::query()
            ->join('restaurant_orders', 'restaurant_orders.id', '=', 'restaurant_order_items.restaurant_order_id')
            ->where('restaurant_orders.business_id', $businessId)
            ->where('restaurant_orders.status', '!=', 'cancelled')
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
