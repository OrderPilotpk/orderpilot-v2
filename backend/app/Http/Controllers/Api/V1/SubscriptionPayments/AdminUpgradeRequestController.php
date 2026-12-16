<?php

namespace App\Http\Controllers\Api\V1\SubscriptionPayments;

use App\Domain\CommercialBilling\Subscriptions\Admin\SubscriptionAdminService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionException;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPlanVersion;
use App\Models\SubscriptionUpgradeRequest;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * SuperAdmin side of upgrade requests. Approving one schedules the EXISTING plan change (first renewal boundary after the notice period,
 * price difference confirmed, lock version checked); the request itself never changes a plan, a price or access. Declining only records why.
 */
class AdminUpgradeRequestController extends Controller
{
    public function __construct(private readonly SubscriptionAdminService $admin, private readonly SubscriptionStatusReader $reader) {}

    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status', SubscriptionUpgradeRequest::PENDING);
        $rows = SubscriptionUpgradeRequest::query()->when(is_string($status) && $status !== 'all', fn ($q) => $q->where('status', $status))->latest()->limit(100)->get();
        $businesses = Business::withoutGlobalScopes()->whereIn('id', $rows->pluck('business_id'))->get()->keyBy('id');
        $subs = BusinessSubscription::query()->whereIn('business_id', $rows->pluck('business_id'))->get()->keyBy('business_id');
        $versionIds = $rows->pluck('requested_plan_version_id')->merge($subs->pluck('plan_version_id'))->merge($subs->pluck('scheduled_plan_version_id'))->filter()->unique();
        $versions = SubscriptionPlanVersion::query()->whereIn('id', $versionIds)->get()->keyBy('id');
        $facts = fn (?SubscriptionPlanVersion $v) => $v ? ['version_id' => $v->id, 'name' => $v->name, 'price_minor' => (int) $v->price_minor, 'features' => array_values((array) $v->features)] : null;

        return ApiResponse::success($rows->map(function (SubscriptionUpgradeRequest $r) use ($businesses, $subs, $versions, $facts) {
            $b = $businesses[$r->business_id] ?? null;
            $s = $subs[$r->business_id] ?? null;
            $current = $s ? $versions[$s->plan_version_id] ?? null : null;
            $requested = $versions[$r->requested_plan_version_id] ?? null;

            return [
                'id' => $r->id, 'status' => $r->status, 'feature' => $r->feature_key, 'note' => $r->note, 'resolution_note' => $r->resolution_note,
                'created_at' => $r->created_at?->toIso8601String(), 'resolved_at' => $r->resolved_at?->toIso8601String(),
                'restaurant' => ['id' => $r->business_id, 'name' => $b?->name, 'slug' => $b?->slug, 'city' => $b?->metadata['city'] ?? null],
                'current_plan' => $facts($current), 'requested_plan' => $facts($requested),
                'price_delta_minor' => $current && $requested ? (int) $requested->price_minor - (int) $current->price_minor : null,
                // Scheduled activation: what was scheduled by approving this request, and whether the plan has already switched.
                'scheduled_effective_start' => $r->scheduled_effective_start?->toIso8601String(),
                'activated' => $r->status === SubscriptionUpgradeRequest::APPROVED && $s !== null && $s->plan_version_id === $r->requested_plan_version_id,
                'subscription_scheduled_for' => $s?->scheduled_plan_version_id === $r->requested_plan_version_id ? $s->scheduled_effective_period_start?->toIso8601String() : null,
            ];
        })->values()->all());
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['note' => 'required|string|min:3|max:500', 'effective_start' => 'nullable|date']);

        // One transaction on the locked request row: a second approval, a rejection or the owner's withdrawal waits for this one and then sees
        // it closed, so a request can never be 'declined' while its plan change is scheduled (or scheduled twice).
        return DB::transaction(function () use ($request, $id, $data): JsonResponse {
            $row = SubscriptionUpgradeRequest::query()->whereKey($id)->lockForUpdate()->first();
            if ($row === null) {
                return ApiResponse::error('NOT_FOUND', 'Request not found.', 404);
            }
            if ($row->status !== SubscriptionUpgradeRequest::PENDING) {
                return ApiResponse::error('UPGRADE_REQUEST_CLOSED', 'This request is already closed.', 409);
            }
            $subscription = $this->reader->subscriptionFor($row->business_id);
            if ($subscription === null) {
                return ApiResponse::error('UPGRADE_NOT_APPLICABLE', 'This restaurant has no monthly subscription to change.', 409);
            }

            try {
                // Policy (SUBSCRIPTION_ADMIN_API plan-change): a price change needs 30 days' notice unless the customer's consent is recorded. The
                // owner asked for this exact plan at the price shown, which is that consent; it is recorded as the consent reference. If the price
                // is no longer the one the owner accepted, the consent does not cover it and the owner must ask again.
                $target = SubscriptionPlanVersion::query()->find($row->requested_plan_version_id);
                if ($target === null || (int) $target->price_minor !== (int) $row->accepted_price_minor) {
                    return ApiResponse::error('UPGRADE_PRICE_CHANGED', 'The plan price is no longer the one the restaurant accepted. Reject this request; the owner can ask again at the new price.', 409);
                }
                $consent = 'upgrade-request:'.$row->id;
                $preview = $this->admin->planChangePreview($subscription, $row->requested_plan_version_id, null, true);
                $start = isset($data['effective_start']) ? CarbonImmutable::parse($data['effective_start'])->utc() : ($preview['suggested_effective_start'] ? CarbonImmutable::parse($preview['suggested_effective_start']) : null);
                if ($start === null) {
                    return ApiResponse::error('UPGRADE_NO_RENEWAL_BOUNDARY', 'There is no renewal boundary to start the new plan at yet. Try again once the subscription has a paid period.', 409);
                }
                $this->admin->schedulePlanChange(
                    (string) $row->business_id, $row->requested_plan_version_id, $start, (int) $preview['price_delta_minor'],
                    'Upgrade request: '.$data['note'], (string) $request->user()->id, (int) $subscription->lock_version, $consent, 'upgrade-request-'.$row->id,
                );
            } catch (SubscriptionException $e) {
                return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
            }
            $row->update(['status' => SubscriptionUpgradeRequest::APPROVED, 'resolution_note' => $data['note'], 'resolved_by' => $request->user()?->id, 'resolved_at' => now(), 'scheduled_effective_start' => $start]);

            return ApiResponse::success(['id' => $row->id, 'status' => $row->status, 'scheduled_effective_start' => $start->toIso8601String()]);
        });
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['note' => 'required|string|min:3|max:500']);

        return DB::transaction(function () use ($request, $id, $data): JsonResponse {
            $row = SubscriptionUpgradeRequest::query()->whereKey($id)->lockForUpdate()->first();
            if ($row === null) {
                return ApiResponse::error('NOT_FOUND', 'Request not found.', 404);
            }
            if ($row->status !== SubscriptionUpgradeRequest::PENDING) {
                return ApiResponse::error('UPGRADE_REQUEST_CLOSED', 'This request is already closed.', 409);
            }
            $row->update(['status' => SubscriptionUpgradeRequest::DECLINED, 'resolution_note' => $data['note'], 'resolved_by' => $request->user()?->id, 'resolved_at' => now()]);

            return ApiResponse::success(['id' => $row->id, 'status' => $row->status]);
        });
    }
}
