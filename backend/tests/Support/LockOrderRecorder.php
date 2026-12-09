<?php

namespace Tests\Support;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;

/**
 * Test-only lock-order recorder for the monthly billing flows (spec §17; docs/billing/LOCK_ORDER_VERIFICATION.md).
 *
 * It listens to the connection (`DB::listen` plus the transaction events), splits the statements into top-level transactions and
 * classifies every statement that takes a lock that can block another transaction:
 *   - `select ... for update` on a monthly table (explicit row locks);
 *   - `update` of a monthly row that no earlier statement of the same transaction locked (an implicit row lock: it is judged exactly like an
 *     explicit lock, so "updated a row it never locked" is visible and ordered too);
 *   - `pg_advisory_xact_lock` (the bank-reference lock).
 * Each lock gets a rank in the global order business(0) -> reference(1) -> subscription(2) -> invoice(3) -> payment(4) ->
 * exception/grant(5) -> invoice counter(6, a leaf). A transaction is valid when its NEW acquisitions never go down in rank. Re-locking a
 * row the same transaction already holds (same table and key) is re-entrant and not an acquisition. A lock on a table the recorder does not
 * know is reported as a violation, so a new lock cannot slip in unclassified.
 *
 * Limits (documented): it sees statements of the process it runs in (the stress workers each run one); implicit foreign-key key-share locks
 * taken by INSERTs are not modelled (they only conflict with `for update` on the parent row, which this order already sequences, and the
 * stress run asserts zero PostgreSQL deadlocks as the end-to-end check); a multi-row lock (e.g. every open invoice of a subscription) is
 * one acquisition whose individual row order is checked separately by the `order by id` the code adds.
 */
final class LockOrderRecorder
{
    public const RANK = ['business' => 0, 'reference' => 1, 'subscription' => 2, 'invoice' => 3, 'payment' => 4, 'exception' => 5, 'grant' => 5, 'counter' => 6];

    private const TABLES = [
        'businesses' => 'business', 'business_subscriptions' => 'subscription', 'subscription_invoices' => 'invoice', 'subscription_payments' => 'payment',
        'subscription_payment_exceptions' => 'exception', 'business_feature_grants' => 'grant', 'subscription_invoice_counters' => 'counter',
    ];

    /** @var list<array{locks: list<array{class: string, table: ?string, kind: string}>, violations: list<string>, committed: bool}> */
    private array $transactions = [];

    private ?int $open = null;

    private bool $listening = false;

    /** @var array<string, array<string, true>> per open transaction: table => key signatures locked by a single-row lock */
    private array $rowKeys = [];

    /** @var array<string, true> tables with a multi-row lock in the open transaction */
    private array $setLocked = [];

    /** @var ?string table whose rows the Eloquent `retrieved` events following a `for update` select are locked rows */
    private ?string $collecting = null;

    private int $collected = 0;

    private bool $collectingSingle = false;

    private int $newRows = 0;

    /** @var ?array{0: int, 1: int, 2: int} a set lock judged out of order until its rows are known: [transaction, violation, lock] */
    private ?array $pending = null;

    private int $maxRank = -1;

    private string $maxClass = '';

    public function start(): void
    {
        if ($this->listening) {
            return;
        }
        $this->listening = true;
        DB::listen(function (QueryExecuted $query): void {
            if ($this->listening) {
                $this->onQuery($query);
            }
        });
        $events = DB::getEventDispatcher();
        $events->listen('eloquent.retrieved: *', function (string $name, array $payload): void {
            if ($this->listening && $this->open !== null && $this->collecting !== null) {
                $model = $payload[0] ?? null;
                if ($model !== null && $model->getTable() === $this->collecting) {
                    $key = (string) $model->getKey();
                    if (! isset($this->rowKeys[$this->collecting][$key])) {
                        $this->newRows++;
                    }
                    $this->rowKeys[$this->collecting][$key] = true;
                    $this->collected++;
                }
            }
        });
        $events->listen(TransactionBeginning::class, function (TransactionBeginning $e): void {
            if ($this->listening && $e->connection->transactionLevel() === 1) {
                $this->open = count($this->transactions);
                $this->transactions[] = ['locks' => [], 'violations' => [], 'committed' => false];
                $this->rowKeys = [];
                $this->setLocked = [];
                $this->maxRank = -1;
                $this->maxClass = '';
            }
        });
        $events->listen(TransactionCommitted::class, function (TransactionCommitted $e): void {
            if ($this->listening && $this->open !== null && $e->connection->transactionLevel() === 0) {
                $this->transactions[$this->open]['committed'] = true;
                $this->open = null;
            }
        });
        $events->listen(TransactionRolledBack::class, function (TransactionRolledBack $e): void {
            if ($this->listening && $this->open !== null && $e->connection->transactionLevel() === 0) {
                $this->open = null;
            }
        });
    }

    /** Stops recording (the listeners stay registered but inert) and keeps what was seen. */
    public function stop(): void
    {
        $this->finishCollecting();
        $this->listening = false;
        $this->open = null;
    }

    public function reset(): void
    {
        $this->transactions = [];
        $this->open = null;
    }

    /** @return list<array{locks: list<array{class: string, table: ?string, kind: string}>, violations: list<string>, committed: bool}> */
    public function transactions(): array
    {
        return $this->transactions;
    }

    /** @return list<string> */
    public function violations(): array
    {
        $out = [];
        foreach ($this->transactions as $i => $tx) {
            foreach ($tx['violations'] as $v) {
                $out[] = "tx#{$i}: {$v} [".implode(' > ', array_map(fn ($l) => $l['class'], $tx['locks'])).']';
            }
        }

        return $out;
    }

