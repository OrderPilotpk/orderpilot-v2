<?php

namespace App\Domain\Restaurant\Services;

use App\Models\Business;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderChangeRequest;
use App\Models\RestaurantTableServiceRequest;
use App\Models\RestaurantTableSession;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class RestaurantTableSettlementService
{
    public function __construct(private readonly RestaurantOrderActionService $orderActions)
    {
    }

    public function billSummary(RestaurantTableSession $session): array
    {
        $orders = RestaurantOrder::withoutGlobalScopes()
            ->where('business_id', $session->business_id)
            ->where('table_session_id', $session->id)
            ->orderBy('placed_at')
            ->orderBy('created_at')
            ->get();

        return $this->summary($session, $orders, false);
    }

    public function settleAndClose(RestaurantTableSession $session, User $actor): array
    {
        return DB::transaction(function () use ($session, $actor) {
            $business = Business::whereKey($session->business_id)->lockForUpdate()->firstOrFail();
            $lockedSession = RestaurantTableSession::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->whereKey($session->id)
                ->lockForUpdate()
                ->firstOrFail();

            $orders = RestaurantOrder::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->where('table_session_id', $lockedSession->id)
                ->orderBy('placed_at')
                ->orderBy('created_at')
                ->lockForUpdate()
                ->get();

            if ($lockedSession->status === 'closed') {
                return $this->summary($lockedSession, $orders, true);
            }

            if ($lockedSession->status !== 'active' || $lockedSession->active_slot !== 1) {
                throw new InvalidArgumentException('TABLE_SESSION_NOT_ACTIVE: Table visit is not active.');
            }

            $summary = $this->summary($lockedSession, $orders, true);
            if (! $summary['canSettleAndClose']) {
                throw new InvalidArgumentException('TABLE_SETTLEMENT_BLOCKED: '.json_encode($summary['blockers']));
            }

            foreach ($orders->where('status', '!=', 'cancelled') as $order) {
                if ($order->payment_status === 'pending') {
                    $this->orderActions->settleCash($order, $actor);
                    $order->refresh();
                }

                if ($order->status === 'ready') {
                    $this->orderActions->complete($order, $actor);
                }
            }

            RestaurantTableServiceRequest::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->where('table_session_id', $lockedSession->id)
                ->whereIn('status', ['requested', 'acknowledged'])
                ->update([
                    'status' => 'resolved',
                    'active_slot' => null,
                    'resolved_at' => now(),
                    'resolved_by' => $actor->id,
                ]);

            $lockedSession->update([
                'status' => 'closed',
                'active_slot' => null,
                'settled_at' => now(),
                'settled_by' => $actor->id,
                'closed_at' => now(),
                'closed_by' => $actor->id,
                'last_activity_at' => now(),
            ]);

            return $this->billSummary($lockedSession->fresh());
        });
    }

    private function summary(RestaurantTableSession $session, Collection $orders, bool $checkRequests): array
    {
        $included = $orders->where('status', '!=', 'cancelled')->values();
        $blockers = [];

        foreach ($included as $order) {
            $blocker = $this->orderBlocker($order);
            if ($blocker) {
                $blockers[] = $blocker;
            }
        }

        if ($checkRequests && RestaurantOrderChangeRequest::withoutGlobalScopes()
            ->where('business_id', $session->business_id)
            ->where('table_session_id', $session->id)
            ->whereIn('status', ['requested', 'acknowledged'])
            ->exists()) {
            $blockers[] = ['code' => 'ACTIVE_ORDER_CHANGE_REQUEST'];
        }

        $tableTotal = (float) $included->sum('total');
        $amountPaid = (float) $included->where('payment_status', 'paid')->sum('total');

        return [
            'sessionId' => $session->id,
            'tableNumber' => $session->table_number,
            'status' => $session->status,
            'tableTotal' => $tableTotal,
            'amountPaid' => $amountPaid,
            'amountDue' => $tableTotal - $amountPaid,
            'canSettleAndClose' => empty($blockers) && $session->status === 'active' && $session->active_slot === 1,
            'blockers' => $blockers,
            'orders' => $included->map(fn (RestaurantOrder $order) => [
                'id' => $order->id,
                'orderNumber' => $order->order_number,
                'status' => $order->status,
                'total' => (float) $order->total,
                'paymentStatus' => $order->payment_status,
                'kitchenHandedOffAt' => $order->kitchen_handed_off_at?->toIso8601String(),
            ])->all(),
        ];
    }

    private function orderBlocker(RestaurantOrder $order): ?array
    {
        $base = ['orderId' => $order->id, 'orderNumber' => $order->order_number];

        if ($order->fulfillment_type !== 'dine_in' || ! in_array($order->payment_method, ['cod', 'cash'], true)) {
            return ['code' => 'UNSUPPORTED_PAYMENT_METHOD'] + $base;
        }

        if (! in_array($order->payment_status, ['pending', 'paid'], true)) {
            return ['code' => 'UNSUPPORTED_PAYMENT_STATUS'] + $base;
        }

        if ($order->status === 'completed') {
            return $order->payment_status === 'paid' ? null : ['code' => 'COMPLETED_ORDER_UNPAID'] + $base;
        }

        if (in_array($order->status, ['new', 'pending', 'confirmed', 'preparing'], true)) {
            return ['code' => 'ORDER_STILL_'.strtoupper($order->status)] + $base;
        }

        if ($order->status === 'ready' && ! $order->kitchen_handed_off_at) {
            return ['code' => 'READY_ORDER_NOT_HANDED_OFF'] + $base;
        }

        return $order->status === 'ready' ? null : ['code' => 'UNSUPPORTED_ORDER_STATUS'] + $base;
    }
}
