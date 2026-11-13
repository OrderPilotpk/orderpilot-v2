<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\Access\CommercialAccessLifecycle;
use App\Domain\CommercialBilling\Entitlements\AddonCatalogService;
use App\Domain\CommercialBilling\Entitlements\Entitlement;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\BusinessAddonPurchase;
use App\Models\WalletTopUp;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * Phase 8: ONE read-only snapshot of the restaurant's PAYG billing for the owner's billing screen (owner and manager; tenant
 * scoped by the workspace middleware). It only reports decisions made elsewhere — trial dates (written once at approval), the
 * wallet ledger, the access policy, the commercial access lifecycle (Phase 7), the canonical entitlements and the paid add-on
 * periods (Phase 6) — so the screen never has to combine answers fetched at different moments. `server_time` lets the screen
 * count down to server deadlines without trusting the device clock. Writes nothing; invents no price, fee or grace length.
 */
class BillingSummaryController extends Controller
{
    public function __construct(
        private readonly BusinessAccessPolicy $access,
        private readonly CommercialAccessLifecycle $lifecycle,
        private readonly EntitlementResolver $entitlements,
        private readonly AddonCatalogService $catalog,
        private readonly WalletService $wallet,
    ) {}

    public function show(): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $now = now();
        $prepaid = $this->access->isPrepaid($business);
        $status = $this->access->status($business);
        $endsAt = $business->trial_ends_at;
        $trialState = $endsAt === null ? 'none' : ($now->lessThan($endsAt) ? 'active' : 'ended');

        $summary = [
            'server_time' => $now->toIso8601String(),
            'billing_model' => $prepaid ? 'payg' : 'legacy_weekly',
            'timezone' => (string) ($business->timezone ?: 'Asia/Karachi'),
            'trial' => [
                'state' => $trialState,
                'started_at' => $business->trial_started_at?->toIso8601String(),
                'ends_at' => $endsAt?->toIso8601String(),
            ],
            'ai_orders' => ['new_orders_permitted' => (bool) $status['new_ai_orders_permitted'], 'reason_code' => $status['reason_code']],
            'commercial_access' => $this->lifecycle->decide($business)->toOwnerArray(),
            'entitlements' => array_values(array_map(
                fn (Entitlement $e) => $e->toArray() + ['name' => FeatureCatalog::FEATURES[$e->feature]['name'] ?? $e->feature],
                $this->entitlements->forBusiness($business),
            )),
            'addon_purchases_enabled' => $this->catalog->purchasesEnabled(),
            'addon_periods' => BusinessAddonPurchase::query()->where('business_id', $business->id)->orderByDesc('period_starts_at')->limit(50)->get()
                ->map(fn (BusinessAddonPurchase $p) => [
                    'sku' => $p->sku, 'kind' => $p->kind, 'amount_minor' => (int) $p->amount_minor, 'currency' => $p->currency,
                    'period_starts_at' => $p->period_starts_at->toIso8601String(), 'period_ends_at' => $p->period_ends_at->toIso8601String(),
                    'active' => $p->period_starts_at->lessThanOrEqualTo($now) && $now->lessThan($p->period_ends_at),
                ])->all(),
            'wallet' => null,
        ];

        if ($prepaid) {
            $summary['wallet'] = $this->wallet->summary((string) $business->id) + [
                'pending_topups' => WalletTopUp::withoutGlobalScopes()->where('business_id', $business->id)->where('status', WalletTopUp::STATUS_PENDING)->count(),
            ];
        }

        return ApiResponse::success($summary);
    }
}
