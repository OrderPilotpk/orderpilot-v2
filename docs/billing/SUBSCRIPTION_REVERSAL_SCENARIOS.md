# Monthly subscription payment reversal: rules and scenario matrix

Status: implemented in Phase 3 financial closure (replaces the earlier "stand-in invoice" design). Code: `SubscriptionPaymentService::reverse`, `SubscriptionInvoiceService::assertReopenable|reopenAfterReversal`, `PinnedVersionDeriver`, `CollectedPayments`, `SubscriptionLedgerInvariants`. Tests: `tests/Feature/MonthlyPhase3/Reversal/*`, `tests/Feature/MonthlyPhase3/Invoices/InvoiceReversalTest.php`, `tests/PostgresConcurrency/PostgresMonthlyReversalRaceTest.php`.

## The rule in one paragraph
A reversal says "the money of this payment did not stay with us". Therefore (1) the payment stops being collected revenue, (2) the coverage period that payment bought is voided, and (3) **the same invoice** that was paid comes back as `open`, with its original snapshot, amount, plan version, expected period start and due date, so the customer's consent to those exact terms stays valid. Nothing else is ever edited. An unrelated invoice never silently replaces an obligation.

## Invariants (checked by `SubscriptionLedgerInvariants`, asserted in every scenario)
| | Invariant |
|---|---|
| I1 | An invoice is `paid` if and only if exactly one verified (not reversed) payment backs it. |
| I2 | A verified payment has exactly one live period; a reversed or rejected payment has none live. |
| I3 | A subscription has at most one open invoice, and at most one live (non-void) invoice per expected period. |
| I4 | Live periods of a subscription never overlap. |
| I5 | Collected money (`CollectedPayments`) equals the sum of the amounts of paid invoices. |

## One definition of "collected"
`CollectedPayments::apply()` is `status = verified AND reversed_at IS NULL`. Every sum, count or report over subscription payments goes through it (`SubscriptionPayment::scopeCollected`, `CollectedPayments::totalMinor`, `totalForInvoice`). `CollectedPaymentsTest` pins the definition and contains an architecture guard: no other file under `app/` that touches `SubscriptionPayment` may use `->sum(`, `->avg(`, `average(`, `selectRaw(` or `DB::raw(`. The audit of existing queries found no revenue report over subscription payments yet; the guard keeps it that way until one is added through `CollectedPayments`.

## What the reversal transaction does
Lock order is business, reference lock, subscription, **every open invoice plus the reversed invoice (by id)**, payment. Then, inside one transaction:
1. Re-validate: the payment is `verified`, not already reversed (repeat = no change, one audit row).
2. `assertReopenable`: if **another open invoice has a live payment** (pending or verified) the reversal is refused with `409 SUBSCRIPTION_REVERSAL_BLOCKED` (`details.blocking_invoice_id`, `blocking_invoice_number`), nothing changed. The operator rejects or verifies that payment first.
3. Void the payment's period (`voidForPayment`), mark the payment `reversed` (`reversed_at`, `reversed_by_id`, reason).
4. `reopenAfterReversal`: any other open invoice (it carries no money, otherwise step 2 refused) is voided by the **system** with audit `subscription_invoice.voided_superseded`; the reversed invoice goes `paid -> open` (`reversed_at`, `reversed_payment_id` markers; audit `subscription_invoice.reopened_after_reversal` lists `superseded_invoice_ids`).
5. `PinnedVersionDeriver::reconcile`: the plan-version pointer is **derived from the records**, never rolled back (see R6). A correction is audited as `subscription.plan_pointer_reconciled`.
6. After commit: `PAYMENT_REVERSED` lifecycle event.
The reversed bank reference stays claimed forever (`PAYMENT_REFERENCE_ALREADY_CLAIMED` if anyone submits it again).

## Re-issuance after a system void
`issue_key` is unique including void rows. A period whose invoices were all voided by the system (`void_by IS NULL`, i.e. superseded by a reversal or voided because the subscription cannot be activated) is issued again by renewal issuance under a revision suffix `:rN`. A period with a live invoice, or one an administrator voided on purpose (`void_by` set), is never issued automatically. Indexes and guard triggers are unchanged (no migration).

## Scenario matrix
Each row is a test in `ReversalScenarioMatrixTest` (SQLite) unless noted. Clock starts 5 Mar 2026 09:00 UTC, price 500000 minor, grace 72 hours.

