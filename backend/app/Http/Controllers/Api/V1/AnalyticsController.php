<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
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
        $preset = $request->query('preset', 'today');
        $startDateInput = $request->query('start_date');
        $endDateInput = $request->query('end_date');

        if ($startDateInput && $endDateInput) {
            $periodStart = Carbon::parse($startDateInput)->startOfDay();
            $periodEnd = Carbon::parse($endDateInput)->endOfDay();
        } elseif ($preset === 'yesterday') {
            $periodStart = Carbon::yesterday()->startOfDay();
            $periodEnd = Carbon::yesterday()->endOfDay();
        } elseif ($preset === '7days') {
            $periodStart = Carbon::today()->subDays(6)->startOfDay();
            $periodEnd = Carbon::today()->endOfDay();
        } elseif ($preset === '30days') {
            $periodStart = Carbon::today()->subDays(29)->startOfDay();
            $periodEnd = Carbon::today()->endOfDay();
        } elseif ($preset === 'thisMonth') {
            $periodStart = Carbon::today()->startOfMonth()->startOfDay();
            $periodEnd = Carbon::today()->endOfDay();
        } elseif ($preset === 'all') {
            $periodStart = Carbon::parse('2020-01-01')->startOfDay();
            $periodEnd = Carbon::tomorrow()->endOfDay();
        } else {
            // Default 'today'
            $periodStart = Carbon::today()->startOfDay();
            $periodEnd = Carbon::today()->endOfDay();
        }

        $diffInDays = max(1, (int) round($periodEnd->diffInDays($periodStart)));
        $prevPeriodEnd = $periodStart->copy()->subSecond();
        $prevPeriodStart = $prevPeriodEnd->copy()->subDays($diffInDays)->startOfDay();

        // 1. Revenue Calculations
        $revenueToday = (float) RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$periodStart, $periodEnd])
            ->where('status', '!=', 'cancelled')
            ->sum('total');

        $revenueYesterday = (float) RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$prevPeriodStart, $prevPeriodEnd])
            ->where('status', '!=', 'cancelled')
            ->sum('total');

        if ($revenueYesterday > 0) {
            $revenueChangePct = round((($revenueToday - $revenueYesterday) / $revenueYesterday) * 100, 1);
        } else {
            $revenueChangePct = $revenueToday > 0 ? 100.0 : 0.0;
        }

        // 2. Order Counts
        $ordersToday = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$periodStart, $periodEnd])
            ->count();

        $activeOrders = RestaurantOrder::where('business_id', $businessId)
            ->whereIn('status', ['new', 'pending', 'confirmed', 'processing', 'preparing', 'ready'])
            ->count();

        $deliveredToday = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$periodStart, $periodEnd])
            ->whereIn('status', ['delivered', 'completed'])
            ->count();

        // 3. Average Fulfillment Minutes
        $completedOrders = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$periodStart, $periodEnd])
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

        // 4. Conversation AI / Human Takeover Autonomy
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

        // 5. Channel Split
        $whatsappOrders = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$periodStart, $periodEnd])
            ->whereIn('source', ['whatsapp_ai', 'whatsapp'])
            ->count();
        $manualOrders = RestaurantOrder::where('business_id', $businessId)
            ->whereBetween('created_at', [$periodStart, $periodEnd])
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

        // 6. Orders Over Time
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
                $slotStart = $periodStart->copy()->addHours($startHour);
                $slotEnd = $periodStart->copy()->addHours($endHour)->endOfHour();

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

                $slotOrders = RestaurantOrder::where('business_id', $businessId)
                    ->whereBetween('created_at', [$cursor, $slotEnd])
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

        // 7. Top Items In Selected Period
        $topItemsQuery = RestaurantOrderItem::query()
            ->join('restaurant_orders', 'restaurant_orders.id', '=', 'restaurant_order_items.restaurant_order_id')
            ->where('restaurant_orders.business_id', $businessId)
            ->where('restaurant_orders.status', '!=', 'cancelled')
            ->whereBetween('restaurant_orders.created_at', [$periodStart, $periodEnd])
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
            'revenueToday' => $revenueToday,
            'revenueYesterday' => $revenueYesterday,
            'revenueChangePct' => $revenueChangePct,
            'ordersToday' => $ordersToday,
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
