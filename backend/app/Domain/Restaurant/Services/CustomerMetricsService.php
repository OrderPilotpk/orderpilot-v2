<?php

namespace App\Domain\Restaurant\Services;

use App\Models\Customer;
use App\Models\RestaurantOrder;

class CustomerMetricsService
{
    /**
     * Canonical recalculation of customer lifetime metrics.
     * Definition:
     * - total_orders: Count of non-cancelled orders belonging to this customer (status != 'cancelled')
     * - total_spend: Sum of total for non-cancelled orders belonging to this customer (status != 'cancelled')
     * - last_active_at: Current timestamp or latest order placed_at
     */
    public static function recalculate(Customer|string $customerOrId): void
    {
        $customer = $customerOrId instanceof Customer ? $customerOrId : Customer::find($customerOrId);
        if (!$customer) {
            return;
        }

        $customerId = $customer->id;
        $nonCancelledOrders = RestaurantOrder::where('customer_id', $customerId)
            ->where('status', '!=', 'cancelled')
            ->get();

        $customer->update([
            'total_orders' => $nonCancelledOrders->count(),
            'total_spend' => (float) $nonCancelledOrders->sum('total'),
            'last_active_at' => now(),
        ]);
    }
}
