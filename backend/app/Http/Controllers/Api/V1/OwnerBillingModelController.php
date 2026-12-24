<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Onboarding\PublicPaygOffer;
use App\Domain\CommercialBilling\Subscriptions\Upgrades\UpgradeRecommendations;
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
 * The restaurant owner's request to change billing model, in BOTH directions, as a thin door onto ModelTransitionService (same
 * readiness, rollout control, locks, idempotency and audit as the SuperAdmin path; no second engine):
 *  - monthly -> PAYG: scheduled for the end of the period already paid; the consent is bound to the PAYG terms shown (payg_terms_version).
 *  - PAYG -> monthly: starts now on a published PUBLIC plan (the same offered-plan rule as the Change plan window); the consent is bound
 *    to the exact plan version and price shown (plan_version_id + accepted_price_minor) and the monthly pricing terms version.
 * Only the owner of the CURRENT restaurant can request or withdraw; owner and manager can read. Readiness blockers are never overridden
 * here: they are returned (409 COMMERCIAL_MODEL_NOT_READY) and OrderPilot support resolves them. Nothing here moves money or touches the
 * wallet, orders, commissions, holds or history, and no trial is granted again.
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
        $toPayg = $model === BusinessCommercialModel::MODEL_MONTHLY;
        $toMonthly = $model === BusinessCommercialModel::MODEL_PAYG;
        $plans = $toMonthly ? $this->offeredPlans() : [];
        $boundary = $toPayg ? $this->readiness->paidBoundary($id) : null;
        $check = null;
        if ($toPayg && $pending === null) {
            $when = $boundary !== null && $boundary->greaterThan(CarbonImmutable::now()) ? $boundary : CarbonImmutable::now()->addSecond();
            $check = $this->readiness->preview($business, BusinessCommercialModel::MODEL_PAYG, $when);
        } elseif ($toMonthly && $pending === null) {
            $check = $this->readiness->preview($business, BusinessCommercialModel::MODEL_MONTHLY, null, null, $plans[0]['plan_version_id'] ?? null);
        }

        return ApiResponse::success([
            'current_model' => $model,
            'enabled' => $this->transitions->enabled() && ($toPayg || ($toMonthly && $plans !== [])),
            'to_model' => $toMonthly ? BusinessCommercialModel::MODEL_MONTHLY : BusinessCommercialModel::MODEL_PAYG,
            // The PAYG terms the owner is shown; the schedule call must carry them back, so the consent is bound to exactly these terms.
            'payg_terms_version' => app(PublicPaygOffer::class)->fingerprint(),
            'payg_terms' => $toPayg ? app(PublicPaygOffer::class)->terms() : null,
            // PAYG -> monthly: the published public plans (server quotes; the page never hardcodes a price) and the monthly terms version.
            'plans' => $plans,
            'pricing_terms_version' => (string) config('commercial_billing.monthly_pricing_terms_version'),
            'effective_at' => $pending?->effective_at?->toIso8601String() ?? $boundary?->toIso8601String(),
            // PAYG -> monthly (QA-BILL-13): when the first invoice falls due, so the consent can state it. Its amount is the chosen plan's
            // plans[].price.amount_minor (the invoice is issued at that version's price).
            'first_invoice' => $toMonthly && $pending === null ? $this->firstInvoicePreview($business) : null,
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
        $business = $this->business();
        $model = app(BillingModeService::class)->modelOrNull((string) $business->id);
        $data = $request->validate([
            'to_model' => ['nullable', 'string', 'in:'.BusinessCommercialModel::MODEL_PAYG.','.BusinessCommercialModel::MODEL_MONTHLY],
            'consent' => ['required', 'accepted'], 'idempotency_key' => ['nullable', 'string', 'max:191'],
        ]);
        $to = $data['to_model'] ?? ($model === BusinessCommercialModel::MODEL_PAYG ? BusinessCommercialModel::MODEL_MONTHLY : BusinessCommercialModel::MODEL_PAYG);
        $header = trim((string) $request->header('Idempotency-Key', ''));
        $body = trim((string) ($data['idempotency_key'] ?? ''));
        if ($header !== '' && $body !== '' && ! hash_equals($body, $header)) {
            return ApiResponse::error('IDEMPOTENCY_KEY_CONFLICT', 'The Idempotency-Key header and the idempotency_key field differ. Send one key.', 422);
        }
        $key = $body !== '' ? $body : $header;
        $actor = (string) $request->user()->id;

        try {
            if ($to === BusinessCommercialModel::MODEL_MONTHLY) {
                $result = $this->requestMonthly($request, (string) $business->id, $actor, $key);
                if ($result instanceof JsonResponse) {
                    return $result;
                }
            } else {
                $request->validate(['payg_terms_version' => ['required', 'string', 'max:64']]);
                if (! hash_equals(app(PublicPaygOffer::class)->fingerprint(), (string) $request->input('payg_terms_version'))) {
                    return ApiResponse::error('PAYG_TERMS_CHANGED', 'The pay-as-you-go terms have changed since you opened this window. Review them and confirm again.', 409);
                }
                $result = $this->transitions->scheduleAsOwner((string) $business->id, $actor, $key);
            }
        } catch (TransitionException|SubscriptionException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }

        return ApiResponse::success($this->present($result['transition']), ['replayed' => $result['replayed']], $result['replayed'] ? 200 : 201);
    }

    /** PAYG -> monthly: validates the plan and price the owner accepted against the server's own quote, then runs the shared switch. @return array{transition: Transition, replayed: bool}|JsonResponse */
    private function requestMonthly(Request $request, string $businessId, string $actor, string $key): array|JsonResponse
    {
        $data = $request->validate(['plan_version_id' => ['required', 'uuid'], 'accepted_price_minor' => ['required', 'integer', 'min:0'], 'pricing_terms_version' => ['required', 'string', 'max:64']]);
        if (! hash_equals((string) config('commercial_billing.monthly_pricing_terms_version'), (string) $data['pricing_terms_version'])) {
            return ApiResponse::error('PRICING_TERMS_CHANGED', 'The pricing terms have changed since you opened this window. Review them and confirm again.', 409);
        }
        $offered = collect($this->offeredPlans())->firstWhere('plan_version_id', (string) $data['plan_version_id']);
        if ($offered === null) {
            return ApiResponse::error('PLAN_VERSION_NOT_AVAILABLE', 'That plan is no longer available. Review the plans and choose again.', 422);
        }
        if ((int) $offered['price']['amount_minor'] !== (int) $data['accepted_price_minor']) {
            return ApiResponse::error('SUBSCRIPTION_TERMS_CHANGED', 'The price of this plan is not the one you accepted. Review the plans and choose again.', 409);
        }

        return $this->transitions->switchToMonthlyAsOwner($businessId, $actor, (string) $data['plan_version_id'], $key);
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

    /** The plans an owner may choose: published, public, each plan's current version (the same rule as the Change plan window). @return list<array<string, mixed>> */
    private function offeredPlans(): array
    {
        return array_values(app(UpgradeRecommendations::class)->forFeature(UpgradeRecommendations::ANY, null));
    }

    /** @return array<string, mixed> The owner's view: no actor ids, no readiness snapshot, no internal recovery notes. */
    private function present(Transition $t): array
    {
        return ['id' => (string) $t->id, 'status' => $t->status, 'to_model' => $t->to_model, 'effective_at' => $t->effective_at?->toIso8601String(), 'is_pending' => $t->isPending(), 'created_at' => $t->created_at?->toIso8601String(),
            // Whether the owner may withdraw it: false for a change OrderPilot arranged (only OrderPilot can change that).
            'withdrawable' => $t->isPending() && $this->transitions->isOwnerRequest($t),
            // An executed switch to monthly: the first invoice issued with it (null while a running trial is outside the invoice lead window).
            'first_invoice' => $this->firstInvoiceOf($t)];
    }

    /** @return array{due_at: string, due_now: bool, grace_ends_at: ?string} */
    private function firstInvoicePreview(\App\Models\Business $business): array
    {
        $now = CarbonImmutable::now();
        $trialEnds = $business->trial_ends_at ? CarbonImmutable::instance($business->trial_ends_at) : null;
        $dueAt = $trialEnds !== null && $trialEnds->greaterThan($now) ? $trialEnds : $now;   // the same rule the issuer applies (MT-7)
        $graceHours = (int) config('commercial_billing.subscription.grace_hours');
        // A-2: grace only for the restaurant's first subscription ever.
        $graceAllowed = $graceHours > 0 && ! \App\Models\BusinessSubscription::query()->where('business_id', $business->id)->exists();

        return ['due_at' => $dueAt->toIso8601String(), 'due_now' => $dueAt->equalTo($now), 'grace_ends_at' => $graceAllowed ? $dueAt->addHours($graceHours)->toIso8601String() : null];
    }

    /** @return array{id: string, invoice_number: string, amount_minor: int, currency: string, due_at: ?string, status: string}|null */
    private function firstInvoiceOf(Transition $t): ?array
    {
        if ($t->status !== Transition::STATUS_EXECUTED || $t->to_model !== BusinessCommercialModel::MODEL_MONTHLY || $t->subscription_id === null) {
            return null;
        }
        $invoice = \App\Models\SubscriptionInvoice::query()->where('business_id', $t->business_id)->where('subscription_id', $t->subscription_id)
            ->where('kind', \App\Models\SubscriptionInvoice::KIND_INITIAL)->where('status', '<>', \App\Models\SubscriptionInvoice::STATUS_VOID)->orderByDesc('issued_at')->first();

        return $invoice === null ? null : ['id' => (string) $invoice->id, 'invoice_number' => (string) $invoice->invoice_number, 'amount_minor' => (int) $invoice->amount_minor,
            'currency' => (string) $invoice->currency, 'due_at' => $invoice->due_at?->toIso8601String(), 'status' => (string) $invoice->status];
    }

    private function business()
    {
        $business = CurrentBusinessResolver::get();
        abort_unless($business, 400, 'Tenant context required.');

        return $business;
    }
}