| ID | Situation | Result |
|---|---|---|
| R1 | Reversal before any renewal invoice | The invoice reopens unchanged (`reopened`); period voided; collected 0; coverage falls back to what remains (expired or grace per the dates); paying it again starts the period at verification (late) or at the end of coverage (early). |
| R2a | Unpaid renewal exists, same price | Renewal voided by the system (`voided_superseded`), original reopens with its own terms; no renewal is issued while the original is open; after the original is paid, a fresh renewal is issued from the corrected coverage (its expected start follows the new coverage; when the same period has to be issued again the key gets the `:rN` revision). |
| R2b | Unpaid renewal exists, different price (scheduled change reached) | Same; the voided renewal keeps its snapshot; consent is per invoice: paying the original with the renewal's version is refused `SUBSCRIPTION_TERMS_CHANGED`. |
| R2c | Unpaid renewal on a different plan version | Same; the pointer is derived from live periods and non-void invoices, so the voided renewal's version does not move it. |
| R2d | Scheduled change still pending | Stays pending, not lost, not applied twice; it applies to the next renewal. |
| R3 | The later renewal was also verified | The later invoice **stays paid** with its period and money (its coverage is separate). The reversed invoice reopens. Coverage has a gap that is not credited; paying the reopened invoice buys a period **after** the live coverage (no overlap). Collected = only the still-valid payment. |
| R4 | The renewal has a **pending** payment | Reversal refused `SUBSCRIPTION_REVERSAL_BLOCKED`, nothing changes. After the pending payment is rejected the reversal proceeds (R2); if it is verified instead the case becomes R3. |
| R5a | Reopened invoice paid late (after the trial ended) | Period starts at verification, the anchor day resets to the verification day, the receipt shows the actual activated period (not the invoice's expected start). |
| R5b | Paid again inside the trial | Period starts at the trial end, anchor unchanged. |
| R5c | Same bank transfer submitted again | Refused `PAYMENT_REFERENCE_ALREADY_CLAIMED`. |
| R6a | The reversed period had consumed a scheduled change | Pointer stays on the new version (the reopened invoice carries it); scheduled fields stay cleared; the change is neither lost nor re-applied; no correction audit needed. |
| R6b | A pointer that disagrees with the records (naive rollback simulated) | Re-derived from the records and audited, not rolled back. |
| R7a | After a period-end cancellation | Invoice reopens; subscription is `cancelled` with **no grace** (A-3); a payment for it can buy nothing and becomes an audited exception (see `SUBSCRIPTION_PAYMENTS_API.md`). |
| R7b | After expiry/grace | Invoice reopens; grace is re-derived from the remaining coverage (none: expired); repayment starts a new period at verification. |
| R8a | Repeated reversal | No change, one audit row. |
| R8b | Reversing a reversed/pending payment, verifying a reversed one | Refused `SUBSCRIPTION_PAYMENT_INVALID_TRANSITION`. |
| R8c | Concurrent double reversal (PostgreSQL, 4 processes) | Exactly one reopen, one audit row, one open invoice. |
| R8d | Reversal racing verification of the renewal payment (PostgreSQL) | Either order leaves the ledger invariants intact (never two open invoices, no overlapping periods, one live period per collected payment). |

## What the two integration-modified tests assert
- `SubscriptionPaymentVerificationTest`: (a) a reversal voids the period, marks the payment reversed and **reopens the same invoice** (paid -> open) so it can be paid again; (b) a reversal while another open invoice has a pending payment is refused with `SUBSCRIPTION_REVERSAL_BLOCKED` and nothing changes. They no longer expect a "replacement" or `SUBSCRIPTION_REVERSAL_NEEDS_REPLACEMENT`.
- `FeatureGrantTest`: pins the grant contract from the catalog (`FeatureCatalog`): a grant adds an entitlement only for a feature that is implemented, plan-selectable and not opt-in, and only while its dependencies are entitled. Refused: opt-in (`baileys_gateway`), unavailable (`broadcast`), unknown, `voice_ordering` (included but not selectable) and `catalog_sync` (mandatory). `table_ordering` is **grantable** because Phase 2 made it configurable and plan-selectable; a sweep over the whole catalog asserts "grantable exactly when implemented, plan-selectable and not opt-in".
