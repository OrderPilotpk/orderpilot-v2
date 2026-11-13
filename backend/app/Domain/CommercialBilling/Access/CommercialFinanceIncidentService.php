<?php

namespace App\Domain\CommercialBilling\Access;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialAuditService;
use App\Models\BusinessWallet;
use App\Models\CommercialFinanceIncident;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * SuperAdmin finance incidents (Phase 7, contract W-5d). First kind: a negative wallet balance, which only a reversal can cause
 * (a reversed top-up whose money was already spent, D5).
 *
 * - Opened once per episode: at most one uncleared incident per restaurant and kind (partial unique index), so retries,
 *   parallel reversals and the scheduler never open a second one.
 * - Cleared (a fact, not a decision) when the balance is back at zero or above, by whatever verified money did it.
 * - Resolved only by a SuperAdmin, with a reason, audited. Resolving moves no money.
 *
 * Nothing here charges, holds or debits anything: there is no automatic recovery of the debt. The negative balance simply
 * keeps available funds below every positive hold until verified money covers it (W-5b), and is shown to OrderPilot staff.
 */
final class CommercialFinanceIncidentService
{
    public function __construct(private readonly CommercialAuditService $audit) {}

    /**
     * Opens or clears the negative-balance incident of a restaurant to match its wallet now. The caller serializes calls of
     * one restaurant (CommercialAccessLifecycle::reconcile holds the restaurant's access state row lock).
     */
    public function syncNegativeBalance(string $businessId, ?string $walletTransactionId = null): ?CommercialFinanceIncident
    {
        $balance = BusinessWallet::withoutGlobalScopes()->where('business_id', $businessId)->value('balance_minor');
        if ($balance === null) {
            return null;
        }
        $balance = (int) $balance;
        $open = $this->uncleared($businessId);

        if ($balance < 0 && $open === null) {
            $transactionId = $walletTransactionId ?? $this->latestNegativeTransactionId($businessId);
            try {
                // A savepoint: on PostgreSQL a unique violation here must not abort the caller's transaction.
                $incident = DB::transaction(fn () => CommercialFinanceIncident::query()->create([
                    'business_id' => $businessId, 'kind' => CommercialFinanceIncident::KIND_NEGATIVE_BALANCE,
                    'opening_balance_minor' => $balance, 'opening_wallet_transaction_id' => $transactionId, 'opened_at' => now(),
                ]));
            } catch (QueryException $exception) {
                if (! $this->isUniqueViolation($exception)) {
                    throw $exception;
                }

                return $this->uncleared($businessId);
            }
            $this->audit->record($businessId, 'finance_incident_opened', $incident, 'system', null, null, null, null,
                ['kind' => $incident->kind, 'balance_minor' => $balance, 'wallet_transaction_id' => $transactionId]);

            return $incident;
        }

        if ($balance >= 0 && $open !== null) {
            $open->update(['cleared_at' => now(), 'clearing_balance_minor' => $balance, 'clearing_wallet_transaction_id' => $walletTransactionId]);
            $this->audit->record($businessId, 'finance_incident_cleared', $open, 'system', null, null, null,
                ['status' => 'open'], ['status' => $open->status(), 'balance_minor' => $balance, 'wallet_transaction_id' => $walletTransactionId]);
        }

        return $open;
    }

    /**
     * A SuperAdmin closes an incident with a reason (3..500 characters). Repeating the same resolution replays it; a
     * different resolution of an already resolved incident is refused. Moves no money.
     *
     * @return array{incident: CommercialFinanceIncident, replayed: bool}
     */
    public function resolve(string $incidentId, string $reason, string $actorId): array
    {
        $actor = User::query()->find($actorId);
        if (! $actor || ! $actor->is_superadmin) {
            throw new CommercialAccountingException('FINANCE_INCIDENT_FORBIDDEN: Only a SuperAdmin can resolve a finance incident.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new CommercialAccountingException('FINANCE_INCIDENT_REASON_REQUIRED: A reason of 3 to 500 characters is required.');
        }

        return DB::transaction(function () use ($incidentId, $reason, $actorId): array {
            $incident = CommercialFinanceIncident::query()->lockForUpdate()->find($incidentId);
            if (! $incident) {
                throw new CommercialAccountingException('FINANCE_INCIDENT_NOT_FOUND: No such finance incident.');
            }
            if ($incident->resolved_at !== null) {
                if ((string) $incident->resolved_by_id === $actorId && $incident->resolution_reason === $reason) {
                    return ['incident' => $incident, 'replayed' => true];
                }
                throw new CommercialAccountingException('FINANCE_INCIDENT_ALREADY_RESOLVED: This finance incident was already resolved.');
            }
            $before = $incident->status();
            $incident->update(['resolved_at' => now(), 'resolved_by_id' => $actorId, 'resolution_reason' => $reason]);
            $this->audit->record((string) $incident->business_id, 'finance_incident_resolved', $incident, 'user', $actorId, $reason, null,
                ['status' => $before], ['status' => $incident->status()]);

            return ['incident' => $incident->refresh(), 'replayed' => false];
        });
    }

    private function uncleared(string $businessId): ?CommercialFinanceIncident
    {
        return CommercialFinanceIncident::query()->where('business_id', $businessId)
            ->where('kind', CommercialFinanceIncident::KIND_NEGATIVE_BALANCE)->whereNull('cleared_at')->first();
    }

    private function latestNegativeTransactionId(string $businessId): ?string
    {
        $id = WalletTransaction::withoutGlobalScopes()->where('business_id', $businessId)->where('balance_after_minor', '<', 0)
            ->orderByDesc('created_at')->value('id');

        return $id !== null ? (string) $id : null;
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return in_array((string) $exception->getCode(), ['23000', '23505'], true)
            || str_contains(strtolower($exception->getMessage()), 'unique');
    }
}
