# Subscription payments API (monthly billing Phase 3, workstream W3)

Source of truth: `docs/superpowers/specs/2026-12-09-monthly-billing-design.md` §9, §14, §17, §25.2 and `docs/billing/PHASE3_WORKSTREAMS.md`.
Code: `app/Domain/CommercialBilling/Subscriptions/Payments/*`, `app/Http/Controllers/Api/V1/SubscriptionPayments/*`, `routes/subscription_payments_{owner,admin}.php`.
Money is integer minor units (PKR). Success is `{data, meta?}`; errors are `{error: {code, message, request_id, details?}}`. Nothing here moves money: a payment is a claim a human verifies against the bank.

## Rollout control
Every mutation answers **409 `SUBSCRIPTION_SERVICING_DISABLED`** while `commercial_billing.monthly.servicing_enabled` is off (default off). Reads always work. The gate is route middleware `EnsureSubscriptionServicingEnabled`; it runs after authentication, tenant and role checks (so a manager still gets 403, not 409).

### Knowing up front whether servicing is on
The screens read availability instead of trying a mutation and failing: the owner read `GET /api/v1/billing/subscription` carries `servicing: {enabled}`, and SuperAdmin has `GET /api/v1/superadmin/subscription-billing/status` returning `{servicing_enabled, notices_mode, onboarding_enabled, plan_publication_enabled}` (the config the middleware enforces; a read, never gated; `EnsureSuperAdmin` + 2FA). When servicing is off the owner page disables Pay and Cancel with an explanation and the SuperAdmin queue disables verify, reject, reverse, exception and refund actions with the same explanation. The 409 `SUBSCRIPTION_SERVICING_DISABLED` answer stays the backstop.

## Restaurant (owner / manager)
Base `/api/v1/billing/subscription`, middleware tenant + member + `role:owner,manager`; the POST is owner only. Send `X-Business-Id`.

| Method and path | Who | Notes |
|---|---|---|
| `POST /invoices/{invoice}/payments` | owner | multipart; `Idempotency-Key` header required (1-120 chars); throttle 20/min; gated |
| `GET /payments` | owner, manager | paginated, `?status=` |
| `GET /payments/{payment}` | owner, manager | 404 for another restaurant's id |
| `GET /payments/{payment}/proof` | owner, manager | streamed from the private disk with `nosniff`; 404 for another restaurant |

**Submit body (multipart):** `amount_minor` (must equal the invoice), `receiving_account_id` (an active, complete SuperAdmin receiving account; it decides `payment_method`; recorded in the audit record), `reference` (bank transaction reference, at least 4 letters or digits, max 120), `accepted_plan_version_id` and `accepted_amount_minor` (the consent: must equal the immutable invoice), `terms_acknowledged` (boolean, required `true` when the invoice has `terms_changed`), `proof` (file; JPEG, PNG, WebP or PDF by signature, at most 10 MB; type, size and SHA-256 are recorded).
**Responses:** 201 with the payment on first submission, 200 with the same payment on an identical replay of the same key. The payment object never contains `proof_disk` or `proof_path`; it shows `proof: {mime_type, size_bytes}` only.

## SuperAdmin (EnsureSuperAdmin, which also requires 2FA)
Base `/api/v1/superadmin/subscription-billing`.

| Method and path | Notes |
|---|---|
| `GET /payments` | queue: pending first, then oldest; filters `status`, `business_id`, `search` (reference), `per_page`; shows business, submitter, checksum |
| `GET /payments/{payment}`, `GET /payments/{payment}/proof` | detail and streamed proof |
| `GET /status` | rollout controls (see above); never gated |
| `POST /payments/{payment}/verify` | body `received_amount_minor` (what the bank shows; must equal the invoice); gated |
| `POST /payments/{payment}/reject` | body `reason` (required); gated |
| `POST /payments/{payment}/reverse` | body `reason` (required); gated |
| `POST /invoices/{invoice}/payments` | enter a payment on a restaurant's behalf (same body as the owner); a DIFFERENT SuperAdmin must verify it; gated |
| `GET/POST /exceptions`, `GET /exceptions/{id}` | open and list reconciliation exceptions |
| `POST /exceptions/{id}/resolve` | `resolution` = `link` (optional `invoice_id`), `refund` (`payment_method`, `reference`, optional `reason`), `dismiss` (`reason` required) |
| `POST /exceptions/{id}/confirm-refund` | the second administrator; appends the refund record |
| `GET /refunds`, `GET /refunds/{id}` | read-only, append-only records |

