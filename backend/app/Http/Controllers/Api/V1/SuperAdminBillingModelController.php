<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionException;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader;
use App\Domain\CommercialBilling\Transitions\ModelTransitionReadinessService;
use App\Domain\CommercialBilling\Transitions\ModelTransitionService;
use App\Domain\CommercialBilling\Transitions\PendingTransitionGuard;
use App\Domain\CommercialBilling\Transitions\TransitionException;
use App\Domain\CommercialBilling\Transitions\TransitionPresenter;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessCommercialModelTransition as Transition;
use App\Models\SubscriptionPlanVersion;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * SuperAdmin billing-model transitions (PAYG <-> monthly). EnsureSuperAdmin (+ 2FA) guards the route group. Reads always work; every
 * mutation needs `commercial_billing.monthly.transitions_enabled`, except cancelling a pending transition (always allowed).
 * See docs/billing/BILLING_MODEL_TRANSITIONS_API.md.
 */
class SuperAdminBillingModelController extends Controller
{
    private const MODELS = [BusinessCommercialModel::MODEL_PAYG, BusinessCommercialModel::MODEL_MONTHLY];

    public function __construct(
        private readonly ModelTransitionService $transitions,
        private readonly ModelTransitionReadinessService $readiness,
        private readonly BillingModeService $modes,
        private readonly SubscriptionStatusReader $reader,
    ) {}

    public function readiness(Request $request, string $business): JsonResponse
    {
        $data = $request->validate([
            'to' => ['required', Rule::in(self::MODELS)], 'when' => ['nullable', 'date'], 'plan_version_id' => ['nullable', 'uuid'], 'transition_id' => ['nullable', 'uuid'],
        ]);
        $model = Business::withoutGlobalScopes()->find($business);
        if ($model === null) {
            return $this->notFound();
        }
        try {
            $when = isset($data['when']) ? CarbonImmutable::parse($data['when']) : null;
            $result = $this->readiness->preview($model, $data['to'], $when, $data['transition_id'] ?? null, $data['plan_version_id'] ?? null);
        } catch (TransitionException $e) {
            return $this->fail($e);
        }

        return ApiResponse::success($result + ['transitions_enabled' => $this->transitions->enabled()]);
    }

    public function history(string $business): JsonResponse
    {
        $model = Business::withoutGlobalScopes()->find($business);
        if ($model === null) {
            return $this->notFound();
        }
        $pending = PendingTransitionGuard::pendingFor($business);
        $subscription = $this->reader->subscriptionFor($business);
        $status = $subscription ? $this->reader->statusOf($subscription) : null;

        return ApiResponse::success([
            'business_id' => $business,
            'current_model' => $this->modes->modelOrNull($business),
            'transitions_enabled' => $this->transitions->enabled(),
            'history' => BusinessCommercialModel::query()->where('business_id', $business)->orderByDesc('sequence')->limit(50)->get()->map(fn ($r) => TransitionPresenter::history($r))->all(),
            'transitions' => Transition::query()->where('business_id', $business)->orderByDesc('created_at')->limit(30)->get()->map(fn (Transition $t) => TransitionPresenter::transition($t))->all(),
            'pending' => $pending ? TransitionPresenter::transition($pending, $this->transitions->recoveryPlan($pending)) : null,
            'subscription' => $subscription ? ['id' => (string) $subscription->id, 'plan_version_id' => (string) $subscription->plan_version_id, 'status' => $status?->toArray(), 'closed' => $subscription->current_guard === null] : null,
            'paid_boundary' => $this->readiness->paidBoundary($business)?->toIso8601String(),
            'plan_versions' => SubscriptionPlanVersion::query()->where('status', SubscriptionPlanVersion::STATUS_PUBLISHED)->orderBy('name')->get(['id', 'name', 'version', 'price_minor', 'currency'])
                ->map(fn ($v) => ['id' => (string) $v->id, 'name' => $v->name, 'version' => (int) $v->version, 'price_minor' => (int) $v->price_minor, 'currency' => $v->currency])->all(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(array_merge(Transition::PENDING, Transition::TERMINAL, ['pending']))], 'business_id' => ['nullable', 'uuid'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $paginator = Transition::query()
            ->when($data['status'] ?? null, fn ($q, $v) => $v === 'pending' ? $q->whereIn('status', Transition::PENDING) : $q->where('status', $v))
            ->when($data['business_id'] ?? null, fn ($q, $v) => $q->where('business_id', $v))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 25));

        return ApiResponse::success(collect($paginator->items())->map(fn (Transition $t) => TransitionPresenter::transition($t))->all(),
            ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()]);
    }

