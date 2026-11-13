<?php

namespace App\Domain\CommercialBilling\Wallet;

use App\Models\Business;
use App\Models\RestaurantOrder;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** What the restaurant and the SuperAdmin are shown. Never exposes storage paths, hashes or other restaurants. */
final class WalletTopUpReadService
{
    public function __construct(private readonly WalletService $wallet, private readonly WalletTopUpPolicy $policy) {}

    /** @return array<string, mixed> */
    public function overview(Business $business): array
    {
        return [
            'wallet' => $this->wallet->summary((string) $business->id),
            'minimum_topup_minor' => $this->policy->minimumMinor((string) $business->id),
            'payment_methods' => $this->policy->availableMethods(),
            'pending_topups' => WalletTopUp::withoutGlobalScopes()->where('business_id', $business->id)->where('status', WalletTopUp::STATUS_PENDING)->count(),
        ];
    }

    public function tenantTopUps(Business $business, int $perPage = 20): LengthAwarePaginator
    {
        return WalletTopUp::withoutGlobalScopes()->where('business_id', $business->id)->orderByDesc('submitted_at')
            ->paginate($perPage)->through(fn (WalletTopUp $topUp): array => $this->present($topUp));
    }

    /** @return array<string, mixed> */
    public function tenantTopUp(Business $business, string $id): array
    {
        return $this->present($this->tenantModel($business, $id));
    }

    public function tenantModel(Business $business, string $id): WalletTopUp
    {
        return WalletTopUp::withoutGlobalScopes()->where('business_id', $business->id)->findOrFail($id);
    }

    /** Ledger filters for the restaurant's Transactions view (Phase 8). Unknown kinds are rejected by the controller. */
    public const TENANT_KINDS = ['all', 'commissions', 'topups', 'holds', 'addons'];

