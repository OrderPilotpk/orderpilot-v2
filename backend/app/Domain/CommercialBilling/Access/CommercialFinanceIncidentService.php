<?php

namespace App\Domain\CommercialBilling\Access;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialAuditService;
use App\Models\BusinessWallet;
use App\Models\CommercialFinanceIncident;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * SuperAdmin finance incidents (Phase 7, contract W-5d / §11a L-9). First kind: a negative wallet balance, which only a
 * reversal can cause (a reversed top-up whose money was already spent, D5).
 *
 * - Opened once per episode: at most one uncleared incident per restaurant and kind (partial unique index), so retries,
 *   parallel reversals and the scheduler never open a second one.
 * - Attribution comes from the LEDGER, not from whichever callback happens to run: the opening transaction is the one that
 *   took the balance from zero-or-above to below zero (its own previous balance = balance_after − balance_delta, so no row
 *   ordering is needed), the clearing transaction the one that brought it back. A transaction id reported by the caller is
 *   only recorded, with whether it matched. If the ledger cannot single out the transaction (several crossings within one
 *   second; timestamps have second precision), the cause is `unresolved` and no transaction is named. Never guessed.
 * - Acknowledged (optional) by a SuperAdmin while the debt remains: a note, audited; the incident stays outstanding.
 * - Cleared (a fact) when the balance is back at zero or above. Resolved only by a SuperAdmin, with a reason, and ONLY after
 *   clearance (409 FINANCE_INCIDENT_NOT_CLEARED before), so an outstanding debt never leaves SuperAdmin's queue.
 *
 * Nothing here charges, holds or debits anything: there is no automatic recovery of the debt.
 */
final class CommercialFinanceIncidentService
{
    public function __construct(private readonly CommercialAuditService $audit) {}

    /**
     * Opens or clears the negative-balance incident of a restaurant to match its wallet now. The caller serializes calls of
     * one restaurant (CommercialAccessLifecycle::reconcile holds the restaurant's access state row lock); the incident row is
     * locked too, so a concurrent acknowledgement or resolution is ordered with the clearing.
     */
    public function syncNegativeBalance(string $businessId, ?string $reportedTransactionId = null): ?CommercialFinanceIncident
    {
        $balance = BusinessWallet::withoutGlobalScopes()->where('business_id', $businessId)->value('balance_minor');
        if ($balance === null) {
            return null;
        }
        $balance = (int) $balance;
        $open = $this->uncleared($businessId, lock: true);

        if ($balance < 0 && $open === null) {
            [$cause, $transaction] = $this->crossing($businessId, below: true);
            try {
                // A savepoint: on PostgreSQL a unique violation here must not abort the caller's transaction.
                $incident = DB::transaction(fn () => CommercialFinanceIncident::query()->create([
                    'business_id' => $businessId, 'kind' => CommercialFinanceIncident::KIND_NEGATIVE_BALANCE,
                    'opening_balance_minor' => $transaction ? (int) $transaction->balance_after_minor : $balance,
                    'opening_wallet_transaction_id' => $transaction?->id, 'opening_cause' => $cause,
                    'detected_balance_minor' => $balance, 'opened_at' => now(),
                ]));
            } catch (QueryException $exception) {
                if (! $this->isUniqueViolation($exception)) {
                    throw $exception;
                }

                return $this->uncleared($businessId);
            }
            $this->audit->record($businessId, 'finance_incident_opened', $incident, 'system', null, null, null, null, [
                'kind' => $incident->kind, 'cause' => $cause, 'wallet_transaction_id' => $transaction?->id, 'detected_balance_minor' => $balance,
                'reported_wallet_transaction_id' => $reportedTransactionId, 'reported_matches' => $reportedTransactionId !== null && $reportedTransactionId === $transaction?->id,
            ]);

            return $incident;
        }

        if ($balance >= 0 && $open !== null) {
            [$cause, $transaction] = $this->crossing($businessId, below: false);
            $open->update([
                'cleared_at' => now(), 'clearing_balance_minor' => $balance,
                'clearing_wallet_transaction_id' => $transaction?->id, 'clearing_cause' => $cause,
            ]);
            $this->audit->record($businessId, 'finance_incident_cleared', $open, 'system', null, null, null, ['status' => 'outstanding'], [
                'status' => $open->status(), 'balance_minor' => $balance, 'cause' => $cause, 'wallet_transaction_id' => $transaction?->id,
                'reported_wallet_transaction_id' => $reportedTransactionId, 'reported_matches' => $reportedTransactionId !== null && $reportedTransactionId === $transaction?->id,
            ]);
        }

        return $open;
    }

    /**
     * A SuperAdmin notes an outstanding incident (3..500 characters) while the debt remains. It stays outstanding and in the
     * queue. Repeating the same acknowledgement replays it; a different one, or acknowledging a cleared incident, is refused.
     *
     * @return array{incident: CommercialFinanceIncident, replayed: bool}
     */
    public function acknowledge(string $incidentId, string $note, string $actorId): array
    {
        $this->assertSuperAdmin($actorId);
        $note = $this->assertText($note);

        return DB::transaction(function () use ($incidentId, $note, $actorId): array {
            $incident = $this->lockedIncident($incidentId);
            if ($incident->acknowledged_at !== null && (string) $incident->acknowledged_by_id === $actorId && $incident->acknowledgement_note === $note) {
                return ['incident' => $incident, 'replayed' => true];
            }
            if ($incident->cleared_at !== null) {
                throw new CommercialAccountingException('FINANCE_INCIDENT_ALREADY_CLEARED: The wallet is no longer negative; resolve the incident instead.');
            }
            if ($incident->acknowledged_at !== null) {
                throw new CommercialAccountingException('FINANCE_INCIDENT_ALREADY_ACKNOWLEDGED: This finance incident was already acknowledged.');
            }
            $incident->update(['acknowledged_at' => now(), 'acknowledged_by_id' => $actorId, 'acknowledgement_note' => $note]);
            $this->audit->record((string) $incident->business_id, 'finance_incident_acknowledged', $incident, 'user', $actorId, $note, null,
                ['status' => 'open'], ['status' => $incident->status()]);

            return ['incident' => $incident->refresh(), 'replayed' => false];
        });
    }

