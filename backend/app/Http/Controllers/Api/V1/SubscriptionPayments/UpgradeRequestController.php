<?php

namespace App\Http\Controllers\Api\V1\SubscriptionPayments;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader;
use App\Domain\CommercialBilling\Subscriptions\Upgrades\UpgradeRecommendations;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\SubscriptionUpgradeRequest;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The restaurant side of "this feature is locked, what unlocks it": the published plans that include the feature (read: owner and
 * manager) and the owner's request to move to one of them. A request changes no money and no access; a SuperAdmin decides and an
 * approved move is made with the existing scheduled plan change (effective at renewal, priced and consented as usual).
 */
class UpgradeRequestController extends Controller
{
    public function __construct(
        private readonly UpgradeRecommendations $recommendations,
        private readonly SubscriptionStatusReader $reader,
        private readonly BillingModeService $modes,
    ) {}

    public function recommendations(Request $request): JsonResponse
    {
        $data = $request->validate(['feature' => 'required|string|max:64']);
        $business = $this->business();
        $current = $this->currentVersionId($business);
        $pending = SubscriptionUpgradeRequest::query()->where('business_id', $business->id)->where('feature_key', $data['feature'])->where('status', SubscriptionUpgradeRequest::PENDING)->first();

        return ApiResponse::success([
            'feature' => $data['feature'],
            'label' => FeatureCatalog::FEATURES[$data['feature']]['name'] ?? null,
            'description' => FeatureCatalog::FEATURES[$data['feature']]['description'] ?? null,
            'plans' => $this->recommendations->forFeature($data['feature'], $current),
            'pending_request' => $pending ? $this->shape($pending) : null,
        ]);
    }

    public function index(): JsonResponse
    {
        $rows = SubscriptionUpgradeRequest::query()->where('business_id', $this->business()->id)->latest()->limit(50)->get();

        return ApiResponse::success($rows->map(fn ($r) => $this->shape($r))->values()->all());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['feature' => 'required|string|max:64', 'plan_version_id' => 'required|uuid', 'note' => 'nullable|string|max:500']);
        if (! config('commercial_billing.subscription.upgrade_requests_enabled', false)) {
            return ApiResponse::error('UPGRADE_REQUESTS_RETIRED', 'Plan changes no longer need approval. Choose the plan on the Billing page.', 410);
        }
        $business = $this->business();
        if (! $this->modes->isMonthly((string) $business->id) || $this->reader->subscriptionFor($business) === null) {
            return ApiResponse::error('UPGRADE_NOT_APPLICABLE', 'Only a restaurant on a monthly subscription can ask for a plan change.', 409);
        }
        if ($this->reader->subscriptionFor($business)?->scheduled_plan_version_id !== null) {
            return ApiResponse::error('PLAN_CHANGE_ALREADY_SCHEDULED', 'A plan change is already scheduled for this restaurant.', 409);
        }
        $plan = collect($this->recommendations->forFeature($data['feature'], $this->currentVersionId($business)))->firstWhere('plan_version_id', $data['plan_version_id']);
        if ($plan === null || $plan['is_current']) {
            return ApiResponse::error('UPGRADE_PLAN_NOT_AVAILABLE', 'That plan is no longer published or does not include this feature. Please pick one from the list again.', 422);
        }

        // Check-then-create under the business row lock (the same first lock every subscription command takes), so two simultaneous asks
        // from the same restaurant make exactly one pending request instead of two.
        return DB::transaction(function () use ($business, $data, $plan, $request): JsonResponse {
            Business::withoutGlobalScopes()->whereKey($business->id)->lockForUpdate()->first();
            $existing = SubscriptionUpgradeRequest::query()->where('business_id', $business->id)->where('feature_key', $data['feature'])->where('status', SubscriptionUpgradeRequest::PENDING)->first();
            if ($existing !== null) {
                return ApiResponse::success($this->shape($existing), ['replayed' => true]);
            }
            $row = SubscriptionUpgradeRequest::query()->create([
                'business_id' => $business->id, 'feature_key' => $data['feature'], 'requested_plan_id' => $plan['plan_id'], 'requested_plan_version_id' => $plan['plan_version_id'], 'accepted_price_minor' => (int) $plan['price']['amount_minor'],
                'status' => SubscriptionUpgradeRequest::PENDING, 'note' => $data['note'] ?? null, 'requested_by' => $request->user()?->id,
            ]);

            return ApiResponse::success($this->shape($row), [], 201);
        });
    }

    public function withdraw(string $id): JsonResponse
    {
        $businessId = $this->business()->id;

        // The decision is made on the locked row, so a withdrawal can never overwrite an approval or a rejection that won the race.
        return DB::transaction(function () use ($businessId, $id): JsonResponse {
            $row = SubscriptionUpgradeRequest::query()->where('business_id', $businessId)->whereKey($id)->lockForUpdate()->first();
            if ($row === null) {
                return ApiResponse::error('NOT_FOUND', 'Request not found.', 404);
            }
            if ($row->status === SubscriptionUpgradeRequest::PENDING) {
                $row->update(['status' => SubscriptionUpgradeRequest::WITHDRAWN, 'resolved_at' => now()]);
            }

            return ApiResponse::success($this->shape($row->fresh()));
        });
    }

    /** @return array<string, mixed> */
    private function shape(SubscriptionUpgradeRequest $r): array
    {
        return ['id' => $r->id, 'feature' => $r->feature_key, 'plan_version_id' => $r->requested_plan_version_id, 'status' => $r->status, 'note' => $r->note,
            'resolution_note' => $r->resolution_note, 'created_at' => $r->created_at?->toIso8601String(), 'resolved_at' => $r->resolved_at?->toIso8601String()];
    }

    private function currentVersionId(Business $business): ?string
    {
        $subscription = $this->modes->isMonthly((string) $business->id) ? $this->reader->subscriptionFor($business) : null;

        return $subscription ? $this->reader->statusOf($subscription)->entitledVersionId : null;
    }

    private function business(): Business
    {
        $business = CurrentBusinessResolver::get();
        abort_unless($business, 400, 'Tenant context required.');

        return $business;
    }
}