## Payment state machine
```
            submit (owner)                verify (a DIFFERENT SuperAdmin)
   (none) ------------------> pending_verification ----------------------> verified --reverse--> reversed
                                      |                                       (period created,   (period voided,
                                      +--reject (reason)--> rejected           invoice paid)       invoice reopened)
                                           (reference freed)
```
Anything else is refused (`SUBSCRIPTION_PAYMENT_INVALID_TRANSITION`, also by DB trigger). Verify, reject and reverse are idempotent on their target state (verifying a verified payment returns it and creates nothing). Pending, rejected and reversed payments never extend coverage; only verification calls `SubscriptionPeriodWriter::activateForPayment`.

**Activated coverage:** `activated_period {starts_at, ends_at, period_id}` appears on a verified payment in BOTH the owner and SuperAdmin payment APIs (one presenter, `PaymentPresenter`); it is `null` for any other state, including reversed. It is the period actually created, which can start later than the invoice's expected start (late payment, early renewal). The SuperAdmin queue and payment detail show it instead of the invoice's expected start.

**Verification (one transaction):** lock chain, re-check payment pending, verifier is not the submitter, invoice open, received amount = payment amount = invoice amount, reference not claimed elsewhere; then payment `verified` with `verified_amount_minor = amount_minor`, invoice `paid`, `activateForPayment`, audit (`subscription_payment_verified`), and after commit `SubscriptionLifecycleEvent` `PAYMENT_VERIFIED`. Submit raises `PAYMENT_SUBMITTED`, reject `PAYMENT_REJECTED`, reverse `PAYMENT_REVERSED` (also after commit; facts are ids and amounts only).
**Reversal:** `InvoiceReversalPort::assertReopenable` first (pure read), then `SubscriptionPeriodWriter::voidForPayment`, payment `reversed`, then `InvoiceReversalPort::reopenAfterReversal` (implemented by `SubscriptionInvoiceService` through `InvoiceServiceReversal`; spec §25.2). **The invoice that was paid reopens with its original terms**; an unpaid later open invoice is voided by the system (audited `subscription_invoice.voided_superseded`) and a fresh one is derived from the corrected coverage later. If another open invoice already has a pending or verified payment the whole reversal is refused (`409 SUBSCRIPTION_REVERSAL_BLOCKED`, `details.blocking_invoice_id`) and nothing changes. The plan-version pointer is derived from the records (`PinnedVersionDeriver`), never rolled back. A reversed payment keeps its reference claimed and is not collected money (`CollectedPayments`). All rules and the R1 to R8 scenario matrix: `SUBSCRIPTION_REVERSAL_SCENARIOS.md`.
**Collected money:** `status = verified AND reversed_at IS NULL` (`CollectedPayments`); no other definition exists.
**Separation of duties:** the verifier is never the submitter, including payments a SuperAdmin entered on a restaurant's behalf (service `PAYMENT_SAME_ACTOR`, and the trigger `SUBSCRIPTION_PAYMENT_SEPARATION_OF_DUTIES`). There is no override.

