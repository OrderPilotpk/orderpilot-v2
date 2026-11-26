<?php

namespace App\Domain\Restaurant\Services;

use App\Domain\Restaurant\Exceptions\TableSettlementBlockedException;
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

        return $this->summary($session, $orders, $this->activeChangeRequests($session->business_id, [$session->id]));
    }

    /**
     * The open (active) table sessions of a business with their bill state, for the staff dashboard. Built from the same
     * summary() as the bill, with a fixed number of queries however many tables are open.
     *
     * @return array<int, array<string, mixed>>
     */
    public function openSessions(Business $business): array
    {
        $sessions = RestaurantTableSession::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('status', 'active')
            ->where('active_slot', 1)
            ->get()
            ->sort(fn (RestaurantTableSession $a, RestaurantTableSession $b) => strnatcasecmp((string) $a->table_number, (string) $b->table_number))
            ->values();

        if ($sessions->isEmpty()) {
            return [];
        }

        $ids = $sessions->pluck('id')->all();
        $orders = RestaurantOrder::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->whereIn('table_session_id', $ids)
            ->orderBy('placed_at')
            ->orderBy('created_at')
            ->get()
            ->groupBy('table_session_id');
        $changeRequests = $this->activeChangeRequests($business->id, $ids)->groupBy('table_session_id');
        $serviceRequests = RestaurantTableServiceRequest::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->whereIn('table_session_id', $ids)
            ->whereIn('status', ['requested', 'acknowledged'])
            ->get()
            ->groupBy('table_session_id');

        return $sessions->map(function (RestaurantTableSession $session) use ($orders, $changeRequests, $serviceRequests) {
            $summary = $this->summary(
                $session,
                $orders->get($session->id, collect()),
                $changeRequests->get($session->id, collect())
            );
            $open = $serviceRequests->get($session->id, collect());

            return [
                'id' => $session->id,
                'tableNumber' => $session->table_number,
                'status' => $session->status,
                'openedAt' => $session->opened_at?->toIso8601String(),
                'lastActivityAt' => $session->last_activity_at?->toIso8601String(),
                'orderCount' => count($summary['orders']),
                'tableTotal' => $summary['tableTotal'],
                'amountPaid' => $summary['amountPaid'],
                'amountDue' => $summary['amountDue'],
                'canSettleAndClose' => $summary['canSettleAndClose'],
                'blockers' => $summary['blockers'],
                'pendingRequests' => [
                    'callWaiter' => $open->contains('type', 'call_waiter'),
                    'requestBill' => $open->contains('type', 'request_bill'),
                ],
            ];
        })->all();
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
                return $this->summary($lockedSession, $orders, collect());
            }

            if ($lockedSession->status !== 'active' || $lockedSession->active_slot !== 1) {
                throw new InvalidArgumentException('TABLE_SESSION_NOT_ACTIVE: Table visit is not active.');
            }

            $summary = $this->summary($lockedSession, $orders, $this->activeChangeRequests($business->id, [$lockedSession->id]));
            if (! $summary['canSettleAndClose']) {
                throw TableSettlementBlockedException::forTable((string) $lockedSession->table_number, $summary['blockers']);
            }

            // Guests pay at the end of the visit: every billable order still pending is marked paid here (including orders
            // already served, i.e. completed while their cash was pending) and the ones waiting at the pass (ready) are completed.
            foreach ($orders->where('status', '!=', 'cancelled') as $order) {
                if ($order->payment_status === 'pending') {
                    $this->orderActions->settleCash($order, $actor);
                    $order->refresh();
                }

                if ($order->status === 'ready') {
                    $this->orderActions->complete($order, $actor);
                }
            }

            // A change or cancel request left open on an order that was cancelled has nothing left to change: it does not block
            // the close (see summary()) and is resolved with it so it does not linger on the dashboard.
            $cancelledIds = $orders->where('status', 'cancelled')->pluck('id')->all();
            if ($cancelledIds !== []) {
                RestaurantOrderChangeRequest::withoutGlobalScopes()
                    ->where('business_id', $business->id)
                    ->where('table_session_id', $lockedSession->id)
                    ->whereIn('restaurant_order_id', $cancelledIds)
                    ->whereIn('status', ['requested', 'acknowledged'])
                    ->update([
                        'status' => 'resolved',
                        'active_slot' => null,
                        'resolved_at' => now(),
                        'resolved_by' => $actor->id,
                        'resolution_note' => 'Order was cancelled before the table was closed.',
                    ]);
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

    /** Open (requested or acknowledged) order change requests of the given sessions of one business. */
    private function activeChangeRequests(string $businessId, array $sessionIds): Collection
    {
        return RestaurantOrderChangeRequest::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->whereIn('table_session_id', $sessionIds)
            ->whereIn('status', ['requested', 'acknowledged'])
            ->get();
    }

    /**
     * @param Collection $orders          every order of the session (cancelled ones are left out of the bill)
     * @param Collection $changeRequests  the session's open order change requests
     */
    private function summary(RestaurantTableSession $session, Collection $orders, Collection $changeRequests): array
    {
        $included = $orders->where('status', '!=', 'cancelled')->values();
        $blockers = [];

        foreach ($included as $order) {
            $blocker = $this->orderBlocker($order);
            if ($blocker) {
                $blockers[] = $blocker;
            }
        }

        // A pending change request blocks the close while its order is billable. One left on a cancelled order is moot.
        $cancelledIds = $orders->where('status', 'cancelled')->pluck('id')->all();
        $ordersById = $included->keyBy('id');
        foreach ($changeRequests as $changeRequest) {
            if (in_array($changeRequest->restaurant_order_id, $cancelledIds, true)) {
                continue;
            }
            $order = $ordersById->get($changeRequest->restaurant_order_id);
            $blockers[] = ['code' => 'ACTIVE_ORDER_CHANGE_REQUEST']
                + ($order ? ['orderId' => $order->id, 'orderNumber' => $order->order_number] : []);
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

        // Completed means served: a served order whose cash is still pending is settled together with the table.
        if ($order->status === 'completed') {
            return null;
        }

        if (in_array($order->status, ['new', 'pending', 'confirmed', 'preparing'], true)) {
            return ['code' => 'ORDER_STILL_'.strtoupper($order->status)] + $base;
        }

        return $order->status === 'ready' ? null : ['code' => 'UNSUPPORTED_ORDER_STATUS'] + $base;
    }
}
