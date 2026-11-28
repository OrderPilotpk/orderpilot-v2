<?php

namespace App\Domain\CommercialBilling;
use App\Support\LikeSearch;

use App\Models\Business;
use App\Models\CommercialPayment;
use App\Models\CommercialPaymentProof;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class CommercialPaymentReadService
{
    /** @param array<string, mixed> $filters */
    public function tenantPayments(Business $business, array $filters = []): LengthAwarePaginator
    {
        $query = CommercialPayment::withoutGlobalScopes()
            ->with(['allocations.statement', 'proof'])
            ->where('business_id', $business->id);
        $this->applyFilters($query, $filters);

        return $this->paginate($query, $filters, false);
    }

    /** @return array<string, mixed> */
    public function tenantPayment(Business $business, string $paymentId): array
    {
        $payment = CommercialPayment::withoutGlobalScopes()
            ->with(['allocations.statement', 'proof'])
            ->where('business_id', $business->id)
            ->findOrFail($paymentId);

        return $this->row($payment, false, true);
    }

    /** @param array<string, mixed> $filters */
    public function adminPayments(array $filters = []): LengthAwarePaginator
    {
        $query = CommercialPayment::withoutGlobalScopes()->with(['business', 'allocations.statement', 'proof']);
        $this->applyFilters($query, $filters);

        return $this->paginate($query, $filters, true);
    }

    /** @return array<string, mixed> */
    public function adminPayment(string $paymentId): array
    {
        $payment = CommercialPayment::withoutGlobalScopes()
            ->with(['business', 'allocations.statement', 'proof'])
            ->findOrFail($paymentId);

        return $this->row($payment, true, true);
    }

    /** @param array<string, mixed> $filters */
    private function applyFilters($query, array $filters): void
    {
        if (! empty($filters['business_id'])) {
            $query->where('business_id', $filters['business_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['payment_method'])) {
            $query->where('payment_method', $filters['payment_method']);
        }
        if (! empty($filters['submitted_from'])) {
            $query->where('submitted_at', '>=', $filters['submitted_from']);
        }
        if (! empty($filters['submitted_to'])) {
            $query->where('submitted_at', '<=', $filters['submitted_to']);
        }
        if (! empty($filters['search'])) {
            $term = LikeSearch::contains(strtolower($filters['search']));
            $query->where(function ($nested) use ($term): void {
                $nested->whereRaw("LOWER(commercial_payments.external_reference) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(CAST(commercial_payments.id AS TEXT)) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereHas('business', fn ($business) => $business->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$term]));
            });
        }
    }

    /** @param array<string, mixed> $filters */
    private function paginate($query, array $filters, bool $includeBusiness): LengthAwarePaginator
    {
        $page = $query->orderByDesc('submitted_at')->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 20))));
        $page->setCollection($page->getCollection()->map(fn (CommercialPayment $payment): array => $this->row($payment, $includeBusiness)));

        return $page;
    }

    /** @return array<string, mixed> */
    private function row(CommercialPayment $payment, bool $includeBusiness, bool $includeProof = false): array
    {
        $row = [
            'id' => $payment->id,
            'amount' => $this->money((int) $payment->amount_minor, $payment->currency),
            'currency' => $payment->currency,
            'payment_method' => $payment->payment_method,
            'external_reference' => $payment->external_reference,
            'status' => $payment->status,
            'submitted_at' => $payment->submitted_at?->toIso8601String(),
            'submitted_by_type' => $payment->submitted_by_type,
            'submitted_by_id' => $payment->submitted_by_id,
            'verified_at' => $payment->verified_at?->toIso8601String(),
            'verified_by_type' => $payment->verified_by_type,
            'verified_by_id' => $payment->verified_by_id,
            'rejected_at' => $payment->rejected_at?->toIso8601String(),
            'rejection_reason' => $payment->rejection_reason,
            'reversed_at' => $payment->reversed_at?->toIso8601String(),
            'reversal_reason' => $payment->reversal_reason,
            'notes' => $payment->notes,
            'has_proof' => $payment->proof !== null,
            'allocations' => $payment->allocations->map(fn ($allocation): array => [
                'id' => $allocation->id,
                'statement_id' => $allocation->business_billing_statement_id,
                'statement_number' => $allocation->statement?->statement_number,
                'amount' => $this->money((int) $allocation->amount_minor, $payment->currency),
                'created_at' => $allocation->created_at?->toIso8601String(),
            ])->values(),
        ];
        if ($includeProof) {
            $row['proof'] = $payment->proof ? $this->proof($payment->proof) : null;
        }
        if ($includeBusiness) {
            $row['business'] = ['id' => $payment->business?->id, 'name' => $payment->business?->name, 'slug' => $payment->business?->slug];
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function proof(CommercialPaymentProof $proof): array
    {
        return [
            'id' => $proof->id,
            'mime_type' => $proof->mime_type,
            'file_size_bytes' => $proof->file_size_bytes,
            'uploaded_at' => $proof->uploaded_at?->toIso8601String(),
            'original_name' => $proof->original_name,
        ];
    }

    /** @return array{minor: int, formatted: string, currency: string} */
    private function money(int $minor, ?string $currency): array
    {
        $currency = strtoupper($currency ?: 'PKR');

        return ['minor' => $minor, 'formatted' => ($currency === 'PKR' ? 'Rs. ' : $currency.' ').CommercialMoney::decimal($minor), 'currency' => $currency];
    }
}
