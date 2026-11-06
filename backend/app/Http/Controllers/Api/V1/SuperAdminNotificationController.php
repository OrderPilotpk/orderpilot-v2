<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CommercialPayment;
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

        return ApiResponse::success([
            'open_issues' => \App\Models\BusinessIncident::whereNull('resolved_at')->count(),
            'pending_payments' => [
                'count' => (clone $pending)->count(),
                'items' => $items,
            ],
        ]);
    }

    private function money(int $minor, string $currency): string
    {
        $symbol = strtoupper($currency) === 'PKR' ? 'Rs.' : strtoupper($currency);

        return $symbol.' '.number_format($minor / 100, $minor % 100 === 0 ? 0 : 2);
    }
}
