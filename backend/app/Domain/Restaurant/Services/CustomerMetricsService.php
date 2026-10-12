<?php

namespace App\Domain\Restaurant\Services;

use App\Models\Customer;
use App\Models\RestaurantOrder;

class CustomerMetricsService
{
    /**
     * Canonical recalculation of customer lifetime metrics.
     * Definition:
     * - total_orders: Count of completed orders belonging to this customer (status = 'completed', is_test = false)
     * - total_spend: Sum of total for paid/settled orders (payment_status = 'paid' OR (payment_method = 'cod' AND status = 'completed'), is_test = false)
     * - last_active_at: Latest activity across orders, non-test conversations, or previous activity timestamp
     */
    public static function recalculate(Customer|string $customerOrId): void
    {
        $customer = $customerOrId instanceof Customer ? $customerOrId : Customer::find($customerOrId);
        if (! $customer) {
            return;
        }

        $customerId = $customer->id;
        $orders = RestaurantOrder::where('customer_id', $customerId)
            ->where('is_test', false)
            ->where('status', '!=', 'cancelled')
            ->get();

        $completedCount = $orders->where('status', 'completed')->count();

        $paidTotal = (float) $orders->filter(function (RestaurantOrder $order) {
            if ($order->payment_status === 'paid') {
                return true;
            }
            $isCod = strtolower((string) $order->payment_method) === 'cod';

            return $isCod && $order->status === 'completed';
        })->sum('total');

        $latestConvTime = $customer->conversations()
            ->where('channel', '!=', 'test')
            ->latest('last_message_at')
            ->value('last_message_at');

        $latestOrderTime = $orders->max('created_at');
        $maxTime = collect([$customer->last_active_at, $latestConvTime, $latestOrderTime])->filter()->max();

        $customer->update([
            'total_orders' => $completedCount,
            'total_spend' => round($paidTotal, 2),
            'last_active_at' => $maxTime ?? now(),
        ]);
    }
}
