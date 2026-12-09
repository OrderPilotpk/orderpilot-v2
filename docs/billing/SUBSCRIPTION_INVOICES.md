# Subscription invoices (Phase 3, workstream W2)

Source of truth: `docs/superpowers/specs/2026-12-09-monthly-billing-design.md` §8, §9, §15, §17. Code: `app/Domain/CommercialBilling/Subscriptions/Invoices/*`.

## Issuance

`SubscriptionInvoiceService::issueDue(subscriptionId, now)` decides what, if anything, is due. Pure reads, repeated under the locks.

| Situation | Kind | `expected_period_start` | Issued when | `due_at` |
|---|---|---|---|---|
| No coverage period ever and no initial invoice | `initial` | `max(started_at, trial_ends_at)` | `now >= expected - invoice_lead_days` | `max(expected, issued_at)` |
| Covered; `covered_until` in the future | `renewal` | `covered_until` | `now >= covered_until - invoice_lead_days` | `covered_until` |
| Coverage lapsed (`now >= covered_until`) | `reactivation` | `covered_until` (the lapse boundary) | immediately | `issued_at` |

`covered_until` = latest of `trial_ends_at` and the end of the latest non-voided period (spec §8.2).
Nothing is issued for a closed subscription (`current_guard` null), `cancel_at_period_end`, or `cancelled_at`.
An archived plan still renews on its pinned version.
Boundaries are half-open and inclusive of the opening instant: `t-1s` nothing, `t` issued, `t+1s` no second invoice.

- **Idempotency.** `issue_key = <subscription>:<expected start UTC>:<kind>` is unique. A repeat of the same logical issuance returns no new invoice. A paid or voided invoice for that key is never re-issued automatically.
- **One open invoice** per subscription and **one non-void invoice per expected period** (partial unique indexes). The service also catches a unique violation inside a savepoint and returns the invoice that won the race.
- **Version and price.** The scheduled version is used when `expected_period_start >= scheduled_effective_period_start` (for a reactivation the later of `expected_period_start` and now is used, because the period will start at verification). `terms_changed` is true when the invoiced version differs from the version of the latest non-voided period (else latest paid invoice, else latest invoice). It is never true for an initial invoice.
- **Snapshots** (immutable, also guarded by DB triggers): `plan_snapshot` (name, version, price, currency, interval, features and limits with labels as sold) and `receiving_accounts_snapshot` (active accounts at issuance).
- **Numbers**: `OPS-YYYYMM-NNNNNN`, from `subscription_invoice_counters`. YYYYMM is the platform month in Asia/Karachi (one counter serves all restaurants). The increment runs in the issuing transaction, so a rollback returns the number (gap-tolerant, never duplicate). The unique index is the last line of defence.
- **Money** is integer minor units (PKR). No tax fields or wording anywhere; documents say "Invoice" and "Payment receipt".
- **Lifecycle events**: `INVOICE_ISSUED` after commit, dedupe key `invoice-issued:<invoice id>`. `raiseDueReminder(invoice, '3d'|'1d')` raises `INVOICE_DUE_REMINDER` for open invoices, dedupe key `invoice-due-reminder:<invoice id>:<stage>`. W4 owns the schedule and the listener.
- **Audit** (`CommercialAuditService`): `subscription_invoice.issued`, `.voided`, `.reopened_after_reversal`, `.reversed_replaced`.
- **Lock order**: business row, subscription row, invoice row. The counter is a leaf lock taken last, inside the insert. The coverage reads go through `InvoiceCoverageReader` (a replaceable class that reads only `subscription_periods` and the subscription).

## Job

`subscriptions:issue-invoices`: every 15 minutes, `onOneServer`, `withoutOverlapping(15)`. A no-op unless `commercial_billing.monthly.servicing_enabled`. Each subscription is handled in its own transaction; one failure does not stop the rest.

## Void