## Exceptions and refunds
`subscription_payment_exceptions` (`duplicate_transfer | incorrect_amount | overpayment | underpayment | unmatched_receipt`) records money that does not fit an invoice. An exception never creates a period and never moves money.
- **link** (`applied_to_pending_invoice`): the exception amount equals an OPEN invoice of the same restaurant that has no live payment; the exception's transfer reference is not already consumed (`PAYMENT_REFERENCE_ALREADY_CLAIMED`); a duplicate transfer can never be linked. It only releases the reference for the one submission that pays that invoice; the normal submit and verify path then runs, so activation happens exactly once.
- **refund** (`refunded_off_platform`): two steps by two different administrators. Step 1 (`resolve`) records the requester, the refund method and bank reference (stored as `refund_reference` = `method:reference`); the exception stays open (`awaiting_second_administrator`). Step 2 (`confirm-refund`, a different SuperAdmin, else `PAYMENT_SAME_ACTOR`) appends the `subscription_refunds` row (`requested_by_id` is the step 1 admin, `approved_by_id` the confirmer; also enforced by trigger `SUBSCRIPTION_REFUND_SAME_ACTOR`) and closes the exception. The refund reference must differ from the received money's reference and claims its `reference_key` across all paths. Refunds are append-only and never alter a payment or coverage.
- **dismiss** (`closed_no_action`): reason required (kept in the audit record).
- **Automatic exception `payment_not_activatable`:** money that arrives for a subscription that can no longer be activated (closed, or cancelled with the cancellation in effect; `ActivationBlocker`) is never left waiting. Submission (the restaurant or a SuperAdmin on its behalf), verification and an immediate cancellation with pending payments each turn the payment into a rejected payment (`reject_reason = cannot_activate`, `rejected_by_id` null, `rejection_code` in the API) plus an OPEN exception that keeps the amount and the reference claim (`reference_key`), links the payment and invoice, is audited (`subscription_payment_rejected`, `subscription_exception_opened`) and raises `PAYMENT_REJECTED` after commit. The invoice that cannot be paid is voided by the system (`void_by` null). Resolution is the same manual flow as any exception: link, refund (two administrators), dismiss. A cancellation at period end does not block (coverage still extends until the end). The SuperAdmin payment shows `exception` on the rejected payment; the exceptions panel lists the kind.
An exception that carries a `reference_key` holds it permanently (open or resolved): a consumed bank transfer is never reusable. The only release is the `link` case above.

## Reference protection (all financial paths)
`reference_key = lower(method):UPPER(reference without spaces and punctuation)` (`ReferenceClaimLock::key`). The advisory lock `ReferenceClaimLock::acquire` is taken inside the transaction, after the business row, before any check. A reference is claimed by: a `wallet_topups` row that still holds `reference_key` (rejected top-ups null it), a non-rejected `commercial_payments` row, a non-rejected `subscription_payments` row (reversed stays claimed), any `subscription_refunds` row, any `subscription_payment_exceptions` row with the key. The symmetric checks: subscription submit, verify, exceptions and refunds call `ReferenceClaims::claimedAnywhere`; `WalletTopUpService` and `CommercialPaymentService` now also refuse a reference held by the subscription side (`ReferenceClaims::claimedBySubscriptionSide`). Otherwise PAYG behaviour is unchanged. Refusals are generic (`PAYMENT_REFERENCE_ALREADY_CLAIMED`) and never name the other restaurant or path. The partial unique index on `reference_key` (non-rejected) is the database backstop.

## Proof protection (QA-BILL-1)
One payment screenshot (the SHA-256 of the file) backs one payment, across restaurants and paths. A subscription payment is refused with `SUBSCRIPTION_PAYMENT_PROOF_ALREADY_USED` (422, generic, never names the other restaurant) when the file already backs a pending, verified or reversed subscription payment, or a wallet top-up that still holds its `proof_key`. A wallet top-up is refused (`WALLET_TOPUP_DUPLICATE`) when the file backs such a subscription payment. A rejected payment or top-up (including the system rejection `cannot_activate`) frees the file. Both paths take the `payment-proof:` advisory lock (`ReferenceClaimLock::acquireProof`) right after the reference lock; `subscription_payments.proof_key` (unique, null once rejected) is the database backstop, as `wallet_topups.proof_key` is. The SuperAdmin payment view carries `proof_reused` (bool) and `proof_reused_count` (other subscription payments and wallet top-ups with the same file, any restaurant, any status, rejected included) so the review can warn "seen before".

