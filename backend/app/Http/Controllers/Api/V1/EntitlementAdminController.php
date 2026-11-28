<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Entitlements\AddonCatalogService;
use App\Domain\CommercialBilling\Entitlements\Entitlement;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Http\Controllers\Controller;
use App\Models\AddonCatalogVersion;
use App\Models\Business;
use App\Models\BusinessAddonPurchase;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * SuperAdmin-only (routes are inside the SuperAdmin group), read-only: a restaurant's resolved entitlements and add-on periods,
 * and the add-on catalog with its sellability. Recording catalog terms or enabling sales is NOT exposed here: add-on SKUs and
 * prices await product approval.
 */
class EntitlementAdminController extends Controller
{
    public function __construct(
        private readonly EntitlementResolver $entitlements,
        private readonly AddonCatalogService $catalog,
    ) {}

    public function show(string $business): JsonResponse
    {
        $model = Business::withTrashed()->findOrFail($business);

        return ApiResponse::success([
            'business' => ['id' => (string) $model->id, 'name' => $model->name],
            'billing_model' => $this->entitlements->isPaygCohort($model) ? 'payg' : 'legacy_weekly',
            'features' => array_values(array_map(fn (Entitlement $e) => $e->toArray() + ['name' => FeatureCatalog::FEATURES[$e->feature]['name']], $this->entitlements->forBusiness($model))),
            'addon_periods' => BusinessAddonPurchase::query()->where('business_id', $model->id)->orderBy('period_starts_at')->get()
                ->map(fn (BusinessAddonPurchase $p) => [
                    'id' => (string) $p->id, 'sku' => $p->sku, 'kind' => $p->kind, 'amount_minor' => (int) $p->amount_minor, 'currency' => $p->currency,
                    'period_starts_at' => $p->period_starts_at->toIso8601String(), 'period_ends_at' => $p->period_ends_at->toIso8601String(),
                    'wallet_transaction_id' => $p->wallet_transaction_id, 'catalog_version_id' => $p->catalog_version_id,
                ])->all(),
        ]);
    }

    public function catalog(): JsonResponse
    {
        return ApiResponse::success([
            'addon_purchases_enabled' => $this->catalog->purchasesEnabled(),
            'features' => collect(FeatureCatalog::FEATURES)->map(fn ($d, $k) => ['feature' => $k, 'name' => $d['name'], 'tier' => $d['tier']])->values()->all(),
            'skus' => $this->catalog->current()->map(fn (AddonCatalogVersion $v) => [
                'sku' => $v->sku, 'version' => (int) $v->version, 'name' => $v->name, 'features' => $v->features, 'status' => $v->status,
                'price_minor' => $v->price_minor, 'currency' => $v->currency, 'period_days' => $v->period_days,
                'effective_from' => $v->effective_from?->toIso8601String(), 'approval_reference' => $v->approval_reference,
                'sellable' => $this->catalog->sellable($v->sku) !== null,
            ])->all(),
            // Phase 9: every recorded version (append-only history), newest first, for read-only inspection.
            'versions' => AddonCatalogVersion::query()->orderBy('sku')->orderByDesc('version')->get()->map(fn (AddonCatalogVersion $v) => [
                'sku' => $v->sku, 'version' => (int) $v->version, 'name' => $v->name, 'features' => $v->features, 'status' => $v->status,
                'price_minor' => $v->price_minor, 'currency' => $v->currency, 'period_days' => $v->period_days,
                'effective_from' => $v->effective_from?->toIso8601String(), 'approval_reference' => $v->approval_reference,
                'recorded_by_id' => (string) $v->recorded_by_id, 'created_at' => $v->created_at?->toIso8601String(),
            ])->all(),
        ]);
    }
}
