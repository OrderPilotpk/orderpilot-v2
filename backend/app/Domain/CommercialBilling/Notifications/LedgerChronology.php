<?php

namespace App\Domain\CommercialBilling\Notifications;

use Illuminate\Support\Facades\DB;

/**
 * Read-only chronological reading of one restaurant's wallet ledger. `wallet_transactions.created_at` has second precision and the
 * table has no sequence, and a UUID is NOT chronology, so rows of the SAME second are ordered only by the evidence the ledger
 * itself carries: every row records the balance and held funds before it (after - delta) and after it, so a valid order is a chain
 * in which each row starts exactly where the previous one ended. The chain is anchored at the end by the wallet's current state
 * (which the ledger must reconcile with) and walked backwards, second by second.
 *
 * A second whose rows admit more than one valid order is returned with ALL of them; the caller proceeds only if every order
 * gives the same outcome and otherwise fails closed (LedgerOrderUnresolved). A second with no valid order, or a ledger that does
 * not end at the wallet's state, also fails closed. Nothing here writes.
 */
final class LedgerChronology
{
    public const MAX_ORDERINGS_PER_SECOND = 24;

    /**
     * Rows of one second, as every chain ending at $end (balance, reserved), each ascending. Empty when none is consistent;
     * null when there are more than MAX_ORDERINGS_PER_SECOND (too ambiguous to enumerate).
     *
     * @param  list<object>  $rows
     * @param  array{0: int, 1: int}  $end
     * @return list<list<object>>|null
     */
    public static function orderingsEndingAt(array $rows, array $end): ?array
    {
        $found = [];
        $overflow = false;
        $walk = function (array $remaining, array $state, array $suffix) use (&$walk, &$found, &$overflow): void {
            if ($overflow) {
                return;
            }
            if ($remaining === []) {
                if (count($found) >= self::MAX_ORDERINGS_PER_SECOND) {
                    $overflow = true;

                    return;
                }
                $found[] = array_reverse($suffix);

                return;
            }
            foreach ($remaining as $i => $row) {
                if ((int) $row->balance_after_minor === $state[0] && (int) $row->reserved_after_minor === $state[1]) {
                    $rest = $remaining;
                    unset($rest[$i]);
                    $walk($rest, [(int) $row->balance_after_minor - (int) $row->balance_delta_minor, (int) $row->reserved_after_minor - (int) $row->reserved_delta_minor], [...$suffix, $row]);
                }
            }
        };
        $walk(array_values($rows), $end, []);

        return $overflow ? null : $found;
    }

    /**
     * The ledger from the newest second backwards, grouped by second, each group with all its valid orders. Stops after the
     * group for which $stop returns true (that group is included), or at the oldest row, or below $minCreatedAt.
     *
     * @param  (callable(array{at: string, orderings: list<list<object>>, end: array{0: int, 1: int}}): bool)|null  $stop
     * @return list<array{at: string, orderings: list<list<object>>, end: array{0: int, 1: int}}> newest group first
     */
    public static function groupsDescending(string $businessId, ?string $minCreatedAt = null, ?callable $stop = null): array
    {
        $wallet = DB::table('business_wallets')->where('business_id', $businessId)->first();
        if ($wallet === null) {
            return [];
        }
        $end = [(int) $wallet->balance_minor, (int) $wallet->reserved_minor];
        $query = DB::table('wallet_transactions as t')->leftJoin('wallet_transactions as o', 'o.id', '=', 't.reverses_transaction_id')
            ->where('t.business_id', $businessId)
            ->select('t.id', 't.created_at', 't.type', 't.source_type', 't.reverses_transaction_id', 't.balance_delta_minor', 't.reserved_delta_minor', 't.balance_after_minor', 't.reserved_after_minor', 'o.type as orig_type')
            ->orderByDesc('t.created_at');
        if ($minCreatedAt !== null) {
            $query->where('t.created_at', '>=', $minCreatedAt);
        }

        $groups = [];
        $current = [];
        $currentAt = null;
        $flush = function () use (&$groups, &$current, &$currentAt, &$end, $businessId, $stop): bool {
            $orderings = self::orderingsEndingAt($current, $end);
            if ($orderings === null || $orderings === []) {
                throw new LedgerOrderUnresolved("The wallet ledger of restaurant {$businessId} has no unique chronological order at {$currentAt}.");
            }
            $group = ['at' => (string) $currentAt, 'orderings' => $orderings, 'end' => $end];
            $groups[] = $group;
            $first = $orderings[0][0];
            $end = [(int) $first->balance_after_minor - (int) $first->balance_delta_minor, (int) $first->reserved_after_minor - (int) $first->reserved_delta_minor];
            $current = [];

            return $stop !== null && $stop($group);
        };
        $stopped = false;
        foreach ($query->cursor() as $row) {
            if ($currentAt !== null && (string) $row->created_at !== $currentAt && $flush()) {
                $stopped = true;
                break;
            }
            $currentAt = (string) $row->created_at;
            $current[] = $row;
        }
        if (! $stopped && $current !== []) {
            $flush();
        }
        // The oldest group read must start from a state the ledger can explain: from the beginning of the ledger it is (0, 0).
        if (! $stopped && $minCreatedAt === null && $groups !== [] && $end !== [0, 0]) {
            throw new LedgerOrderUnresolved("The wallet ledger of restaurant {$businessId} does not reconcile from zero.");
        }

        return $groups;
    }
}
