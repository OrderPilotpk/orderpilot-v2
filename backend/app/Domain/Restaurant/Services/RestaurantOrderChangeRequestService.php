<?php

namespace App\Domain\Restaurant\Services;

use App\Models\Business;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderChangeRequest;
use App\Models\RestaurantTableSession;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class RestaurantOrderChangeRequestService
{
    public function createOrReturnActive(RestaurantTableSession $session, RestaurantOrder $order, string $type, ?string $reason, ?string $note): RestaurantOrderChangeRequest
    {
        try {
            return DB::transaction(function () use ($session, $order, $type, $reason, $note) {
                Business::whereKey($session->business_id)->lockForUpdate()->firstOrFail();
                $session = RestaurantTableSession::withoutGlobalScopes()->where('business_id', $session->business_id)->whereKey($session->id)->lockForUpdate()->firstOrFail();
                if ($session->status !== 'active' || $session->active_slot !== 1) {
                    throw new \InvalidArgumentException('TABLE_SESSION_NOT_ACTIVE');
                } $order = RestaurantOrder::withoutGlobalScopes()->where('business_id', $session->business_id)->where('table_session_id', $session->id)->whereKey($order->id)->lockForUpdate()->firstOrFail();
                if (in_array($order->status, ['completed', 'cancelled'], true)) {
                    throw new \InvalidArgumentException('ORDER_NOT_ELIGIBLE');
                } $existing = RestaurantOrderChangeRequest::where('restaurant_order_id', $order->id)->where('active_slot', 1)->first();
                if ($existing) {
                    return $existing;
                }

return RestaurantOrderChangeRequest::create(['business_id' => $session->business_id, 'table_session_id' => $session->id, 'restaurant_order_id' => $order->id, 'type' => $type, 'status' => 'requested', 'active_slot' => 1, 'reason_code' => $reason, 'customer_note' => $note, 'requested_at' => now()]);
            });
        } catch (QueryException $e) {
            $existing = RestaurantOrderChangeRequest::where('restaurant_order_id', $order->id)->where('active_slot', 1)->first();
            if ($existing) {
                return $existing;
            } throw $e;
        }
    }

    public function activeForBusiness(Business $business)
    {
        return RestaurantOrderChangeRequest::withoutGlobalScopes()->where('business_id', $business->id)->whereIn('status', ['requested', 'acknowledged'])->with(['tableSession', 'order'])->orderBy('requested_at')->get();
    }

    public function acknowledge(RestaurantOrderChangeRequest $item, User $actor): RestaurantOrderChangeRequest
    {
        if ($item->status === 'requested') {
            $item->update(['status' => 'acknowledged', 'acknowledged_at' => now(), 'acknowledged_by' => $actor->id]);
        }

return $item->fresh();
    }

    public function reject(RestaurantOrderChangeRequest $item, User $actor, string $reason): RestaurantOrderChangeRequest
    {
        if (in_array($item->status, ['requested', 'acknowledged'], true)) {
            $item->update(['status' => 'rejected', 'active_slot' => null, 'rejected_at' => now(), 'rejected_by' => $actor->id, 'rejection_reason' => $reason]);
        }

return $item->fresh();
    }

    public function resolve(RestaurantOrderChangeRequest $item, User $actor, ?string $note): RestaurantOrderChangeRequest
    {
        if (in_array($item->status, ['requested', 'acknowledged'], true)) {
            $item->update(['status' => 'resolved', 'active_slot' => null, 'resolved_at' => now(), 'resolved_by' => $actor->id, 'resolution_note' => $note]);
        }

return $item->fresh();
    }
}
