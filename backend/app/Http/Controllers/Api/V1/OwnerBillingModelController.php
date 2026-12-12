<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionException;
use App\Domain\CommercialBilling\Transitions\ModelTransitionReadinessService;
use App\Domain\CommercialBilling\Transitions\ModelTransitionService;
use App\Domain\CommercialBilling\Transitions\PendingTransitionGuard;
use App\Domain\CommercialBilling\Transitions\TransitionException;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessCommercialModelTransition as Transition;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The restaurant owner's request to leave the monthly subscription for pay-as-you-go at the end of the period already paid. A thin
 * door onto ModelTransitionService (same readiness, rollout control, locks, idempotency and audit as the SuperAdmin path). Only the
 * owner of the CURRENT restaurant can schedule or withdraw; owner and manager can read. Nothing here moves money, switches the model
 * early, or touches the wallet, orders or history. PAYG to monthly is not offered to owners here.
 */
class OwnerBillingModelController extends Controller
{
    public function __construct(private readonly ModelTransitionService $transitions, private readonly ModelTransitionReadinessService $readiness) {}

    public function show(): JsonResponse
    {
        $business = $this->business();
        $id = (string) $business->id;
        $pending = PendingTransitionGuard::pendingFor($id);
        $model = app(BillingModeService::class)->modelOrNull($id);
        $offered = $model === BusinessCommercialModel::MODEL_MONTHLY;
        $boundary = $offered ? $this->readiness->paidBoundary($id) : null;
        $check = null;
        if ($offered && $pending === null) {
            $when = $boundary !== null && $boundary->greaterThan(CarbonImmutable::now()) ? $boundary : CarbonImmutable::now()->addSecond();
            $check = $this->readiness->preview($business, BusinessCommercialModel::MODEL_PAYG, $when);
        }

        return ApiResponse::success([
            'current_model' => $model,
            'enabled' => $this->transitions->enabled() && $offered,
            'to_model' => BusinessCommercialModel::MODEL_PAYG,
            // The PAYG terms the owner is shown; the schedule call must carry them back, so the consent is bound to exactly these terms.
            'payg_terms_version' => app(\App\Domain\CommercialBilling\Onboarding\PublicPaygOffer::class)->fingerprint(),
            'effective_at' => $pending?->effective_at?->toIso8601String() ?? $boundary?->toIso8601String(),
            'readiness' => $check === null ? null : [
                'eligible' => $check['eligible'],
                'blockers' => array_map(fn (array $b) => ['code' => $b['code'], 'message' => $b['message']], $check['blockers']),
                'advisories' => array_map(fn (array $b) => ['code' => $b['code'], 'message' => $b['message']], $check['advisories']),
            ],
            'pending' => $pending === null ? null : $this->present($pending),
        ]);
    }

    public function schedule(Request $request): JsonResponse
    {
        $data = $request->validate(['consent' => ['required', 'accepted'], 'payg_terms_version' => ['required', 'string', 'max:64'], 'idempotency_key' => ['nullable', 'string', 'max:191']]);
        if (! hash_equals(app(\App\Domain\CommercialBilling\Onboarding\PublicPaygOffer::class)->fingerprint(), (string) $data['payg_terms_version'])) {
            return ApiResponse::error('PAYG_TERMS_CHANGED', 'The pay-as-you-go terms have changed since you opened this window. Review them and confirm again.', 409);
        }
        try {
            $result = $this->transitions->scheduleAsOwner((string) $this->business()->id, (string) $request->user()->id, (string) ($data['idempotency_key'] ?? $request->header('Idempotency-Key') ?? ''));
        } catch (TransitionException|SubscriptionException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }

        return ApiResponse::success($this->present($result['transition']), ['replayed' => $result['replayed']], $result['replayed'] ? 200 : 201);
    }

    public function cancel(Request $request, string $transition): JsonResponse
    {
        try {
            $row = $this->transitions->cancelAsOwner($transition, (string) $request->user()->id);
        } catch (TransitionException|SubscriptionException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }

        return ApiResponse::success($this->present($row));
    }

    /** @return array<string, mixed> The owner's view: no actor ids, no readiness snapshot, no internal recovery notes. */
    private function present(Transition $t): array
    {
        return ['id' => (string) $t->id, 'status' => $t->status, 'to_model' => $t->to_model, 'effective_at' => $t->effective_at?->toIso8601String(), 'is_pending' => $t->isPending(), 'created_at' => $t->created_at?->toIso8601String()];
    }

    private function business()
    {
        $business = CurrentBusinessResolver::get();
        abort_unless($business, 400, 'Tenant context required.');

        return $business;
    }
}
