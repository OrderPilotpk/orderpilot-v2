<?php

namespace App\Domain\CommercialBilling\Transitions;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader;
use App\Models\AddonCatalogVersion;
use App\Models\Business;
use App\Models\BusinessAddonPurchase;
use App\Models\BusinessCommercialModel as Model;
use App\Models\BusinessCommercialModelTransition as Transition;
use App\Models\BusinessWallet;
use App\Models\CommercialFinanceIncident;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentException;
use App\Models\SubscriptionPlanVersion;
use App\Models\WalletReservation;
use App\Models\WalletTopUp;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The dry run of a billing-model change (spec §5.2, contract MT-2): EVERY reason the change cannot run now, returned together so the
 * SuperAdmin fixes them in one pass. Read only; the executing paths run it again under the business lock.
 *
 * A pending transition is a blocker for a NEW change but never for itself: `$ignoreTransitionId` is the row being checked or executed
 * (spec §25.2, Phase 4 row 1).
 *
 * `$when` in the future means "readiness for a change that will run then" (a scheduled monthly -> PAYG change). Facts that are
 * transient by nature (orders in progress, orders just completed) cannot be judged weeks ahead: they are returned as `advisories`
 * and are enforced for real at the effective time. Everything structural stays a blocker.
 *
 * Blocker catalogue (code => applies to):
 *   ACCOUNT_NOT_OPERATIONAL            both     restaurant inactive or not approved
 *   COMMERCIAL_MODEL_UNSUPPORTED_SOURCE both    legacy weekly -> monthly/PAYG through this path (A-6)
 *   ALREADY_ON_TARGET_MODEL            both     nothing to change
 *   TRANSITION_PENDING                 both     another transition is scheduled, blocked or failed
 *   IN_PROGRESS_ORDERS                 both     non-test orders not completed/cancelled/rejected (advisory when scheduled)
 *   RECENT_COMPLETED_ORDERS_UNSETTLED  both     orders completed in the last N seconds without a settled fee entry (advisory when scheduled)
 *   OPEN_WALLET_HOLDS                  ->monthly active wallet reservations or reserved funds
 *   PENDING_TOPUPS                     ->monthly wallet top-ups waiting for verification
 *   NEGATIVE_WALLET                    ->monthly wallet balance below zero
 *   UNRESOLVED_FINANCE_INCIDENT        ->monthly unresolved commercial finance incident
 *   ACTIVE_PURCHASED_ADDON             ->monthly a purchased PAYG add-on is still running (v1: blocks, nothing is terminated or refunded)
 *   PLAN_VERSION_REQUIRED / PLAN_VERSION_NOT_PUBLISHED  ->monthly
 *   OPEN_SUBSCRIPTION_INVOICE          ->PAYG   an open subscription invoice
 *   PENDING_SUBSCRIPTION_PAYMENT       ->PAYG   a payment waiting for verification
 *   OPEN_PAYMENT_EXCEPTION             ->PAYG   an open payment exception
 *   NO_PAID_BOUNDARY                   ->PAYG scheduled  coverage already ended: nothing to wait for, switch now instead
 *   SCHEDULING_NOT_SUPPORTED           ->monthly scheduled  only monthly -> PAYG can be scheduled
 */
class ModelTransitionReadinessService
{
    public function __construct(private readonly BillingModeService $modes, private readonly SubscriptionStatusReader $reader) {}

