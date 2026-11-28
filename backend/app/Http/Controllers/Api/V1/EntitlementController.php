<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Entitlements\AddonCatalogService;
use App\Domain\CommercialBilling\Entitlements\AddonPurchaseService;
use App\Domain\CommercialBilling\Entitlements\Entitlement;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\AddonCatalogVersion;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * The restaurant's feature entitlements and the add-ons it could buy (Phase 6). The same decisions the API and the bot enforce;
 * the dashboard only displays them. Purchases are refused while COMMERCIAL_ADDON_PURCHASES_ENABLED is off.
 */
class EntitlementController extends Controller
{
    public function __construct(
        private readonly EntitlementResolver $entitlements,
        private readonly AddonCatalogService $catalog,
        private readonly AddonPurchaseService $purchases,
    ) {}

    public function index(): JsonResponse
    {
        $business = CurrentBusinessResolver::get();

        return ApiResponse::success([
            'billing_model' => $this->entitlements->isPaygCohort($business) ? 'payg' : 'legacy_weekly',
            'features' => array_values(array_map(fn (Entitlement $e) => $e->toArray() + ['name' => FeatureCatalog::FEATURES[$e->feature]['name']], $this->entitlements->forBusiness($business))),
            'addon_purchases_enabled' => $this->catalog->purchasesEnabled(),
        ]);
    }

    /** Add-ons that can be bought now (none while purchases are disabled or nothing is approved). */
    public function addons(): JsonResponse
    {
        $sellable = $this->catalog->purchasesEnabled()
            ? $this->catalog->current()->filter(fn (AddonCatalogVersion $v) => $this->catalog->sellable($v->sku) !== null)->values()
            : collect();

        return ApiResponse::success([
            'addon_purchases_enabled' => $this->catalog->purchasesEnabled(),
            'addons' => $sellable->map(fn (AddonCatalogVersion $v) => [
                'sku' => $v->sku, 'name' => $v->name, 'features' => $v->features, 'price_minor' => (int) $v->price_minor,
                'currency' => $v->currency, 'period_days' => (int) $v->period_days, 'version' => (int) $v->version,
            ])->all(),
        ]);
    }

    public function purchase(Request $request, string $sku): JsonResponse
    {
        $data = $request->validate(['idempotency_key' => ['required', 'string', 'max:191']]);
        $business = CurrentBusinessResolver::get();
        try {
            $result = $this->purchases->purchase((string) $business->id, $sku, $data['idempotency_key'], (string) $request->user()->id);
        } catch (InvalidArgumentException $e) {
            [$code, $message] = array_pad(explode(': ', $e->getMessage(), 2), 2, $e->getMessage());
            $status = match ($code) {
                'ADDON_PURCHASES_DISABLED', 'ADDON_NOT_ELIGIBLE' => 403,
                'ADDON_NOT_PURCHASABLE' => 404,
                'ADDON_IDEMPOTENCY_KEY_REUSED', 'ADDON_PURCHASE_CONFLICT', 'ADDON_TRIAL_ACTIVE' => 409,
                'ADDON_INSUFFICIENT_FUNDS' => 402,
                default => 422,
            };

            return ApiResponse::error($code, $message, $status);
        }
        $p = $result['purchase'];

        return ApiResponse::success([
            'id' => (string) $p->id, 'sku' => $p->sku, 'kind' => $p->kind, 'amount_minor' => (int) $p->amount_minor, 'currency' => $p->currency,
            'period_starts_at' => $p->period_starts_at->toIso8601String(), 'period_ends_at' => $p->period_ends_at->toIso8601String(),
            'replayed' => $result['replayed'],
        ], [], $result['replayed'] ? 200 : 201);
    }
}
