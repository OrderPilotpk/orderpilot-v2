<?php

namespace App\Domain\Restaurant\Services;

use App\Models\Business;
use App\Models\RestaurantTableServiceRequest;
use App\Models\RestaurantTableSession;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class RestaurantTableServiceRequestService
{
    public const TYPES = ['call_waiter', 'request_bill'];
    public const WAITER_REASONS = ['general_assistance', 'water_cutlery', 'payment_help', 'other'];

    public function createOrReturn(RestaurantTableSession $session, string $type, ?string $reason): RestaurantTableServiceRequest
    {
        try {
            return DB::transaction(function () use ($session, $type, $reason) {
                Business::whereKey($session->business_id)->lockForUpdate()->firstOrFail();
                $session = RestaurantTableSession::withoutGlobalScopes()->where('business_id', $session->business_id)->whereKey($session->id)->lockForUpdate()->firstOrFail();
                if ($session->status !== 'active' || $session->active_slot !== 1) {
                    throw new \InvalidArgumentException('TABLE_SESSION_NOT_ACTIVE');
                }
                $existing = RestaurantTableServiceRequest::where('table_session_id', $session->id)
                    ->where('type', $type)->where('active_slot', 1)->first();
                if ($existing) return $existing;
                return RestaurantTableServiceRequest::create([
                    'business_id' => $session->business_id, 'table_session_id' => $session->id,
                    'type' => $type, 'status' => 'requested', 'active_slot' => 1, 'reason' => $reason, 'requested_at' => now(),
                ]);
            });
        } catch (QueryException $e) {
            $existing = RestaurantTableServiceRequest::where('table_session_id', $session->id)->where('type', $type)->where('active_slot', 1)->first();
            if ($existing) return $existing;
            throw $e;
        }
    }

    public function activeForBusiness(Business $business)
    {
        return RestaurantTableServiceRequest::withoutGlobalScopes()->where('business_id', $business->id)
            ->whereIn('status', ['requested', 'acknowledged'])->with('tableSession')->orderBy('requested_at')->get();
    }

    public function acknowledge(RestaurantTableServiceRequest $request, User $actor): RestaurantTableServiceRequest
    {
        if ($request->status === 'requested') $request->update(['status' => 'acknowledged', 'acknowledged_at' => now(), 'acknowledged_by' => $actor->id]);
        return $request->fresh();
    }

    public function resolve(RestaurantTableServiceRequest $request, User $actor): RestaurantTableServiceRequest
    {
        if (in_array($request->status, ['requested', 'acknowledged'], true)) $request->update(['status' => 'resolved', 'active_slot' => null, 'resolved_at' => now(), 'resolved_by' => $actor->id]);
        return $request->fresh();
    }
}
