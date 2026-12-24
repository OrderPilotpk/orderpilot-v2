# Billing-model transitions (PAYG <-> monthly) - Phase 4

Spec: `docs/superpowers/specs/2026-12-09-monthly-billing-design.md` §4, §5, §16, §17, §25. Contract: `BILLING_POLICY_CONTRACT_V1.md` §17.4 (MT-1..MT-9).
Everything here is SuperAdmin-only, behind `EnsureSuperAdmin` (which also enforces 2FA), and **off by default**: `COMMERCIAL_MONTHLY_TRANSITIONS_ENABLED=false`.

## Rollout control

| Action | Needs `monthly.transitions_enabled` | Needs `monthly.servicing_enabled` |
|---|---|---|
| Reads (readiness, history, list) | no | no |
| Immediate switch, schedule, reschedule, retry | yes (`409 COMMERCIAL_MODEL_TRANSITIONS_DISABLED`) | no |
| Cancel a pending transition | **never gated** (switching the feature off must still let an admin cancel) | no |
| `commercial:execute-transitions` job (every minute, `onOneServer`, `withoutOverlapping`) | yes | yes (else rows simply stay `scheduled`) |

## State machine of a transition row (`business_commercial_model_transitions`)

```
            schedule                     executor (effective_at <= now)
 (none) ------------> scheduled -----------------------------------------> executed        (terminal)
                       |  |  ^                      |        |   premise gone (model changed, subscription replaced,
        cancel         |  |  | retry                |        +-> coverage extended)                 --> superseded  (terminal)
   cancelled <---------+  |  | (SuperAdmin,         +-- readiness fails ----------------------------> blocked
   (terminal)             |  |  blockers fixed)     +-- unexpected error (switch rolled back) ------> failed
                          |  +----------- blocked / failed <-----------+
   reschedule: old row -> superseded (reason `rescheduled`, replaced_by_id), new row `scheduled` (previous_transition_id)
   blocked / failed: cancel -> cancelled;  retry -> executed | blocked | failed | superseded
   immediate switch: written once, directly as `executed` (kind = immediate)
```

