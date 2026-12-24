<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Subscriptions\FeatureGrantService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionException;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessFeatureGrant;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** SuperAdmin complimentary feature grants for monthly restaurants (spec §7.5). Reason and expiry required; audited; gated by servicing. */
class SubscriptionFeatureGrantController extends Controller
{
    public function __construct(private readonly FeatureGrantService $grants) {}

    public function index(string $business): JsonResponse
    {
        $model = Business::withoutGlobalScopes()->find($business);
        if ($model === null) {
            return ApiResponse::error('BUSINESS_NOT_FOUND', 'Restaurant not found.', 404);
        }

        return ApiResponse::success(BusinessFeatureGrant::query()->where('business_id', $model->id)->orderByDesc('created_at')->get()->map(fn ($g) => $this->present($g))->values()->all());
    }

    public function store(Request $request, string $business): JsonResponse
    {
        if ($refused = $this->servicingOff()) {
            return $refused;
        }
        $model = Business::withoutGlobalScopes()->find($business);
        if ($model === null) {
            return ApiResponse::error('BUSINESS_NOT_FOUND', 'Restaurant not found.', 404);
        }
        $data = $request->validate(['feature_key' => 'required|string|max:64', 'reason' => 'required|string|min:3|max:500', 'expires_at' => 'required|date']);
        try {
            $grant = $this->grants->grant($model, $data['feature_key'], $data['reason'], CarbonImmutable::parse($data['expires_at']), (string) $request->user()->id);
        } catch (SubscriptionException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }

        return ApiResponse::success($this->present($grant), [], 201);
    }

    /** Revokes one grant: by id in the path, or by feature_key in the body (the active grant of that feature). */
    public function destroy(Request $request, string $business, ?string $grant = null): JsonResponse
    {
        if ($refused = $this->servicingOff()) {
            return $refused;
        }
        $model = Business::withoutGlobalScopes()->find($business);
        if ($model === null) {
            return ApiResponse::error('BUSINESS_NOT_FOUND', 'Restaurant not found.', 404);
        }
        $data = $request->validate(['reason' => 'required|string|min:3|max:500', 'feature_key' => 'nullable|string|max:64', 'grant_id' => 'nullable|uuid']);
        $grantId = $grant ?? $data['grant_id'] ?? null;
        if ($grantId === null && ! empty($data['feature_key'])) {
            $grantId = BusinessFeatureGrant::query()->where('business_id', $model->id)->where('feature_key', $data['feature_key'])->whereNull('revoked_at')->orderByDesc('expires_at')->value('id');
        }
        if ($grantId === null) {
            return ApiResponse::error('GRANT_NOT_FOUND', 'Name the grant to revoke (grant id or feature key).', 404);
        }
        try {
            $revoked = $this->grants->revoke($model, (string) $grantId, $data['reason'], (string) $request->user()->id);
        } catch (SubscriptionException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }

        return ApiResponse::success($this->present($revoked));
    }

    private function servicingOff(): ?JsonResponse
    {
        return (bool) config('commercial_billing.monthly.servicing_enabled', false)
            ? null
            : ApiResponse::error('SUBSCRIPTION_SERVICING_DISABLED', 'Monthly subscription servicing is not enabled.', 409);
    }

    /** @return array<string, mixed> */
    private function present(BusinessFeatureGrant $grant): array
    {
        return [
            'id' => $grant->id, 'feature_key' => $grant->feature_key, 'reason' => $grant->reason, 'expires_at' => $grant->expires_at?->toIso8601String(),
            'granted_by_id' => $grant->granted_by_id, 'revoked_at' => $grant->revoked_at?->toIso8601String(), 'revoke_reason' => $grant->revoke_reason,
            'active' => $grant->revoked_at === null && $grant->expires_at !== null && $grant->expires_at->isFuture(),
        ];
    }
}
