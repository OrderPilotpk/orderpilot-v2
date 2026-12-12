<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessIncident;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionUpgradeRequest;
use App\Models\CommercialPayment;
use App\Models\WalletTopUp;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * What needs the SuperAdmin's attention right now. Light enough to be polled by the admin screens, so a payment a
 * restaurant has just made shows up (badge, dashboard panel, pop-up) without anyone having to look for it.
 */
class SuperAdminNotificationController extends Controller
{
    private const LIST_LIMIT = 10;

    public function index(): JsonResponse
    {
        $pending = CommercialPayment::withoutGlobalScopes()->where('status', CommercialPayment::STATUS_PENDING);

        $items = (clone $pending)
            ->with(['business' => fn ($query) => $query->withoutGlobalScopes()->select('id', 'name')])
            ->orderByDesc('submitted_at')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->map(fn (CommercialPayment $payment) => [
                'id' => (string) $payment->id,
                'business_id' => (string) $payment->business_id,
                'business_name' => (string) ($payment->business?->name ?? 'Unknown restaurant'),
                'amount_minor' => (int) $payment->amount_minor,
                'amount_formatted' => $this->money((int) $payment->amount_minor, (string) $payment->currency),
                'payment_method' => (string) $payment->payment_method,
                'external_reference' => $payment->external_reference,
                'submitted_at' => $payment->submitted_at?->toIso8601String(),
            ])
            ->values();

        // Prepaid wallet top-up claims waiting for the SuperAdmin: a separate workflow from the weekly statement payments above.
        // Metadata only: no proof content, storage path, hash or submitter details.
        $pendingTopUps = WalletTopUp::withoutGlobalScopes()->where('status', WalletTopUp::STATUS_PENDING);
        $topUpItems = (clone $pendingTopUps)
            ->with(['business' => fn ($query) => $query->withoutGlobalScopes()->select('id', 'name')])
            ->orderByDesc('submitted_at')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->map(fn (WalletTopUp $topUp) => [
                'id' => (string) $topUp->id,
                'business_id' => (string) $topUp->business_id,
                'business_name' => (string) ($topUp->business?->name ?? 'Unknown restaurant'),
                'amount_minor' => (int) $topUp->amount_minor,
                'amount_formatted' => $this->money((int) $topUp->amount_minor, (string) $topUp->currency),
                'currency' => (string) $topUp->currency,
                'payment_method' => (string) $topUp->payment_method,
                'reference' => $topUp->reference,
                'submitted_at' => $topUp->submitted_at?->toIso8601String(),
            ])
            ->values();

        // Restaurants asking to move to a plan that unlocks a feature (monthly billing). Only the monthly servicing queue's own table; nothing is read for
        // restaurants that never asked, so a PAYG-only installation just reports zero.
        $pendingUpgrades = SubscriptionUpgradeRequest::query()->where('status', SubscriptionUpgradeRequest::PENDING);
        $upgradeItems = (clone $pendingUpgrades)->latest()->limit(self::LIST_LIMIT)->get();
        $upgradeNames = Business::withoutGlobalScopes()->whereIn('id', $upgradeItems->pluck('business_id'))->pluck('name', 'id');
        $upgradeItems = $upgradeItems->map(fn (SubscriptionUpgradeRequest $r) => [
            'id' => (string) $r->id,
            'business_id' => (string) $r->business_id,
            'business_name' => (string) ($upgradeNames[$r->business_id] ?? 'Unknown restaurant'),
            'feature' => (string) $r->feature_key,
            'created_at' => $r->created_at?->toIso8601String(),
        ])->values();

        // Monthly subscription payments waiting for a different SuperAdmin to verify. Metadata only: no proof, reference or submitter.
        $pendingSubscription = SubscriptionPayment::withoutGlobalScopes()->where('status', SubscriptionPayment::PENDING);
        $subscriptionPayments = (clone $pendingSubscription)->orderByDesc('submitted_at')->limit(self::LIST_LIMIT)->get();
        $subscriptionNames = Business::withoutGlobalScopes()->whereIn('id', $subscriptionPayments->pluck('business_id'))->pluck('name', 'id');
        $subscriptionItems = $subscriptionPayments->map(fn (SubscriptionPayment $p) => [
            'id' => (string) $p->id,
            'business_id' => (string) $p->business_id,
            'business_name' => (string) ($subscriptionNames[$p->business_id] ?? 'Unknown restaurant'),
            'amount_formatted' => $this->money((int) $p->amount_minor, (string) $p->currency),
            'submitted_at' => $p->submitted_at?->toIso8601String(),
        ])->values();

        return ApiResponse::success([
            'pending_subscription_payments' => ['count' => (clone $pendingSubscription)->count(), 'items' => $subscriptionItems],
            'pending_upgrade_requests' => ['count' => (clone $pendingUpgrades)->count(), 'items' => $upgradeItems],
            'open_issues' => BusinessIncident::whereNull('resolved_at')->count(),
            'pending_payments' => [
                'count' => (clone $pending)->count(),
                'items' => $items,
            ],
            'pending_wallet_topups' => [
                'count' => (clone $pendingTopUps)->count(),
                'items' => $topUpItems,
            ],
        ]);
    }

    private function money(int $minor, string $currency): string
    {
        $symbol = strtoupper($currency) === 'PKR' ? 'Rs.' : strtoupper($currency);

        return $symbol.' '.number_format($minor / 100, $minor % 100 === 0 ? 0 : 2);
    }
}
