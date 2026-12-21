<?php

namespace App\Domain\CommercialBilling\Subscriptions\Payments;

use App\Models\Business;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionPaymentException;
use App\Models\SubscriptionRefund;
use App\Models\User;
use App\Models\WalletTopUp;

/**
 * The only place payments, exceptions and refunds are turned into API arrays. The proof's storage disk and path are never emitted;
 * only the owner-safe facts (type, size) and, for SuperAdmin, the checksum.
 */
final class PaymentPresenter
{
    /** @return array<string, mixed> */
    public function payment(SubscriptionPayment $p, bool $admin = false): array
    {
        $invoice = SubscriptionInvoice::query()->find($p->subscription_invoice_id);
        $row = [
            'id' => $p->id, 'invoice_id' => $p->subscription_invoice_id, 'invoice_number' => $invoice?->invoice_number,
            'amount_minor' => (int) $p->amount_minor, 'currency' => $p->currency, 'payment_method' => $p->payment_method, 'external_reference' => $p->external_reference,
            'status' => $p->status, 'accepted_plan_version_id' => $p->accepted_plan_version_id, 'accepted_amount_minor' => (int) $p->accepted_amount_minor,
            'accepted_at' => $p->accepted_at?->toIso8601String(), 'submitted_at' => $p->submitted_at?->toIso8601String(),
            'verified_at' => $p->verified_at?->toIso8601String(), 'rejected_at' => $p->rejected_at?->toIso8601String(), 'reject_reason' => $p->reject_reason,
            'reversed_at' => $p->reversed_at?->toIso8601String(), 'reverse_reason' => $p->reverse_reason,
            'proof' => $p->proof_mime === null ? null : ['mime_type' => $p->proof_mime, 'size_bytes' => (int) $p->proof_size],
            'created_at' => $p->created_at?->toIso8601String(),
            'activated_period' => $this->activatedPeriod($p),
            // A payment the SYSTEM rejected because its subscription could no longer be activated: its money is held in an exception.
            'rejection_code' => $p->status === SubscriptionPayment::REJECTED && $p->reject_reason === SubscriptionReconciliationService::SYSTEM_REJECT_REASON ? SubscriptionReconciliationService::SYSTEM_REJECT_REASON : null,
        ];
        if ($admin) {
            $row += [
                'business_id' => $p->business_id, 'business_name' => Business::withoutGlobalScopes()->whereKey($p->business_id)->value('name'),
                'reference_key' => $p->reference_key, 'submitted_by_id' => $p->submitted_by_id, 'submitted_by_name' => $this->name($p->submitted_by_id),
                'verified_by_id' => $p->verified_by_id, 'rejected_by_id' => $p->rejected_by_id, 'reversed_by_id' => $p->reversed_by_id,
                'verified_amount_minor' => $p->verified_amount_minor === null ? null : (int) $p->verified_amount_minor,
                'invoice_amount_minor' => $invoice === null ? null : (int) $invoice->amount_minor, 'invoice_status' => $invoice?->status, 'terms_changed' => $invoice === null ? null : (bool) $invoice->terms_changed,
            ];
            if ($row['proof'] !== null) {
                $row['proof']['sha256'] = $p->proof_sha256;
            }
            // QA-BILL-1: how many OTHER subscription payments or wallet top-ups (any restaurant, any status, rejected included) carry the same
            // screenshot, so the review can warn "seen before". SuperAdmin only.
            $row['proof_reused_count'] = $this->proofReuses($p);
            $row['proof_reused'] = $row['proof_reused_count'] > 0;
            $exception = $row['rejection_code'] === null ? null : SubscriptionPaymentException::query()->where('related_payment_id', $p->id)->where('kind', SubscriptionReconciliationService::KIND_NOT_ACTIVATABLE)->first();
            $row['exception'] = $exception === null ? null : ['id' => (string) $exception->id, 'status' => $exception->status, 'resolution' => $exception->resolution];
        }

        return $row;
    }

    /** The coverage a verified payment actually activated: `{period_id, starts_at, ends_at}`; null until verified, and after a reversal voids it. */
    private function activatedPeriod(SubscriptionPayment $p): ?array
    {
        if ($p->status !== SubscriptionPayment::VERIFIED) {
            return null;
        }
        $period = SubscriptionPeriod::query()->where('subscription_payment_id', $p->id)->whereNull('voided_at')->first();

        return $period === null ? null : ['period_id' => (string) $period->id, 'starts_at' => $period->starts_at->toIso8601String(), 'ends_at' => $period->ends_at->toIso8601String()];
    }

    /** @return array<string, mixed> */
    public function exception(SubscriptionPaymentException $e): array
    {
        $pending = $e->status === 'open' && $e->resolution === 'refunded_off_platform';
        [$method, $reference] = $e->refund_reference === null ? [null, null] : array_pad(explode(':', (string) $e->refund_reference, 2), 2, null);

        return [
            'id' => $e->id, 'business_id' => $e->business_id, 'kind' => $e->kind, 'amount_minor' => (int) $e->amount_minor, 'reference_key' => $e->reference_key,
            'related_invoice_id' => $e->related_invoice_id, 'related_payment_id' => $e->related_payment_id, 'status' => $e->status, 'resolution' => $e->resolution,
            'refund_method' => $method, 'refund_reference' => $reference, 'awaiting_second_administrator' => $pending, 'reason' => $e->reason,
            'created_by_id' => $e->created_by_id, 'resolved_by_id' => $e->resolved_by_id, 'confirmed_by_id' => $e->confirmed_by_id,
            'resolved_at' => $e->resolved_at?->toIso8601String(), 'created_at' => $e->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function refund(SubscriptionRefund $r): array
    {
        return [
            'id' => $r->id, 'business_id' => $r->business_id, 'subscription_payment_id' => $r->subscription_payment_id, 'exception_id' => $r->exception_id,
            'amount_minor' => (int) $r->amount_minor, 'currency' => $r->currency, 'bank_reference' => $r->bank_reference, 'reason' => $r->reason,
            'requested_by_id' => $r->requested_by_id, 'approved_by_id' => $r->approved_by_id, 'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    private function proofReuses(SubscriptionPayment $p): int
    {
        if ($p->proof_sha256 === null || $p->proof_sha256 === '') {
            return 0;
        }

        return SubscriptionPayment::query()->where('proof_sha256', $p->proof_sha256)->whereKeyNot($p->id)->count()
            + WalletTopUp::withoutGlobalScopes()->where('proof_sha256', $p->proof_sha256)->count();
    }

    private function name(?string $userId): ?string
    {
        return $userId === null ? null : User::query()->whereKey($userId)->value('name');
    }
}
