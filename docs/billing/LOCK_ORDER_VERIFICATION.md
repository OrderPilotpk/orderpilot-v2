# Monthly billing lock order: how it is verified

Spec §17 fixes one global lock order for every monthly money flow:

`business row -> advisory reference lock -> subscription row -> invoice row(s) -> payment row -> exception / feature grant -> invoice counter (leaf)`

Rank numbers used by the recorder: business 0, reference 1, subscription 2, invoice 3, payment 4, exception 5, grant 5, counter 6. A transaction is valid when the locks it newly acquires never go down in rank. Equal rank is allowed (several invoices, taken in id order).

`lockForUpdate()` is a no-op on SQLite, so this is proven on disposable PostgreSQL only (`scripts/disposable-pg-test.sh`).

## The recorder (test support, not shipped code)
`tests/Support/LockOrderRecorder.php` listens to the connection (`DB::listen` plus the transaction events, top-level transactions only) and classifies every statement that can block another transaction:
- `select ... for update` on a monthly table (`businesses`, `business_subscriptions`, `subscription_invoices`, `subscription_payments`, `subscription_payment_exceptions`, `business_feature_grants`, `subscription_invoice_counters`);
- `pg_advisory_xact_lock` (the bank-reference lock);
- an `update` of a monthly row that no earlier statement of the same transaction locked (an implicit row lock, judged exactly like an explicit one).

Re-locking a row the transaction already holds is re-entrant and ignored. For a `for update` that reads many rows the recorder uses Eloquent's `retrieved` events to learn which rows were locked, so a set lock that only re-locks rows already held (for example the open invoices a reversal took up front) is not an acquisition. A lock on a table the recorder does not know is reported as a violation, so a new lock cannot slip in unclassified.

Known limits (honest): it sees the statements of the process it runs in (each stress worker runs its own recorder); implicit foreign-key key-share locks taken by INSERT are not modelled (they only conflict with `for update` on the parent row, which this order already sequences, and the stress run asserts zero PostgreSQL deadlocks as the end-to-end check); a lock is judged by table and key, not by lock mode.

## What runs (`tests/PostgresConcurrency/PostgresMonthlyLockOrderTest.php`, in the CI `--filter`)
1. **The recorder detects violations.** A transaction that locks an invoice before its subscription is reported; business -> advisory -> subscription yields the sequence `[business, reference, subscription]`.
2. **Every flow, one by one, with the recorder on:** invoice issue, payment submit, reject, verify, reverse (with an unpaid later invoice), repay the reopened invoice, renewal issue, void, reactivation invoice, exception open, refund request, refund confirm, dismiss, link, complimentary period, schedule and cancel a plan change, feature grant and revoke, the `subscriptions:reconcile` command, immediate cancellation. Each must produce zero violations; the union of the observed sequences must contain business, reference, subscription, invoice, payment and exception locks.
3. **Stress:** 5 worker processes run a seeded random mix of all of those operations (150 each) against three shared restaurants at the same time, each with its own recorder. The test asserts zero worker errors, zero `40P01`/`40001`, zero order violations, that PostgreSQL's own `pg_stat_database.deadlocks` did not move, and that `SubscriptionLedgerInvariants` hold for every subscription afterwards. Business refusals (already pending, not open, same actor, ...) are valid outcomes of a race and are counted, not failures. Last run: 750 operations, 372 recorded transactions, 0 deadlocks, 0 violations.

## Defects the verification found and fixed
- `SubscriptionReconciliationService::resolve('link')` locked the exception row before the invoice (exception -> invoice, an inversion against payment paths that lock invoice -> payment and then insert an exception). It now locks the invoice first.
- Immediate cancellation moves pending payments to exceptions, which needs the payment paths' order; it now takes business -> reference locks of every pending payment (by key) -> subscription -> open invoices -> pending payments.
- Reversal locks every open invoice of the subscription (by id) before the payment, because it may void a later one.

## Regression rules
A new lock in any monthly flow must be added to `LockOrderRecorder::TABLES` and RANK; an unknown table fails the flow test. The architecture of the order is also stated in the class comments of `SubscriptionPaymentService::lockChain`, `SubscriptionService::lockForCancellation` and `SubscriptionInvoiceService::reopenAfterReversal`.