    /**
     * @return array{business_id: string, from_model: ?string, to_model: string, when: string, scheduled: bool, eligible: bool, blockers: list<array<string, mixed>>, advisories: list<array<string, mixed>>, default_effective_at: ?string, checked_at: string}
     */
    public function preview(Business $business, string $to, ?CarbonInterface $when = null, ?string $ignoreTransitionId = null, ?string $planVersionId = null): array
    {
        $now = CarbonImmutable::now();
        $at = $when !== null ? CarbonImmutable::instance($when) : $now;
        $scheduled = $at->greaterThan($now);
        $businessId = (string) $business->id;
        $from = $this->modes->modelOrNull($businessId);
        $blockers = [];
        $advisories = [];

        if (! in_array($to, [Model::MODEL_PAYG, Model::MODEL_MONTHLY], true)) {
            throw new TransitionException('COMMERCIAL_MODEL_TARGET_INVALID', 'The target model must be payg or monthly_subscription.', 422);
        }
        if ($from === null) {
            $blockers[] = $this->blocker('COMMERCIAL_MODEL_UNRESOLVABLE', 'The restaurant\'s commercial model cannot be resolved; no change is possible until the history is corrected.');
        } elseif ($from === Model::MODEL_LEGACY_WEEKLY) {
            $blockers[] = $this->blocker('COMMERCIAL_MODEL_UNSUPPORTED_SOURCE', 'A restaurant on legacy weekly billing cannot be moved by this path. Only PAYG <-> monthly is supported in v1.');
        } elseif ($from === $to) {
            $blockers[] = $this->blocker('ALREADY_ON_TARGET_MODEL', 'The restaurant is already on this billing model.');
        }
        if (! ((bool) $business->is_active && ($business->approval_status ?? 'approved') === 'approved')) {
            $blockers[] = $this->blocker('ACCOUNT_NOT_OPERATIONAL', 'The restaurant account is suspended or not approved.');
        }
        $pending = Transition::query()->where('business_id', $businessId)->whereIn('status', Transition::PENDING)
            ->when($ignoreTransitionId, fn ($q) => $q->where('id', '<>', $ignoreTransitionId))->first();
        if ($pending !== null) {
            $blockers[] = $this->blocker('TRANSITION_PENDING', 'Another billing-model transition is already '.$pending->status.'.', null, [
                'transition_id' => (string) $pending->id, 'status' => $pending->status, 'to_model' => $pending->to_model, 'effective_at' => $pending->effective_at?->toIso8601String(),
            ]);
        }

        $transient = [];
        if ($count = $this->inProgressOrders($businessId)) {
            $transient[] = $this->blocker('IN_PROGRESS_ORDERS', 'Orders are still in progress. Let them finish or cancel them first.', $count);
        }
        if ($count = $this->recentUnsettledOrders($businessId, $now)) {
            $transient[] = $this->blocker('RECENT_COMPLETED_ORDERS_UNSETTLED', 'Orders completed moments ago have no settled fee record yet. Wait for the billing job to process them.', $count);
        }
        foreach ($transient as $item) {
            $scheduled ? $advisories[] = $item + ['note' => 'Checked again when the transition runs.'] : $blockers[] = $item;
        }

        $default = null;
        if ($from === Model::MODEL_PAYG && $to === Model::MODEL_MONTHLY) {
            if ($scheduled) {
                $blockers[] = $this->blocker('SCHEDULING_NOT_SUPPORTED', 'Only monthly to PAYG can be scheduled. Switch PAYG to monthly now.');
            }
            array_push($blockers, ...$this->paygToMonthly($businessId, $now, $planVersionId));
        } elseif ($from === Model::MODEL_MONTHLY && $to === Model::MODEL_PAYG) {
            array_push($blockers, ...$this->monthlyToPayg($businessId));
            $boundary = $this->paidBoundary($businessId);
            $default = $boundary?->toIso8601String();
            if ($scheduled && ($boundary === null || $boundary->lessThanOrEqualTo($now))) {
                $blockers[] = $this->blocker('NO_PAID_BOUNDARY', 'The paid period has already ended, so there is nothing to wait for. Switch now instead.');
            }
        }

        return [
            'business_id' => $businessId, 'from_model' => $from, 'to_model' => $to, 'when' => $at->toIso8601String(), 'scheduled' => $scheduled,
            'eligible' => $blockers === [], 'blockers' => $blockers, 'advisories' => $advisories, 'default_effective_at' => $default, 'checked_at' => $now->toIso8601String(),
        ];
    }

    /** The end of the latest non-voided paid (or trial) coverage of the restaurant's current subscription: the default effective time of monthly -> PAYG (MT-4). */
    public function paidBoundary(string $businessId): ?CarbonImmutable
    {
        $subscription = $this->reader->subscriptionFor($businessId);
        if ($subscription === null) {
            return null;
        }

        return $this->reader->statusOf($subscription)->coveredUntil;
    }