## Error codes
| HTTP | Code | Meaning |
|---|---|---|
| 409 | `SUBSCRIPTION_SERVICING_DISABLED` | rollout control off |
| 404 | `SUBSCRIPTION_INVOICE_NOT_FOUND`, `NOT_FOUND` | not in this restaurant / unknown id |
| 409 | `SUBSCRIPTION_INVOICE_NOT_OPEN` | invoice paid or void |
| 422 | `SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH` | amount differs from the invoice (`details.expected_amount_minor`) |
| 409 | `SUBSCRIPTION_TERMS_CHANGED` | accepted version/amount differs from the invoice, or explicit acceptance missing when `terms_changed` |
| 409 | `SUBSCRIPTION_PAYMENT_ALREADY_PENDING` | a pending or verified payment already exists for the invoice |
| 409 | `PAYMENT_REFERENCE_ALREADY_CLAIMED` | the bank reference funds another operation |
| 422 | `SUBSCRIPTION_PAYMENT_PROOF_ALREADY_USED` | the screenshot already backs a live or verified payment or top-up |
| 409 | `IDEMPOTENCY_KEY_CONFLICT` | same key, different request |
| 422 | `IDEMPOTENCY_KEY_REQUIRED`, `SUBSCRIPTION_PAYMENT_REFERENCE_INVALID`, `SUBSCRIPTION_PAYMENT_ACCOUNT_INVALID`, `COMMERCIAL_PAYMENT_PROOF_*`, `REASON_REQUIRED`, `VALIDATION_ERROR`, `SUBSCRIPTION_EXCEPTION_INVALID`, `SUBSCRIPTION_EXCEPTION_RESOLUTION_INVALID`, `SUBSCRIPTION_REFUND_REFERENCE_INVALID` | bad input |
| 403 | `PAYMENT_SAME_ACTOR` | verifier = submitter, or refund confirmer = requester |
| 403 | `FORBIDDEN_SUPERADMIN`, `TWO_FACTOR_SETUP_REQUIRED` | not a SuperAdmin / 2FA not set up |
| 409 | `SUBSCRIPTION_PAYMENT_INVALID_TRANSITION` | transition not in the matrix |
| 409 | `SUBSCRIPTION_REVERSAL_BLOCKED` | another open invoice has a pending or verified payment; reject or verify it first, nothing changed (`details.blocking_invoice_id`, `blocking_invoice_number`) |
| 409 | `SUBSCRIPTION_EXCEPTION_NOT_OPEN`, `SUBSCRIPTION_EXCEPTION_NOT_PENDING_REFUND`, `SUBSCRIPTION_EXCEPTION_CHANGED` | exception state |

## Lock order (spec §17; never reversed)
`business row -> advisory reference lock -> subscription row -> invoice row -> payment row`. Verify, reject and reverse read the chain ids without a lock, then lock in that order and re-read and re-validate under the locks. Reversal additionally locks every open invoice of the subscription (by id) before the payment. Exceptions: `business -> reference lock -> (invoice for link) -> exception row`; cancellation: `business -> reference locks of its pending payments (by key) -> subscription -> open invoices -> pending payments`. The order is verified by a recorder on PostgreSQL: `LOCK_ORDER_VERIFICATION.md`. Payment paths never touch order or wallet rows. The business row lock serialises everything of one restaurant; the advisory lock serialises one reference across restaurants and across wallet, statement and subscription paths. `lockForUpdate` is a no-op on SQLite: concurrency is proven on PostgreSQL (`tests/PostgresConcurrency/PostgresMonthlyPaymentRaceTest.php`).

## Seams other workstreams bind
- `SubscriptionPeriodWriter` (W1): called inside verify/reverse; tests use a double.
- `InvoiceReversalPort` (W2): bound to `InvoiceServiceReversal`, which delegates to `SubscriptionInvoiceService` and maps its refusal to `PaymentRefusal` (the former `DirectInvoiceReversal` stand-in was removed).
- `SubscriptionLifecycleEvent` (W4 listens).

## Audit
`CommercialAuditService` records (business scoped, immutable): `subscription_payment_submitted|verified|rejected|reversed`, `subscription_exception_opened|linked|dismissed`, `subscription_refund_requested|recorded`; invoice side `subscription_invoice.voided_superseded|reopened_after_reversal`, `subscription.plan_pointer_reconciled`. Proof paths and secrets are never written to audit or events.