    public function switch(Request $request, string $business): JsonResponse
    {
        $data = $request->validate([
            'to' => ['required', Rule::in(self::MODELS)], 'reason' => ['required', 'string', 'min:5', 'max:500'], 'idempotency_key' => ['nullable', 'string', 'max:191'],
            'plan_version_id' => ['nullable', 'uuid'], 'pricing_choice' => ['nullable', Rule::in([BillingModeService::PRICING_PAYG_TERMS, BillingModeService::PRICING_KEEP_CURRENT])],
            'cancel_pending_transition_id' => ['nullable', 'uuid'],
        ]);
        if (Business::withoutGlobalScopes()->find($business) === null) {
            return $this->notFound();
        }
        try {
            $result = $this->transitions->switchNow($business, $data['to'], (string) $request->user()->id, $data['reason'], $this->key($request, $data), $data['plan_version_id'] ?? null, $data['pricing_choice'] ?? null, $data['cancel_pending_transition_id'] ?? null);
        } catch (TransitionException|SubscriptionException|CommercialAccountingException $e) {
            return $this->fail($e);
        }

        return ApiResponse::success(TransitionPresenter::transition($result['transition']), ['replayed' => $result['replayed']], $result['replayed'] ? 200 : 201);
    }

    public function schedule(Request $request, string $business): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'], 'idempotency_key' => ['nullable', 'string', 'max:191'],
            'pricing_choice' => ['required', Rule::in([BillingModeService::PRICING_PAYG_TERMS, BillingModeService::PRICING_KEEP_CURRENT])],
        ]);
        if (Business::withoutGlobalScopes()->find($business) === null) {
            return $this->notFound();
        }
        try {
            $result = $this->transitions->schedule($business, (string) $request->user()->id, $data['reason'], $this->key($request, $data), $data['pricing_choice']);
        } catch (TransitionException|SubscriptionException|CommercialAccountingException $e) {
            return $this->fail($e);
        }

        return ApiResponse::success(TransitionPresenter::transition($result['transition']), ['replayed' => $result['replayed']], $result['replayed'] ? 200 : 201);
    }

    public function cancel(Request $request, string $transition): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500'], 'lock_version' => ['nullable', 'integer', 'min:0']]);
        try {
            $row = $this->transitions->cancel($transition, (string) $request->user()->id, $data['reason'], isset($data['lock_version']) ? (int) $data['lock_version'] : null);
        } catch (TransitionException|SubscriptionException $e) {
            return $this->fail($e);
        }

        return ApiResponse::success(TransitionPresenter::transition($row));
    }

    public function reschedule(Request $request, string $transition): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'], 'idempotency_key' => ['nullable', 'string', 'max:191'], 'lock_version' => ['nullable', 'integer', 'min:0'],
            'pricing_choice' => ['nullable', Rule::in([BillingModeService::PRICING_PAYG_TERMS, BillingModeService::PRICING_KEEP_CURRENT])],
        ]);
        try {
            $result = $this->transitions->reschedule($transition, (string) $request->user()->id, $data['reason'], $this->key($request, $data), $data['pricing_choice'] ?? null, isset($data['lock_version']) ? (int) $data['lock_version'] : null);
        } catch (TransitionException|SubscriptionException $e) {
            return $this->fail($e);
        }

        return ApiResponse::success(TransitionPresenter::transition($result['transition']), ['replayed' => $result['replayed']], $result['replayed'] ? 200 : 201);
    }

    public function retry(Request $request, string $transition): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500'], 'lock_version' => ['nullable', 'integer', 'min:0']]);
        try {
            $row = $this->transitions->retry($transition, (string) $request->user()->id, $data['reason'] ?? null, isset($data['lock_version']) ? (int) $data['lock_version'] : null);
        } catch (TransitionException|SubscriptionException|CommercialAccountingException $e) {
            return $this->fail($e);
        }
        if (in_array($row->status, [Transition::STATUS_BLOCKED, Transition::STATUS_FAILED], true)) {
            return ApiResponse::error('COMMERCIAL_MODEL_TRANSITION_STILL_BLOCKED', 'The transition still cannot run. The blockers are listed; nothing was changed.', 409, [
                'transition' => TransitionPresenter::transition($row, $this->transitions->recoveryPlan($row)), 'blockers' => $row->blocked_reasons,
            ]);
        }

        return ApiResponse::success(TransitionPresenter::transition($row));
    }

    /** @param array<string, mixed> $data */
    private function key(Request $request, array $data): string
    {
        return (string) ($data['idempotency_key'] ?? $request->header('Idempotency-Key') ?? '');
    }

    private function notFound(): JsonResponse
    {
        return ApiResponse::error('BUSINESS_NOT_FOUND', 'Restaurant not found.', 404);
    }

    private function fail(\Throwable $e): JsonResponse
    {
        if ($e instanceof TransitionException || $e instanceof SubscriptionException) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }
        // CommercialAccountingException messages are "CODE: text".
        [$code, $text] = array_pad(explode(': ', $e->getMessage(), 2), 2, null);

        return ApiResponse::error($text !== null && preg_match('/^[A-Z_]+$/', $code) ? $code : 'COMMERCIAL_MODEL_SWITCH_REFUSED', $text ?? $e->getMessage(), 409);
    }
}