* **Pending family** = `scheduled`, `blocked`, `failed`. At most one per restaurant (partial unique index). While one exists: immediate switch, schedule, cancellation change, complimentary period, plan assignment are refused `409 COMMERCIAL_MODEL_TRANSITION_PENDING` (MT-5), and `SubscriptionInvoiceService::decide` issues no invoice of any kind (MT-6).
* Terminal rows are immutable (model guard and a `status IN (pending)` predicate on every update) and never deleted.
* Every change uses the business row lock first, then the subscription row, then the transition row (spec §17), with an optimistic `lock_version`. A switch is wrapped in a savepoint: the history row, pricing, enrollment and subscription close all happen or none does.
* **Temporary blockers (founder decision, supersedes "never retried").** At the effective time, if the ONLY blockers are `IN_PROGRESS_ORDERS`, `RECENT_COMPLETED_ORDERS_UNSETTLED` or `PENDING_SUBSCRIPTION_PAYMENT`, a `scheduled` row stays `scheduled` (the owner's confirmed intent survives): `blocked_reasons`/`block_attempts`/`blocked_at` are updated, one `billing_model.transition_deferred` audit record is written, and `commercial:execute-transitions` re-checks it every `commercial_billing.transitions.retry_minutes` (15). It keeps suppressing the renewal invoice, issues nothing and adds no access. Readiness is re-validated on every attempt.
* **Stale deadline = effective time + `subscription.grace_hours` (72 h, the existing constant).** Suppression of renewal invoicing by a `scheduled` row ends at that moment even if the executor never ran (`PendingTransitionGuard::suppressesInvoicing`). The executor recovers the row: executed if eligible, `superseded` if its premise is gone, otherwise `blocked` (audit `billing_model.transition_stale_recovered`, a `billing_model.transition_stale` warning log line and the SuperAdmin notice event), which restores normal renewal/reactivation invoicing exactly once (issue_key).
* **`blocked` rows are re-checked automatically** (same cadence, quiet: no audit or notice per attempt) and execute when the blockers clear. `failed` rows are never retried automatically (SuperAdmin).
* **Unused reactivation invoice.** When the sole blocker is `OPEN_SUBSCRIPTION_INVOICE` and every open invoice is an unpaid `reactivation` invoice issued after the effective time with no pending/verified payment and no reversal, the executor closes it with the existing `voidOpenInvoicesForCancellation` (system void, audited) in the same savepoint as the switch, and only then. Any other open invoice, or any payment, keeps blocking. Cancelling the transition does NOT void it (the customer stays monthly and owes it).

## Readiness and the blocker catalogue (MT-2)

`GET /businesses/{b}/readiness?to=&when=&plan_version_id=&transition_id=` returns **all** blockers together plus `advisories`. `transition_id` is the transition being checked: **a transition never blocks itself** (§25.2). `when` in the future means "readiness for a change that will run then": the transient order facts become advisories and are enforced at the effective time.

| Code | Applies to | Meaning |
|---|---|---|
| `COMMERCIAL_MODEL_UNRESOLVABLE` | both | model history holds an unknown value |
| `COMMERCIAL_MODEL_UNSUPPORTED_SOURCE` | both | restaurant is on legacy weekly (A-6) |
| `ALREADY_ON_TARGET_MODEL` | both | nothing to change |
| `ACCOUNT_NOT_OPERATIONAL` | both | inactive or not approved |
| `TRANSITION_PENDING` | both | another transition is scheduled, blocked or failed |
| `IN_PROGRESS_ORDERS` | both (advisory when scheduled) | non-test orders not completed/cancelled/rejected |
| `RECENT_COMPLETED_ORDERS_UNSETTLED` | both (advisory when scheduled) | non-test orders completed in the last `commercial_billing.transitions.recent_completion_seconds` (900) with no settled (charged/excluded) fee record |
| `OPEN_WALLET_HOLDS` | to monthly | active wallet reservations or `reserved_minor > 0` |
| `PENDING_TOPUPS` | to monthly | wallet top-ups `pending_verification` |
| `NEGATIVE_WALLET` | to monthly | wallet balance below zero |
| `UNRESOLVED_FINANCE_INCIDENT` | to monthly | `commercial_finance_incidents.resolved_at IS NULL` |
| **`ACTIVE_PURCHASED_ADDON`** | to monthly | a purchased PAYG add-on period (`business_addon_purchases.period_ends_at > now`) is running; details list `sku`, `features`, `period_ends_at` |
| `PLAN_VERSION_NOT_PUBLISHED` | to monthly | chosen plan version missing or unpublished |
| `OPEN_SUBSCRIPTION_INVOICE` | to PAYG | an `open` subscription invoice exists (also: scheduling is refused while one exists for the boundary) |
| `PENDING_SUBSCRIPTION_PAYMENT` | to PAYG | payment `pending_verification` |
| `OPEN_PAYMENT_EXCEPTION` | to PAYG | subscription payment exception `open` |
| `NO_PAID_BOUNDARY` | scheduling to PAYG | coverage already ended: nothing to wait for, switch now |
| `SCHEDULING_NOT_SUPPORTED` | scheduling to monthly | only monthly -> PAYG can be scheduled |

**v1 add-on decision (supersedes MT-10 "honour and union" for v1).** No approved way exists to honour, convert, credit or refund a running purchased add-on, so a PAYG -> monthly switch is **blocked** while any purchased period is running, even if the target plan contains the feature (the money would still be unconverted). Nothing is terminated, refunded or confiscated; the blocker disappears when the period ends. Monthly -> PAYG has no add-on blocker (purchases are PAYG-only).

## Endpoints (`/api/v1/superadmin/billing-model`, success `{data}`, errors `ApiResponse::error`)

| Method and path | Purpose |
|---|---|
| `GET businesses/{b}/readiness` | dry run (see above); also returns `transitions_enabled` |
| `GET businesses/{b}/history` | current model, model history, last transitions, pending transition with its `recovery` plan, subscription summary, `paid_boundary`, published plan versions |
| `GET transitions?status=pending|scheduled|blocked|...&business_id=&per_page=` | paginated list |
| `POST businesses/{b}/switch` | immediate switch. Body: `to` (`payg`\|`monthly_subscription`), `reason` (>=5), `idempotency_key` (or header `Idempotency-Key`), `plan_version_id` (to monthly), `pricing_choice` (`payg_terms`\|`keep_current`, to PAYG), optional `cancel_pending_transition_id` (fallback below). `201`, replay `200` with `meta.replayed=true`. `409 COMMERCIAL_MODEL_NOT_READY` carries `error.details.blockers[]` |
| `POST businesses/{b}/transitions` | schedule monthly -> PAYG at the end of the latest paid period (the date is computed, never chosen). Body: `reason`, `idempotency_key`, `pricing_choice` |
| `POST transitions/{t}/cancel` | `reason`, optional `lock_version`. Idempotent. Renewal invoicing resumes |
| `POST transitions/{t}/reschedule` | `reason`, `idempotency_key`, optional `pricing_choice`, `lock_version`. Re-computes the boundary |
| `POST transitions/{t}/retry` | optional `reason`, `lock_version`. `409 COMMERCIAL_MODEL_TRANSITION_STILL_BLOCKED` (with blockers) when it still cannot run |

Idempotency: a key is unique per restaurant. Same key + same input returns the original; same key + different input is `422 IDEMPOTENCY_KEY_REUSED`. Other codes: `COMMERCIAL_MODEL_FORBIDDEN` (403), `REASON_REQUIRED`, `IDEMPOTENCY_KEY_REQUIRED`, `PLAN_VERSION_REQUIRED`, `PRICING_CHOICE_REQUIRED`, `PRICING_NOTHING_TO_KEEP` (422), `COMMERCIAL_MODEL_CHANGED_THIS_SECOND` (409: history rows are numbered by whole seconds and never back-dated; retry in a second), `COMMERCIAL_MODEL_TRANSITION_NOT_PENDING`, `COMMERCIAL_MODEL_TRANSITION_NOT_BLOCKED`, `COMMERCIAL_MODEL_TRANSITION_VERSION_CONFLICT`, `COMMERCIAL_MODEL_RESCHEDULE_NOT_APPLICABLE`, `COMMERCIAL_MODEL_RESCHEDULE_NOOP`.

## What a switch does and never does

* PAYG -> monthly: `MonthlyEnrollmentService::enrollWithContext` (history row `monthly_subscription`, `SubscriptionService::start`, audit), in the caller's transaction. The restaurant's EXISTING trial continues (`trial_ends_at` is never rewritten or restarted). After trial expiry the first (initial) invoice is due immediately and grace (72 h) starts at the switch (MT-7, A-2). The first invoice is issued INSIDE the switch by `SubscriptionInvoiceService::issueDue` (the scheduled `subscriptions:issue-invoices` rule, so it finds it and issues nothing more; only while monthly servicing is on; a failure is logged and left to the scheduled run, never undoing the switch). The owner window (`GET /billing/subscription/model-transition`) returns `first_invoice: {due_at, due_now, grace_ends_at}` (amount = the chosen `plans[].price.amount_minor`); the switch response returns `first_invoice: {id, invoice_number, amount_minor, currency, due_at, status}` (null while a running trial is outside the lead window). Each switch raises a customer notice `billing_model_switched_to_payg` / `billing_model_switched_to_monthly`; a subscription closed by a switch raises no `subscription_cancelled` notice, and a monthly notice is suppressed (`billing_model_changed`) once the restaurant is on PAYG (QA-BILL-2, QA-BILL-13). The wallet is untouched, read-only afterwards.
* Monthly -> PAYG: PAYG pricing is established (`BillingModeService::establishPaygPricing`: current PAYG terms, or keep the current percentage), a `payg` history row is written, the subscription is closed (`cancelled_at = execution time`, no refund, no money movement, paid periods kept), the wallet reopens, no new trial.
* History rows carry `previous_model`, `readiness_snapshot`, `source_transition_id`, `grace_granted`; `effective_from` is the real execution time (MT-3).
* Order pins, commissions, wallet balance/ledger, payments, statements and refunds are never read-modified (MT-8, MT-9; tested).
* **No repeated free time (A-2):** grace is allowed only for a restaurant's first subscription ever (`business_subscriptions.grace_allowed`, mirrored on the history row as `grace_granted`); a later switch back to monthly starts a subscription with `grace_allowed = false` and never a new trial.

## `MonthlyEnrollmentService` (shared with onboarding)

`App\Domain\CommercialBilling\Subscriptions\MonthlyEnrollmentService::enroll(Business $business, SubscriptionPlanVersion $version, string $actorId, string $reason, string $source, ?CarbonImmutable $now = null): BusinessSubscription`

One atomic unit inside the caller's transaction (business row lock, history `monthly_subscription` at the real time, `SubscriptionService::start`, audit). It never starts or extends a trial (trial dates belong to the approval path and are mirrored from `businesses.trial_ends_at`), never writes the legacy zero-amount `subscriptions` row, never creates commission pricing, never touches the wallet. `source = 'onboarding'` additionally accepts a brand-new restaurant that resolves as legacy weekly only because it has no billing history; any other source requires the restaurant to be on PAYG (`COMMERCIAL_MODEL_UNSUPPORTED_SOURCE` otherwise). Throws `TransitionException` (`COMMERCIAL_MODEL_ALREADY_MONTHLY`, `...UNSUPPORTED_SOURCE`, `...CHANGED_THIS_SECOND`) or `SubscriptionException` (`PLAN_VERSION_NOT_PUBLISHED`).

## Recovery process for a blocked (or failed) scheduled transition

The executor re-validates at the effective time. If readiness fails the row becomes `blocked` with every reason (`blocked_reasons`, `recovery_notes`, `block_attempts`), a `billing_model_transition_blocked` event is recorded for the SuperAdmin audience in the notification outbox (delivery stays disabled; copy is an unapproved draft), and **nothing is switched or retried**. `GET businesses/{b}/history` returns `pending.recovery` with the available actions:

1. **Blockers resolved -> `retry`.** Runs the transition now (history row at the real time). Still blocked -> `409 ..._STILL_BLOCKED`, attempt counted. Idempotent once executed.
2. **Premise gone -> `superseded`** automatically on the next run/retry: the model changed, a different subscription is now current, or coverage was extended past the boundary (a later period was paid or granted). It never executes.
3. **`cancel`.** Keeps the restaurant monthly; renewal invoicing resumes immediately.
4. **`reschedule`.** Moves to the *current* end of the paid period; only possible while that is still in the future.
5. **Subscription ended and no renewal invoice was generated** (the period lapsed while the transition was pending, so the restaurant has no active subscription): `recovery.subscription_lapsed = true`. Options: fix blockers and `retry` (leave for PAYG); or `cancel` -> the next invoice job issues a *reactivation* invoice (or the SuperAdmin issues one); or the immediate-switch fallback. `reschedule` is refused here (`..._RESCHEDULE_NOT_APPLICABLE`).
6. **Immediate-switch fallback.** `POST switch` with `cancel_pending_transition_id` of a *blocked or failed* transition cancels it and switches in one transaction (audited, no refund); a `scheduled` one must be cancelled explicitly first. If the switch is refused (blockers) the cancel is rolled back.

All recovery calls are audited (`billing_model.transition_{scheduled,blocked,failed,cancelled,rescheduled,executed,superseded}`, `billing_model.switched`, `billing_model.monthly_enrolled`) in `commercial_audit_records` with actor, reason and the before/after values.

## Operations

* Job: `php artisan commercial:execute-transitions` (summary: due/executed/blocked/superseded/failed; exit 1 only on unexpected failures).
* Rollback: the migration `2026_12_13_000001_create_business_commercial_model_transitions_table` refuses `down()` while any transition row or history row with transition details exists (audit evidence is never dropped).