    /** @return list<array<string, mixed>> */
    private function paygToMonthly(string $businessId, CarbonImmutable $now, ?string $planVersionId): array
    {
        $out = [];
        $holds = WalletReservation::withoutGlobalScopes()->where('business_id', $businessId)->where('status', WalletReservation::STATUS_ACTIVE)->count();
        $reserved = (int) BusinessWallet::withoutGlobalScopes()->where('business_id', $businessId)->sum('reserved_minor');
        if ($holds > 0 || $reserved > 0) {
            $out[] = $this->blocker('OPEN_WALLET_HOLDS', 'The wallet still holds funds for orders in flight.', max($holds, 1), ['active_reservations' => $holds, 'reserved_minor' => $reserved]);
        }
        if ($count = WalletTopUp::withoutGlobalScopes()->where('business_id', $businessId)->where('status', WalletTopUp::STATUS_PENDING)->count()) {
            $out[] = $this->blocker('PENDING_TOPUPS', 'A wallet top-up is waiting for verification.', $count);
        }
        $negative = BusinessWallet::withoutGlobalScopes()->where('business_id', $businessId)->where('balance_minor', '<', 0)->count();
        if ($negative > 0) {
            $out[] = $this->blocker('NEGATIVE_WALLET', 'The wallet balance is below zero.', $negative);
        }
        if ($count = CommercialFinanceIncident::withoutGlobalScopes()->where('business_id', $businessId)->whereNull('resolved_at')->count()) {
            $out[] = $this->blocker('UNRESOLVED_FINANCE_INCIDENT', 'A finance incident is not resolved.', $count);
        }
        $addons = $this->activeAddons($businessId, $now);
        if ($addons !== []) {
            $out[] = $this->blocker('ACTIVE_PURCHASED_ADDON', 'A purchased add-on is still running. Switching to monthly would end its remaining access, and v1 has no approved way to honour, credit or refund it. Wait until it ends.', count($addons), ['addons' => $addons]);
        }
        if ($planVersionId !== null) {
            $version = SubscriptionPlanVersion::query()->find($planVersionId);
            if ($version === null || $version->status !== SubscriptionPlanVersion::STATUS_PUBLISHED) {
                $out[] = $this->blocker('PLAN_VERSION_NOT_PUBLISHED', 'The chosen plan version is missing or not published.');
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function monthlyToPayg(string $businessId): array
    {
        $out = [];
        if ($count = SubscriptionInvoice::withoutGlobalScopes()->where('business_id', $businessId)->where('status', SubscriptionInvoice::STATUS_OPEN)->count()) {
            $out[] = $this->blocker('OPEN_SUBSCRIPTION_INVOICE', 'A subscription invoice is open. Wait for it to be paid, or void it first.', $count);
        }
        if ($count = SubscriptionPayment::withoutGlobalScopes()->where('business_id', $businessId)->where('status', SubscriptionPayment::PENDING)->count()) {
            $out[] = $this->blocker('PENDING_SUBSCRIPTION_PAYMENT', 'A subscription payment is waiting for verification.', $count);
        }
        if ($count = SubscriptionPaymentException::withoutGlobalScopes()->where('business_id', $businessId)->where('status', 'open')->count()) {
            $out[] = $this->blocker('OPEN_PAYMENT_EXCEPTION', 'A subscription payment exception is open.', $count);
        }

        return $out;
    }

    /** Purchased add-on periods that are still running (feature, end date). One entry per SKU (the latest end). @return list<array<string, mixed>> */
    public function activeAddons(string $businessId, CarbonImmutable $now): array
    {
        $rows = BusinessAddonPurchase::query()->where('business_id', $businessId)->where('period_ends_at', '>', $now)->orderBy('period_ends_at')->get();
        $bySku = [];
        foreach ($rows as $row) {
            $features = (array) (AddonCatalogVersion::query()->whereKey($row->catalog_version_id)->value('features') ?? []);
            $bySku[$row->sku] = ['sku' => $row->sku, 'features' => array_values($features), 'period_ends_at' => $row->period_ends_at->toIso8601String()];
        }

        return array_values($bySku);
    }

    private function inProgressOrders(string $businessId): int
    {
        return RestaurantOrder::withoutGlobalScopes()->where('business_id', $businessId)->where('is_test', false)
            ->whereNotIn('status', ['completed', 'cancelled', 'rejected'])->count();
    }

    private function recentUnsettledOrders(string $businessId, CarbonImmutable $now): int
    {
        $cut = $now->subSeconds(max(0, (int) config('commercial_billing.transitions.recent_completion_seconds', 900)));

        return RestaurantOrder::withoutGlobalScopes()->where('business_id', $businessId)->where('is_test', false)->where('status', 'completed')
            ->where(fn ($q) => $q->where('completed_at', '>=', $cut)->orWhere(fn ($q2) => $q2->whereNull('completed_at')->where('updated_at', '>=', $cut)))
            ->whereNotExists(fn ($e) => $e->select(DB::raw(1))->from('order_billing_entries')->whereColumn('order_billing_entries.restaurant_order_id', 'restaurant_orders.id')
                ->where('order_billing_entries.billing_status', '<>', OrderBillingEntry::STATUS_PENDING))      // settled = charged or excluded
            ->count();
    }

    /** @param array<string, mixed> $details @return array<string, mixed> */
    private function blocker(string $code, string $message, ?int $count = null, array $details = []): array
    {
        return array_filter(['code' => $code, 'message' => $message, 'count' => $count, 'details' => $details === [] ? null : $details], fn ($v) => $v !== null);
    }
}
