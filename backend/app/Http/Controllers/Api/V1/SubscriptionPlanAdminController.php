<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Plans\PlanException;
use App\Domain\CommercialBilling\Plans\PlanPresenter;
use App\Domain\CommercialBilling\Plans\SubscriptionPlanService;
use App\Http\Controllers\Controller;
use App\Models\SubscriptionPlan;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** SuperAdmin Plan Builder API (docs/billing/PLAN_BUILDER_API.md). Plans only: no subscriptions, payments or invoices. */
class SubscriptionPlanAdminController extends Controller
{
    public function __construct(private readonly SubscriptionPlanService $plans) {}

    public function catalog(): JsonResponse
    {
        return ApiResponse::success(PlanPresenter::catalog());
    }

    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $query = SubscriptionPlan::query()->orderBy('display_order')->orderBy('slug');
        if (in_array($status, [SubscriptionPlan::STATUS_DRAFT, SubscriptionPlan::STATUS_PUBLISHED, SubscriptionPlan::STATUS_ARCHIVED], true)) {
            $query->where('status', $status);
        }

        return ApiResponse::success($query->get()->map(fn (SubscriptionPlan $p) => PlanPresenter::plan($p))->values()->all());
    }

    public function show(string $plan): JsonResponse
    {
        $model = SubscriptionPlan::query()->find($plan);

        return $model ? ApiResponse::success(PlanPresenter::plan($model, true)) : ApiResponse::error('PLAN_NOT_FOUND', 'Plan not found.', 404);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'slug' => 'required|string|max:80', 'internal_name' => 'required|string|max:120', 'visibility' => 'nullable|in:public,private',
            'display_order' => 'nullable|integer|min:0|max:100000', 'draft' => 'nullable|array',
            'draft.name' => 'nullable|string|max:120', 'draft.description' => 'nullable|string|max:2000', 'draft.price_minor' => 'nullable|integer|min:0|max:100000000000',
            'draft.features' => 'nullable|array', 'draft.limits' => 'nullable|array', 'draft.change_reason' => 'nullable|string|max:500',
        ]);

        return $this->run(fn () => ApiResponse::success(PlanPresenter::plan($this->plans->create($data, (string) $request->user()?->id), true), [], 201));
    }

    public function saveDraft(Request $request, string $plan): JsonResponse
    {
        $data = $request->validate([
            'name' => 'nullable|string|max:120', 'description' => 'nullable|string|max:2000', 'price_minor' => 'nullable|integer|min:0|max:100000000000',
            'features' => 'nullable|array', 'limits' => 'nullable|array', 'change_reason' => 'nullable|string|max:500',
        ]);

        return $this->run(function () use ($plan, $data, $request) {
            $this->plans->saveDraft($plan, $data, (string) $request->user()?->id);

            return ApiResponse::success(PlanPresenter::plan(SubscriptionPlan::query()->findOrFail($plan), true));
        });
    }

    public function update(Request $request, string $plan): JsonResponse
    {
        $data = $request->validate([
            'internal_name' => 'sometimes|string|max:120', 'visibility' => 'sometimes|in:public,private',
            'display_order' => 'sometimes|integer|min:0|max:100000', 'is_recommended' => 'sometimes|boolean', 'reason' => 'required|string|min:3|max:500',
        ]);

        return $this->run(fn () => ApiResponse::success(PlanPresenter::plan($this->plans->updatePresentation($plan, $data, $data['reason'], (string) $request->user()?->id), true)));
    }

    public function publish(Request $request, string $plan): JsonResponse
    {
        $data = $request->validate(['version_id' => 'required|uuid', 'reason' => 'required|string|min:3|max:500']);

        return $this->run(fn () => ApiResponse::success(PlanPresenter::plan($this->plans->publish($plan, $data['version_id'], $data['reason'], (string) $request->user()?->id), true)));
    }

    public function archive(Request $request, string $plan): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:3|max:500']);

        return $this->run(fn () => ApiResponse::success(PlanPresenter::plan($this->plans->archive($plan, $data['reason'], (string) $request->user()?->id), true)));
    }

    public function restore(Request $request, string $plan): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:3|max:500']);

        return $this->run(fn () => ApiResponse::success(PlanPresenter::plan($this->plans->restore($plan, $data['reason'], (string) $request->user()?->id), true)));
    }

    public function destroy(Request $request, string $plan): JsonResponse
    {
        return $this->run(function () use ($plan, $request) {
            $this->plans->delete($plan, (string) $request->user()?->id);

            return ApiResponse::success(['deleted' => true]);
        });
    }

    private function run(Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (PlanException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }
    }
}
