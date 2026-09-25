<?php

namespace App\Domain\AI\Accounting;

use App\Domain\AI\Pricing\DecimalMath;
use App\Models\AiProviderCall;
use App\Models\AiSpendReservation;
use Illuminate\Support\Facades\DB;

class AiSpendReservationSettlementService
{
    public function __construct(private readonly BusinessAiBillingAccountService $accounts) {}

    public function settleForProviderCall(AiProviderCall $call): void
    {
        if (! $call->spend_reservation_id) {
            return;
        }
        DB::transaction(function () use ($call) {
            $reservation = AiSpendReservation::query()->whereKey($call->spend_reservation_id)->lockForUpdate()->first();
            if (! $reservation || $reservation->status !== AiSpendReservation::STATUS_ACTIVE) {
                return;
            }
            if (in_array($call->financial_status, ['unresolved_fx', 'unresolved_fee', 'pending'], true)) {
                return;
            }
            $amount = $call->financial_status === 'calculated' && $call->billable_ai_total_pkr !== null
                ? (string) $call->billable_ai_total_pkr : '0.000000000000';
            $reservation->forceFill([
                'status' => $call->financial_status === 'calculated' ? AiSpendReservation::STATUS_SETTLED : AiSpendReservation::STATUS_RELEASED,
                'actual_billable_amount_pkr' => DecimalMath::normalize($amount),
                'settled_at' => $call->financial_status === 'calculated' ? now() : null,
                'released_at' => $call->financial_status === 'calculated' ? null : now(),
            ])->save();
        });
        $this->accounts->syncThresholdEvents($this->accounts->snapshot($call->business_id));
    }
}