    /**
     * The restaurant's own ledger, newest first, optionally one kind of entry. Adds the restaurant's own references (order number,
     * top-up reference, the entry a reversal undoes) so each row can be explained; nothing about any other restaurant.
     */
    public function tenantTransactions(Business $business, int $perPage = 30, string $kind = 'all'): LengthAwarePaginator
    {
        $query = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id);
        match ($kind) {
            'commissions' => $query->where('source_type', WalletService::SOURCE_ORDER)->whereIn('type', [WalletTransaction::TYPE_DEBIT, WalletTransaction::TYPE_REVERSAL]),
            'topups' => $query->where('source_type', WalletService::SOURCE_TOPUP),
            'holds' => $query->where('source_type', WalletService::SOURCE_ORDER)->whereIn('type', [WalletTransaction::TYPE_RESERVATION, WalletTransaction::TYPE_ADJUSTMENT, WalletTransaction::TYPE_RELEASE]),
            'addons' => $query->where('source_type', WalletService::SOURCE_ADDON),
            default => null,
        };
        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);

        $rows = $page->getCollection();
        $orderIds = $rows->where('source_type', WalletService::SOURCE_ORDER)->pluck('source_id')->unique()->all();
        $topUpIds = $rows->where('source_type', WalletService::SOURCE_TOPUP)->pluck('source_id')->unique()->all();
        $orderNumbers = $orderIds === [] ? [] : RestaurantOrder::withoutGlobalScopes()->where('business_id', $business->id)->whereIn('id', $orderIds)->pluck('order_number', 'id')->all();
        $topUpReferences = $topUpIds === [] ? [] : WalletTopUp::withoutGlobalScopes()->where('business_id', $business->id)->whereIn('id', $topUpIds)->pluck('reference', 'id')->all();

        return $page->through(fn (WalletTransaction $transaction): array => [
            'id' => (string) $transaction->id,
            'type' => $transaction->type,
            'amount_minor' => (int) $transaction->amount_minor,
            'balance_delta_minor' => (int) $transaction->balance_delta_minor,
            'reserved_delta_minor' => (int) $transaction->reserved_delta_minor,
            'balance_after_minor' => (int) $transaction->balance_after_minor,
            'currency' => $transaction->currency,
            'source_type' => $transaction->source_type,
            'source_id' => $transaction->source_id,
            'order_number' => $transaction->source_type === WalletService::SOURCE_ORDER ? ($orderNumbers[$transaction->source_id] ?? null) : null,
            'reference' => $transaction->source_type === WalletService::SOURCE_TOPUP ? ($topUpReferences[$transaction->source_id] ?? null) : null,
            'reverses_transaction_id' => $transaction->reverses_transaction_id,
            'reason' => $transaction->reason,
            'created_at' => $transaction->created_at?->toIso8601String(),
        ]);
    }

    /**
     * One restaurant's ledger for the SuperAdmin, newest first. Strictly scoped to the given restaurant. Adds the human
     * reference (order number or top-up reference) so the row can be traced; exposes no customer data or proof details.
     */
    public function adminTransactions(Business $business, int $perPage = 30): LengthAwarePaginator
    {
        $page = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);

        $rows = $page->getCollection();
        $orderIds = $rows->where('source_type', WalletService::SOURCE_ORDER)->pluck('source_id')->unique()->all();
        $topUpIds = $rows->where('source_type', WalletService::SOURCE_TOPUP)->pluck('source_id')->unique()->all();
        $orderNumbers = $orderIds === [] ? [] : RestaurantOrder::withoutGlobalScopes()->where('business_id', $business->id)->whereIn('id', $orderIds)->pluck('order_number', 'id')->all();
        $topUpReferences = $topUpIds === [] ? [] : WalletTopUp::withoutGlobalScopes()->where('business_id', $business->id)->whereIn('id', $topUpIds)->pluck('reference', 'id')->all();

        return $page->through(fn (WalletTransaction $transaction): array => [
            'id' => (string) $transaction->id,
            'type' => $transaction->type,
            'amount_minor' => (int) $transaction->amount_minor,
            'balance_delta_minor' => (int) $transaction->balance_delta_minor,
            'reserved_delta_minor' => (int) $transaction->reserved_delta_minor,
            'balance_after_minor' => (int) $transaction->balance_after_minor,
            'currency' => $transaction->currency,
            'source_type' => $transaction->source_type,
            'source_id' => $transaction->source_id,
            'order_number' => $transaction->source_type === WalletService::SOURCE_ORDER ? ($orderNumbers[$transaction->source_id] ?? null) : null,
            'reference' => $transaction->source_type === WalletService::SOURCE_TOPUP ? ($topUpReferences[$transaction->source_id] ?? null) : null,
            'reverses_transaction_id' => $transaction->reverses_transaction_id,
            'reason' => $transaction->reason,
            'created_at' => $transaction->created_at?->toIso8601String(),
        ]);
    }

    /** @param array<string, mixed> $filters */
    public function adminTopUps(array $filters): LengthAwarePaginator
    {
        $query = WalletTopUp::withoutGlobalScopes()->with(['business' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'name')]);
        if (! empty($filters['business_id'])) {
            $query->where('business_id', $filters['business_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['payment_method'])) {
            $query->where('payment_method', $filters['payment_method']);
        }
        if (! empty($filters['search'])) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $filters['search']).'%';
            $query->where('reference', 'like', $term);
        }

        return $query->orderByRaw("case when status = 'pending_verification' then 0 else 1 end")->orderByDesc('submitted_at')
            ->paginate((int) ($filters['per_page'] ?? 20))->through(fn (WalletTopUp $topUp): array => $this->present($topUp, true));
    }

    /** @return array<string, mixed> */
    public function adminTopUp(string $id): array
    {
        return $this->present(WalletTopUp::withoutGlobalScopes()->with(['business' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'name')])->findOrFail($id), true);
    }

    /** @return array<string, mixed> */
    private function present(WalletTopUp $topUp, bool $admin = false): array
    {
        $data = [
            'id' => (string) $topUp->id,
            'amount_minor' => (int) $topUp->amount_minor,
            'currency' => $topUp->currency,
            'payment_method' => $topUp->payment_method,
            'reference' => $topUp->reference,
            'status' => $topUp->status,
            'notes' => $topUp->notes,
            'has_proof' => trim((string) $topUp->proof_path) !== '' && trim((string) $topUp->proof_disk) !== '',
            'proof_mime_type' => $topUp->proof_mime_type,
            'submitted_at' => $topUp->submitted_at?->toIso8601String(),
            'verified_at' => $topUp->verified_at?->toIso8601String(),
            'rejected_at' => $topUp->rejected_at?->toIso8601String(),
            'rejection_reason' => $topUp->rejection_reason,
            'reversed_at' => $topUp->reversed_at?->toIso8601String(),
            'reversal_reason' => $topUp->reversal_reason,
        ];
        if ($admin) {
            $data['business_id'] = (string) $topUp->business_id;
            $data['business_name'] = (string) ($topUp->business?->name ?? '');
            $data['minimum_applied_minor'] = (int) $topUp->minimum_applied_minor;
            $data['submitted_by_id'] = (string) $topUp->submitted_by_id;
            $data['verified_by_id'] = $topUp->verified_by_id;
            $data['wallet_transaction_id'] = $topUp->wallet_transaction_id;
        }

        return $data;
    }
}