    /** The distinct lock classes of every transaction that took at least one, consecutive repeats collapsed: e.g. [business, reference, subscription, invoice, payment]. */
    public function sequences(): array
    {
        $out = [];
        foreach ($this->transactions as $tx) {
            $seq = [];
            foreach ($tx['locks'] as $l) {
                if (! empty($l['reentrant'])) {
                    continue;
                }
                if (($seq[count($seq) - 1] ?? null) !== $l['class']) {
                    $seq[] = $l['class'];
                }
            }
            if ($seq !== []) {
                $out[] = $seq;
            }
        }

        return $out;
    }

    private function onQuery(QueryExecuted $query): void
    {
        $this->finishCollecting();
        if ($this->open === null) {
            return;
        }
        $sql = strtolower(trim(preg_replace('/\s+/', ' ', $query->sql)));
        $bindings = $query->bindings;
        if (str_contains($sql, 'pg_advisory_xact_lock')) {
            $this->acquire('reference', null, 'advisory', 'advisory:'.implode(',', $bindings), true);

            return;
        }
        if (preg_match('/^select .* from "([a-z_]+)"(?: as "[a-z_]+")? .*\bfor update\b/', $sql, $m)) {
            $table = $m[1];
            $class = self::TABLES[$table] ?? null;
            [$key, $single] = $this->whereKey($sql, $bindings, 'for update');
            $this->acquire($class ?? 'unknown:'.$table, $table, 'for update', $key, $single);
            $this->collecting = $table;
            $this->collectingSingle = $single;
            $this->collected = 0;
            $this->newRows = 0;

            return;
        }
        if (preg_match('/^update "([a-z_]+)" set .* where (.*)$/', $sql, $m) && isset(self::TABLES[$m[1]])) {
            $table = $m[1];
            [$key, $single] = $this->whereKey($sql, $bindings, null);
            $covered = isset($this->setLocked[$table]) || ($single && isset($this->rowKeys[$table][$key]));
            if (! $covered) {
                $this->acquire(self::TABLES[$table], $table, 'update', $key, $single);
            }
        }
    }

    /** A set lock whose rows could not be read back (not an Eloquent read) is treated as covering its table for the implicit-update check. */
    private function finishCollecting(): void
    {
        if ($this->pending !== null) {
            [$t, $v, $l] = $this->pending;
            if ($this->newRows === 0) {                                          // it only re-locked rows this transaction already held (or none): not an acquisition
                unset($this->transactions[$t]['violations'][$v]);
                $this->transactions[$t]['violations'] = array_values($this->transactions[$t]['violations']);
                $this->transactions[$t]['locks'][$l]['reentrant'] = true;
            }
            $this->pending = null;
        }
        if ($this->collecting !== null && $this->collected === 0 && ! $this->collectingSingle && $this->open !== null) {
            $this->setLocked[$this->collecting] = true;
        }
        $this->collecting = null;
    }

    /** @return array{0: string, 1: bool} the key signature of the rows the WHERE clause names and whether it names exactly one row by id */
    private function whereKey(string $sql, array $bindings, ?string $upTo): array
    {
        $where = strstr($sql, ' where ') ?: '';
        if ($upTo !== null && ($pos = strpos($where, $upTo)) !== false) {
            $where = substr($where, 0, $pos);
        }
        $where = preg_replace('/"[a-z_]+"\."/', '"', $where);                 // "table"."col" -> "col"
        $where = preg_replace('/ and "deleted_at" is null/', '', $where);     // soft-delete scope: not part of the row identity
        $count = substr_count($where, '?');
        $keyBindings = $count > 0 ? array_slice($bindings, -$count) : [];
        $single = (bool) preg_match('/^ where "(?:id|period_key)" = \?(?: and "lock_version" = \?)?(?: limit 1)?\s*$/', $where);
        if ($single) {
            $keyBindings = array_slice($keyBindings, 0, 1);                   // the optimistic lock_version is not part of the identity
        }

        return [implode('|', array_map('strval', $keyBindings)), $single];
    }

    private function acquire(string $class, ?string $table, string $kind, string $key, bool $single): void
    {
        $tx = &$this->transactions[$this->open];
        if ($table !== null && $single && isset($this->rowKeys[$table][$key])) {
            return;                                                           // the same row again: re-entrant
        }
        if ($class === 'reference' && isset($this->rowKeys['__ref'][$key])) {
            return;
        }
        if (getenv('LOCKORDER_DEBUG')) {
            fwrite(STDERR, "[lock] {$class} {$kind} key=[{$key}] single=".(int) $single."
");
        }
        $tx['locks'][] = ['class' => $class, 'table' => $table, 'kind' => $kind];
        if (str_starts_with($class, 'unknown:')) {
            $tx['violations'][] = "unclassified lock on {$table} ({$kind})";

            return;
        }
        $rank = self::RANK[$class];
        if ($rank < $this->maxRank) {
            $tx['violations'][] = "{$class} ({$kind}) acquired after {$this->maxClass}";
            if (! $single && $kind === 'for update') {
                $this->pending = [$this->open, count($tx['violations']) - 1, count($tx['locks']) - 1];
            }
        }
        if ($rank >= $this->maxRank) {
            $this->maxRank = $rank;
            $this->maxClass = $class;
        }
        if ($table === null) {
            $this->rowKeys['__ref'][$key] = true;
        } elseif ($single) {
            $this->rowKeys[$table][$key] = true;
        }
    }
}