`voidOpenInvoice(invoiceId, actorId, reason)`: reason of 5 to 500 characters is required. Only an `open` invoice with no pending or verified payment can be voided (reject the pending payment first). It is audited. A void invoice is terminal. `issueReactivationInvoice` (SuperAdmin) issues a fresh reactivation invoice for a lapsed subscription that has no open invoice.

## Reversal rule and decision table

DB guard: an invoice may go `open -> paid`, `open -> void`, `paid -> open` only. The one-open-invoice and one-non-void-per-period indexes always apply, and a paid invoice can never become void.

W3 calls `SubscriptionInvoiceService::reopenOrReplaceAfterReversal(payment, actorId, at)` inside its reversal transaction, after marking the payment `reversed` and voiding the period, while it holds the lock chain. It takes no extra lock of its own on that path.

| State when a verified payment is reversed | Result | Marker and audit |
|---|---|---|
| The invoice is `paid` and the subscription has **no other open invoice** | invoice `paid -> open`, `paid_at` cleared; amount, version and `due_at` are unchanged, so it shows overdue | `reversed_at`, `reversed_payment_id` set; audit `reopened_after_reversal`; outcome `reopened` |
| The invoice is `paid` and **another invoice is open** (for example the next renewal issued early) | the original **stays `paid`**; the open invoice stands in as the replacement | `reversed_at`, `reversed_payment_id`, `replaced_by_invoice_id = open invoice`; audit `reversed_replaced`; outcome `kept_paid_replaced` |
| The invoice is already `open` (repeat call), `void`, or another verified payment backs it | nothing | outcome `noop` (idempotent) |

Why no second "fresh invoice for the same expected period" exists: while the original is `paid`, the per-period unique index refuses another non-void invoice for that period, and a paid invoice cannot be voided. The open invoice that already exists is the replacement. It is sound because a period starts at `max(verification time, covered_until)` (spec §8.3) and `covered_until` fell back when the period was voided, so paying the open invoice covers the gap. Later renewal issuance follows the new `covered_until`.

If the replacement is later voided by SuperAdmin, `voidOpenInvoice` reopens the original that it replaced (`paid -> open`), so the restaurant always has exactly one invoice to pay. If the replacement is paid, the original stays `paid` with its reversal marker (no receipt, since its payment is not verified).

The payment must already be `reversed` when the method is called; otherwise `InvalidArgumentException`.

## Documents and endpoints

Invoice PDF is rendered from the invoice snapshots. The receipt PDF is rendered from the verified payment and the **actual** `subscription_periods` row the payment activated (reference, verified date, period start and end in the business timezone); it is refused with 409 `SUBSCRIPTION_RECEIPT_UNAVAILABLE` for any payment that is not verified or has no live period. Both are rendered on request (deterministic from immutable data) with `dompdf`; nothing is stored.

Owner and manager (tenant plus role `owner,manager`, read only, work with servicing off; another restaurant's id answers 404):
`GET /api/v1/billing/subscription/invoices`, `.../invoices/{invoice}`, `.../invoices/{invoice}/pdf`, `GET .../payments/{payment}/receipt`.

SuperAdmin (`/api/v1/superadmin/subscription-billing`): `GET invoices` (filters `status`, `kind`, `business_id`, `search`), `GET invoices/{id}`, `GET invoices/{id}/pdf`, `POST invoices/{id}/void`, `POST businesses/{business}/reactivation-invoice`. The two POSTs return 409 `SUBSCRIPTION_SERVICING_DISABLED` while servicing is off.

Sample documents generated by the real code: `php artisan subscriptions:render-sample-documents` writes `docs/billing/phase3-examples/*.pdf`.

## Schema addition

`2026_12_12_000001_add_subscription_invoice_reversal_markers.php` adds nullable `reversed_at`, `reversed_payment_id`, `replaced_by_invoice_id`. The guard triggers list the immutable columns explicitly, so these three can change; every financial column stays immutable. The `down()` refuses to run once a marker exists.
