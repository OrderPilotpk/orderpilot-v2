<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Access\AiOrderStatusResolver;
use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\Access\CommercialAccessLifecycle;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Entitlements\AddonCatalogService;
use App\Domain\CommercialBilling\Entitlements\Entitlement;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Domain\CommercialBilling\Payg\CommissionTermsPresenter;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessAddonPurchase;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * Phase 8: ONE read-only snapshot of the restaurant's PAYG billing for the owner's billing hub (owner and manager; tenant
 * scoped by the workspace middleware). It only reports decisions made elsewhere — trial dates (written once at approval), the
 * wallet ledger, the effective AI state (AiOrderStatusResolver), the commission terms a new order would pin (PaygPricingResolver),
 * the commercial access lifecycle (Phase 7), the canonical entitlements and paid add-on periods (Phase 6) — so the screen never
 * combines answers fetched at different moments. `server_time` lets it count down to server deadlines without trusting the
 * device clock. Writes nothing; invents no price, rate, fee or grace length.
 */
class BillingSummaryController extends Controller
{
    public function __construct(
        private readonly BusinessAccessPolicy $access,
        private readonly AiOrderStatusResolver $ai,
        private readonly CommercialAccessLifecycle $lifecycle,
        private readonly EntitlementResolver $entitlements,
        private readonly AddonCatalogService $catalog,
        private readonly WalletService $wallet,
        private readonly CommissionTermsPresenter $terms,
    ) {}

    public function show(): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $now = CarbonImmutable::now();
        $prepaid = $this->access->isPrepaid($business);
        $endsAt = $business->trial_ends_at;
        $trialActive = $endsAt !== null && $now->lessThan($endsAt);
        $timezone = $this->timezone($business);
        $ai = $this->ai->resolve($business);

        $summary = [
            'server_time' => $now->toIso8601String(),
            'billing_model' => $prepaid ? 'payg' : (app(BillingModeService::class)->isMonthly((string) $business->id) ? 'monthly_subscription' : 'legacy_weekly'),
            'timezone' => $timezone,
            'trial' => [
                'state' => $endsAt === null ? 'none' : ($trialActive ? 'active' : 'ended'),
                'started_at' => $business->trial_started_at?->toIso8601String(),
                'ends_at' => $endsAt?->toIso8601String(),
            ],
            // The effective state the bot obeys. `top_up_resolves` is true ONLY when insufficient verified funds are the sole blocker.
            'ai_orders' => ['new_orders_permitted' => $ai['enabled'], 'reason_code' => $ai['reason_code'] ?? 'AI_ON', 'top_up_resolves' => $ai['top_up_resolves']],
            'commission' => $prepaid ? $this->commission($business, $now, $trialActive, $timezone) : null,
            'commercial_access' => $this->commercialAccess($business),
            'entitlements' => array_values(array_map(
                fn (Entitlement $e) => $e->toArray() + ['name' => FeatureCatalog::FEATURES[$e->feature]['name'] ?? $e->feature],
                $this->entitlements->visibleTo($business),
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

    /**
     * The commission terms a NEW order would pin now (the trial's own 0% version during the trial) and, during the trial, the
     * terms from its end; plus this calendar month's settled commissions, in the restaurant's time zone. Each order was charged
     * with its own pinned version, so the month's figures are the ledger's actual debits (historical rates included). A refund
     * is a reversal of a debit and counts in the month it is posted (contract R-4).
     *
     * @return array<string, mixed>
     */
    private function commission(Business $business, CarbonImmutable $now, bool $trialActive, string $timezone): array
    {
        $start = $now->setTimezone($timezone)->startOfMonth();
        $end = $start->addMonth();
        [$startUtc, $endUtc] = [$start->utc(), $end->utc()];
        $ledger = fn () => WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)
            ->where('source_type', WalletService::SOURCE_ORDER)->where('created_at', '>=', $startUtc)->where('created_at', '<', $endUtc);
        $charged = $ledger()->where('type', WalletTransaction::TYPE_DEBIT)->selectRaw('COALESCE(SUM(amount_minor), 0) as total, COUNT(*) as n')->first();
        $refunded = $ledger()->where('type', WalletTransaction::TYPE_REVERSAL)->whereNotNull('reverses_transaction_id')
            ->selectRaw('COALESCE(SUM(amount_minor), 0) as total, COUNT(*) as n')->first();
        $gross = (int) $charged->total;
        $refunds = (int) $refunded->total;

        $current = $this->terms->terms($business, $now);
        if ($trialActive && $current !== null) {
            // `current` describes the free trial itself: nothing is charged now. The terms that apply afterwards are `after_trial`
            // and `channels` (see channels_apply_from).
            $current['channels_sentence'] = 'No commission is charged during your free trial.';
        }

        return [
            'current' => $current,
            // Per channel: charged or free, and open or paused (paused only when a charged channel cannot be covered by the wallet).
            // During the free trial the list shows what applies once the trial ends, from `channels_apply_from`.
            'channels' => $this->terms->channelStatuses($business),
            'channels_apply_from' => $trialActive && $business->trial_ends_at ? CarbonImmutable::instance($business->trial_ends_at)->toIso8601String() : null,
            'after_trial' => $trialActive && $business->trial_ends_at ? $this->terms->terms($business, CarbonImmutable::instance($business->trial_ends_at)) : null,
            'this_month' => [
                'period_start' => $startUtc->toIso8601String(), 'period_end' => $endUtc->toIso8601String(), 'timezone' => $timezone,
                'gross_minor' => $gross, 'refunded_minor' => $refunds, 'net_minor' => $gross - $refunds,
                'charged_orders' => (int) $charged->n, 'refunds' => (int) $refunded->n,
            ],
        ];
    }

    /**
     * The commercial access state with `public_ordering` taken through the same rule the public menu and the order intake apply
     * (policy AND the funds rule of a charged channel), so it never disagrees with `commission.channels[].open`.
     *
     * @return array<string, mixed>
     */
    private function commercialAccess(Business $business): array
    {
        $access = $this->lifecycle->decide($business)->toOwnerArray();
        foreach ((array) ($access['public_ordering'] ?? []) as $channel => $open) {
            $access['public_ordering'][$channel] = $this->access->publicChannelOpen($business, (string) $channel, (bool) $open);
        }

        return $access;
    }

    private function timezone(Business $business): string
    {
        $timezone = (string) ($business->timezone ?: 'Asia/Karachi');
        try {
            new \DateTimeZone($timezone);
        } catch (Throwable) {
            return 'Asia/Karachi';
        }

        return $timezone;
    }
}