    /**
     * A SuperAdmin closes a CLEARED incident with a reason (3..500 characters). Refused while the wallet is still negative
     * (FINANCE_INCIDENT_NOT_CLEARED). Repeating the same resolution replays it; a different one is refused. Moves no money.
     *
     * @return array{incident: CommercialFinanceIncident, replayed: bool}
     */
    public function resolve(string $incidentId, string $reason, string $actorId): array
    {
        $this->assertSuperAdmin($actorId);
        $reason = $this->assertText($reason);

        return DB::transaction(function () use ($incidentId, $reason, $actorId): array {
            $incident = $this->lockedIncident($incidentId);
            if ($incident->resolved_at !== null) {
                if ((string) $incident->resolved_by_id === $actorId && $incident->resolution_reason === $reason) {
                    return ['incident' => $incident, 'replayed' => true];
                }
                throw new CommercialAccountingException('FINANCE_INCIDENT_ALREADY_RESOLVED: This finance incident was already resolved.');
            }
            if ($incident->cleared_at === null) {
                throw new CommercialAccountingException('FINANCE_INCIDENT_NOT_CLEARED: The wallet is still negative. Acknowledge the incident; it can be resolved once the balance is back at zero or above.');
            }
            $incident->update(['resolved_at' => now(), 'resolved_by_id' => $actorId, 'resolution_reason' => $reason]);
            $this->audit->record((string) $incident->business_id, 'finance_incident_resolved', $incident, 'user', $actorId, $reason, null,
                ['status' => 'cleared'], ['status' => $incident->status()]);

            return ['incident' => $incident->refresh(), 'replayed' => false];
        });
    }

    // --------------------------------------------------------------------------------------------------------------

    /**
     * The ledger row that crossed zero most recently, in the given direction: below (balance ≥ 0 → < 0) or back (< 0 → ≥ 0).
     * Each row carries its own previous balance (balance_after − balance_delta), so a crossing is a fact of the row itself.
     * Only the choice between crossings needs time; rows have second precision, so a tie at the latest second, or an
     * opposite crossing later than it (which would contradict the current balance), makes the cause `unresolved`.
     *
     * @return array{0: string, 1: ?WalletTransaction}
     */
    private function crossing(string $businessId, bool $below): array
    {
        $query = fn (bool $down): Builder => WalletTransaction::withoutGlobalScopes()->where('business_id', $businessId)
            ->where('balance_after_minor', $down ? '<' : '>=', 0)
            ->whereRaw('(balance_after_minor - balance_delta_minor) '.($down ? '>=' : '<').' 0');

        $latest = $query($below)->max('created_at');
        if ($latest === null) {
            return [CommercialFinanceIncident::CAUSE_UNRESOLVED, null];
        }
        $candidates = $query($below)->where('created_at', $latest)->limit(2)->get();
        $opposite = $query(! $below)->max('created_at');
        if ($candidates->count() !== 1 || ($opposite !== null && Carbon::parse($opposite)->greaterThan(Carbon::parse($latest)))) {
            return [CommercialFinanceIncident::CAUSE_UNRESOLVED, null];
        }

        return [CommercialFinanceIncident::CAUSE_IDENTIFIED, $candidates->first()];
    }

    private function uncleared(string $businessId, bool $lock = false): ?CommercialFinanceIncident
    {
        $query = CommercialFinanceIncident::query()->where('business_id', $businessId)
            ->where('kind', CommercialFinanceIncident::KIND_NEGATIVE_BALANCE)->whereNull('cleared_at');

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    private function lockedIncident(string $incidentId): CommercialFinanceIncident
    {
        $incident = CommercialFinanceIncident::query()->lockForUpdate()->find($incidentId);
        if (! $incident) {
            throw new CommercialAccountingException('FINANCE_INCIDENT_NOT_FOUND: No such finance incident.');
        }

        return $incident;
    }

    private function assertSuperAdmin(string $actorId): void
    {
        $actor = User::query()->find($actorId);
        if (! $actor || ! $actor->is_superadmin) {
            throw new CommercialAccountingException('FINANCE_INCIDENT_FORBIDDEN: Only a SuperAdmin can acknowledge or resolve a finance incident.');
        }
    }

    private function assertText(string $text): string
    {
        $text = trim($text);
        if (mb_strlen($text) < 3 || mb_strlen($text) > 500) {
            throw new CommercialAccountingException('FINANCE_INCIDENT_REASON_REQUIRED: A reason of 3 to 500 characters is required.');
        }

        return $text;
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return in_array((string) $exception->getCode(), ['23000', '23505'], true)
            || str_contains(strtolower($exception->getMessage()), 'unique');
    }
}
