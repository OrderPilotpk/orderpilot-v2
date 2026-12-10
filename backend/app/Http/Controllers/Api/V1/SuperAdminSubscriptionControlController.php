<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Subscriptions\Admin\SubscriptionAdminReader;
use App\Domain\CommercialBilling\Subscriptions\Admin\SubscriptionAdminService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionException;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SuperAdmin subscription controls (Phase 4, docs/billing/SUBSCRIPTION_ADMIN_API.md). EnsureSuperAdmin (with 2FA) wraps the routes; every
 * mutation also sits behind EnsureSubscriptionServicingEnabled, reads never do. A mutation sends lock_version (optimistic check) and an
 * optional Idempotency-Key header (required for complimentary periods).
 */
class SuperAdminSubscriptionControlController extends Controller
{
    public function __construct(private readonly SubscriptionAdminService $admin, private readonly SubscriptionAdminReader $reader) {}

    public function show(string $business): JsonResponse
    {
        $model = Business::withoutGlobalScopes()->find($business);

        return $model === null ? $this->notFound() : ApiResponse::success($this->reader->detail($model));
    }

    public function assign(Request $request, string $business): JsonResponse
    {
        $data = $request->validate(['plan_version_id' => ['required', 'uuid'], 'reason' => ['required', 'string', 'min:3', 'max:500']]);

        return $this->command($request, $business, fn () => $this->admin->assign($business, $data['plan_version_id'], $data['reason'], $this->actor($request), $this->key($request)), 201);
    }

    public function cancel(Request $request, string $business): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', 'in:period_end,immediate'], 'reason' => ['required', 'string', 'min:3', 'max:500'], 'lock_version' => ['required', 'integer', 'min:0'],
            'confirm_immediate' => ['nullable', 'boolean'],
        ]);
        if ($data['mode'] === 'immediate' && ! ($data['confirm_immediate'] ?? false)) {
            return ApiResponse::error('IMMEDIATE_CANCELLATION_NOT_CONFIRMED', 'An immediate cancellation ends coverage now and cannot be undone. Send confirm_immediate: true to confirm it.', 422);
        }

        return $this->command($request, $business, fn () => $this->admin->cancel($business, $data['mode'], $data['reason'], $this->actor($request), (int) $data['lock_version'], $this->key($request)));
    }

    public function uncancel(Request $request, string $business): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500'], 'lock_version' => ['required', 'integer', 'min:0']]);

        return $this->command($request, $business, fn () => $this->admin->uncancel($business, $data['reason'], $this->actor($request), (int) $data['lock_version'], $this->key($request)));
    }

    public function complimentary(Request $request, string $business): JsonResponse
    {
        $data = $request->validate(['months' => ['required', 'integer', 'min:1', 'max:12'], 'reason' => ['required', 'string', 'min:3', 'max:500'], 'lock_version' => ['required', 'integer', 'min:0']]);
        $key = $this->key($request);
        if ($key === null) {
            return ApiResponse::error('IDEMPOTENCY_KEY_REQUIRED', 'A complimentary period needs an Idempotency-Key header so a retry can never grant it twice.', 422);
        }

        return $this->command($request, $business, fn () => $this->admin->grantComplimentary($business, (int) $data['months'], $data['reason'], $this->actor($request), (int) $data['lock_version'], $key), 201);
    }

    public function planChangePreview(Request $request, string $business): JsonResponse
    {
        $data = $request->validate(['plan_version_id' => ['required', 'uuid'], 'customer_consent' => ['nullable', 'boolean']]);
        $subscription = $this->currentSubscription($business);
        if ($subscription instanceof JsonResponse) {
            return $subscription;
        }
        try {
            return ApiResponse::success($this->admin->planChangePreview($subscription, $data['plan_version_id'], null, (bool) ($data['customer_consent'] ?? false)));
        } catch (SubscriptionException $e) {
            return $this->refuse($e);
        }
    }

    public function schedulePlanChange(Request $request, string $business): JsonResponse
    {
        $data = $request->validate([
            'plan_version_id' => ['required', 'uuid'], 'effective_start' => ['required', 'date'], 'reason' => ['required', 'string', 'min:3', 'max:500'],
            'lock_version' => ['required', 'integer', 'min:0'], 'confirm_price_delta_minor' => ['required', 'integer'],
            'consent_reference' => ['nullable', 'string', 'max:160'],
        ]);

        return $this->command($request, $business, fn () => $this->admin->schedulePlanChange(
            $business, $data['plan_version_id'], CarbonImmutable::parse($data['effective_start'])->utc(), (int) $data['confirm_price_delta_minor'], $data['reason'],
            $this->actor($request), (int) $data['lock_version'], $data['consent_reference'] ?? null, $this->key($request),
        ), 201);
    }

    public function cancelPlanChange(Request $request, string $business): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500'], 'lock_version' => ['required', 'integer', 'min:0']]);

        return $this->command($request, $business, fn () => $this->admin->cancelPlanChange($business, $data['reason'], $this->actor($request), (int) $data['lock_version'], $this->key($request)));
    }

    /**
     * Runs one command and answers with the refreshed detail. A replay (same Idempotency-Key and request) answers 200 with `replayed: true`.
     *
     * @param callable(): array{replayed: bool, subscription_id: string, extra: array<string, mixed>} $run
     */
    private function command(Request $request, string $business, callable $run, int $createdStatus = 200): JsonResponse
    {
        $model = Business::withoutGlobalScopes()->find($business);
        if ($model === null) {
            return $this->notFound();
        }
        try {
            $outcome = $run();
        } catch (SubscriptionException $e) {
            return $this->refuse($e);
        }

        return ApiResponse::success(['result' => $outcome['extra'], 'replayed' => $outcome['replayed'], 'detail' => $this->reader->detail($model->fresh())], [], $outcome['replayed'] ? 200 : $createdStatus);
    }

    private function currentSubscription(string $business): BusinessSubscription|JsonResponse
    {
        $subscription = BusinessSubscription::query()->where('business_id', $business)->where('current_guard', BusinessSubscription::GUARD_CURRENT)->first();

        return $subscription ?? ApiResponse::error('SUBSCRIPTION_NOT_FOUND', 'This restaurant has no current subscription.', 404);
    }

    private function refuse(SubscriptionException $e): JsonResponse
    {
        return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
    }

    private function notFound(): JsonResponse
    {
        return ApiResponse::error('BUSINESS_NOT_FOUND', 'Restaurant not found.', 404);
    }

    private function actor(Request $request): string
    {
        return (string) $request->user()->id;
    }

    private function key(Request $request): ?string
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));

        return $key === '' ? null : $key;
    }
}
