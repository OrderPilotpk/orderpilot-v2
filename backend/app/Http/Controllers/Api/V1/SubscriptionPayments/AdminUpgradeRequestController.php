<?php

namespace App\Http\Controllers\Api\V1\SubscriptionPayments;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\SubscriptionPlanVersion;
use App\Models\SubscriptionUpgradeRequest;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SuperAdmin side of upgrade requests. Deciding a request records the decision only: a plan change itself is always made with the
 * existing scheduled plan change (effective at the next renewal, priced and consented as usual), never from here.
 */
class AdminUpgradeRequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status', SubscriptionUpgradeRequest::PENDING);
        $rows = SubscriptionUpgradeRequest::query()->when(is_string($status) && $status !== 'all', fn ($q) => $q->where('status', $status))->latest()->limit(100)->get();
        $names = Business::withoutGlobalScopes()->whereIn('id', $rows->pluck('business_id'))->pluck('name', 'id');
        $versions = SubscriptionPlanVersion::query()->whereIn('id', $rows->pluck('requested_plan_version_id'))->get()->keyBy('id');

        return ApiResponse::success($rows->map(fn (SubscriptionUpgradeRequest $r) => [
            'id' => $r->id, 'business_id' => $r->business_id, 'business_name' => $names[$r->business_id] ?? null, 'feature' => $r->feature_key,
            'requested_plan_version_id' => $r->requested_plan_version_id, 'requested_plan_name' => $versions[$r->requested_plan_version_id]->name ?? null,
            'requested_price_minor' => $versions[$r->requested_plan_version_id]->price_minor ?? null,
            'status' => $r->status, 'note' => $r->note, 'resolution_note' => $r->resolution_note, 'created_at' => $r->created_at?->toIso8601String(),
        ])->values()->all());
    }

    public function resolve(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['decision' => 'required|in:handled,declined', 'note' => 'required|string|min:3|max:500']);
        $row = SubscriptionUpgradeRequest::query()->whereKey($id)->first();
        if ($row === null) {
            return ApiResponse::error('NOT_FOUND', 'Request not found.', 404);
        }
        if ($row->status !== SubscriptionUpgradeRequest::PENDING) {
            return ApiResponse::error('UPGRADE_REQUEST_CLOSED', 'This request is already closed.', 409);
        }
        $row->update(['status' => $data['decision'], 'resolution_note' => $data['note'], 'resolved_by' => $request->user()?->id, 'resolved_at' => now()]);

        return ApiResponse::success(['id' => $row->id, 'status' => $row->status]);
    }
}
