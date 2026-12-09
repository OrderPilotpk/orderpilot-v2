# SuperAdmin subscription controls API (monthly billing, Phase 4 workstream P4c)

Spec: `docs/superpowers/specs/2026-12-09-monthly-billing-design.md` §8.6, §8.7, §7.5, §9.6, §14.2, §25.1 (A-2, A-3, A-4). Code: `App\Domain\CommercialBilling\Subscriptions\Admin\*`, `SubscriptionService::uncancel`, `SuperAdminSubscriptionControlController`, routes in `backend/routes/subscription_lifecycle.php`.

All routes are under `/api/v1/superadmin/subscription-billing/businesses/{business}/subscription` and sit behind `auth:sanctum` + `EnsureSuperAdmin` (which enforces 2FA). A restaurant owner or manager gets 403; no tenant route exposes any of this. Success is `{ "data": ... }`; failures are `{ "error": { "code", "message", "details" } }`. Money is integer minor units (PKR). No tax fields.

## Rules that apply to every mutation

| Rule | Behaviour |
|---|---|
| Rollout gate | A mutation answers `409 SUBSCRIPTION_SERVICING_DISABLED` while `commercial_billing.monthly.servicing_enabled` is off. Reads (`GET`) always work. |
| Pending billing-model transition | `409 COMMERCIAL_MODEL_TRANSITION_PENDING` while a PAYG <-> monthly transition is `scheduled` or `blocked` for the restaurant. Implemented against the `PendingTransitionGuard` interface; the default `TableBackedPendingTransitionGuard` reads `business_commercial_model_transitions` only when that table exists (before it exists nothing is pending). The transitions workstream may bind its own implementation (`bindIf`). |
| Reason | `reason` is required (3 to 500 characters) and is stored on the audit rows. |
| Optimistic lock | `lock_version` (integer, from the detail read) is required on cancel, uncancel, complimentary, plan change and its removal. A stale value is `409 SUBSCRIPTION_VERSION_CONFLICT`. |
| Idempotency | Optional `Idempotency-Key` header (1 to 120 of `A-Za-z0-9._:-`; `422 IDEMPOTENCY_KEY_INVALID`), **required for complimentary periods** (`422 IDEMPOTENCY_KEY_REQUIRED`). The key is stored on one `subscription.admin_command` audit row, written in the same transaction as the change and checked under the business row lock. The same key with the same request replays: HTTP 200, `data.replayed: true`, nothing changes (the key is checked before `lock_version`). The same key with a different request: `409 IDEMPOTENCY_KEY_REUSED`. Keys are scoped to the restaurant. Without a key, commands are still naturally idempotent where the state allows (cancel of an already cancelling subscription, uncancel of a subscription that is not cancelling, a second assignment is refused). |
| Lock order | business row -> (service) subscription row -> invoice. The business lock is taken first, then the service takes the subscription lock (spec §17). |
| Audit | Every command writes its domain audit row (`subscription.started`, `subscription.cancel_at_period_end`, `subscription.cancelled_immediately`, `subscription.cancellation_withdrawn`, `subscription.complimentary_period_granted`, `subscription.plan_change_scheduled`, `subscription.plan_change_cancelled`) plus one `subscription.admin_command` row (command, fingerprint, result, reason, actor, idempotency key). |
| Unknown restaurant | `404 BUSINESS_NOT_FOUND`. A restaurant without a current subscription: `404 SUBSCRIPTION_NOT_FOUND` (never created implicitly); a closed one: `409 SUBSCRIPTION_CLOSED`. |

Mutation response shape: `{ "data": { "result": {...}, "replayed": false, "detail": <detail> } }` with `201` for assign, complimentary and schedule-plan-change, `200` otherwise.

## Routes

### `GET .../subscription` detail (Business 360)

Always available. Returns:

- `billing_model` (`payg | monthly_subscription | legacy_weekly | null`), `servicing_enabled`, `transition_pending`, `can_assign`.
- `subscription` (null when the restaurant never had one; otherwise the current one, else the latest closed one): `id`, `lock_version`, `is_current`, `state` (derived), `status` (state, since, covered_until, grace_ends_at, cancel flags), `started_at`, `trial_ends_at`, `grace_allowed`, `timezone`, `plan_version`, `cancellation` (`at_period_end`, `effective_at`, `reason`, `closed`), `scheduled_change` (`plan_version`, `effective_period_start`, `notice_at`, `price_delta_minor`), `coverage_timeline` (every period including voided and complimentary: `source`, `reason`, `voided`, `void_reason`, `plan_version`), `invoices_summary` (counts, open amount, latest), `plan_version_history`, `transitions` (derived-state transitions).
- `actions`: booleans the UI may offer now (`cancel_at_period_end`, `cancel_immediately`, `uncancel`, `complimentary`, `schedule_plan_change`, `cancel_plan_change`). The server still enforces every rule.

Feature grants stay on their own routes (`.../feature-grants`, unchanged).

### `POST .../subscription` assign and activate

Body `{ plan_version_id (uuid), reason }`. A thin wrapper over `SubscriptionService::start`. It **never switches a billing model**. Refusals:

| Code | Status | When |
|---|---|---|
| `BUSINESS_NOT_APPROVED` | 409 | the restaurant is not approved |
| `SUBSCRIPTION_NOT_MONTHLY` | 409 | the model history is not monthly (`details.billing_model` = `payg` or `legacy_weekly`); use the billing-model transition |
| `SUBSCRIPTION_ALREADY_CURRENT` | 409 | a current subscription exists |
| `PLAN_VERSION_NOT_AVAILABLE` | 422 | version missing, not published, or its plan archived (private plans are assignable) |

The restaurant's own trial is kept (`trial_ends_at` is the business's, never extended). A restaurant that had a subscription before gets `grace_allowed: false` and the trial date is never reset (A-2). After the transaction commits the initial invoice is issued through `SubscriptionInvoiceService::issueDue` when due (inside the invoice lead window of the trial end, or at once without a trial); `result.invoice_id` is null otherwise and the hourly job issues it later.

### `POST .../subscription/cancel`

Body `{ mode: "period_end" | "immediate", reason, lock_version, confirm_immediate? }`. `period_end` (default choice in the UI): cancellation takes effect at the end of everything covered; no more invoices; a scheduled plan change is dropped (and its cancelled event raised). `immediate` is exceptional, ends coverage now and needs `confirm_immediate: true` (`422 IMMEDIATE_CANCELLATION_NOT_CONFIRMED`). **No money moves** (`result.money_movement: "none"`; refunds and reversals are separate records, §8.7). A closed subscription answers `409 SUBSCRIPTION_CLOSED`.

### `POST .../subscription/uncancel`

Body `{ reason, lock_version }`. Withdraws a **pending** cancellation at period end (spec A-3):

- allowed only while `cancel_at_period_end` is set and the effective instant has not been reached (the effective instant itself is closed: coverage intervals are half-open);
- `409 SUBSCRIPTION_CLOSED` once the cancellation took effect or the subscription was closed, and for any immediate cancellation: **no resurrection**; start a new subscription (assign) instead, which gets no second grace and no second trial;
- restores only what the cancellation took (`cancel_at_period_end`, `cancelled_at`, `cancel_reason`). A plan change the cancellation dropped is **not** restored; schedule it again, with its notice;
- idempotent: a subscription that is not cancelling is returned unchanged;
- after the commit `issueDue` runs, so a renewal invoice already inside its lead window is issued (`result.invoice_id`).

No lifecycle event: a cancellation at period end raises no owner notice (the `subscription_cancelled` notice is raised only when the derived state becomes `cancelled`, and the notice staleness rule already suppresses it as `cancellation_withdrawn`), so there is nothing to withdraw and no new event kind was added.

### `POST .../subscription/complimentary`

Body `{ months (1-12), reason, lock_version }` plus the **required** `Idempotency-Key`. Over `SubscriptionService::grantComplimentary`: a `complimentary` period starting at `max(now, covered_until)`. It appears on the coverage timeline with its reason. Refused after closure (`SUBSCRIPTION_CLOSED`). Granting while a cancellation at period end is pending extends coverage and moves the cancellation date to the new end (the intent is kept).

### `GET .../subscription/plan-change/preview?plan_version_id=&customer_consent=`

Read only. Returns `from`, `to` (id, name, version, price_minor), `price_delta_minor`, `direction` (`upgrade | downgrade | same_price`), `notice_days` (30), `earliest_effective_start` (now + 30 days; now when `customer_consent=1`) and `suggested_effective_start` (the first renewal boundary at or after it).

### `POST .../subscription/plan-change`

Body `{ plan_version_id, effective_start (ISO-8601), reason, lock_version, confirm_price_delta_minor, consent_reference? }`. The price difference the administrator saw must be confirmed (`409 PLAN_CHANGE_PRICE_CONFIRMATION_MISMATCH`, `details.price_delta_minor`). Rules (service, D-7/D-13, A-4): effective start at least 30 days after the notice, or now when a customer consent reference (e.g. a support ticket) is recorded (`PLAN_CHANGE_NOTICE_TOO_SHORT`, 422); later than the start of every non-void invoice and every live period (`PLAN_CHANGE_TOO_EARLY`, 422); one scheduled change at a time (`PLAN_CHANGE_ALREADY_SCHEDULED`); not for a cancelling subscription (`SUBSCRIPTION_CANCELLING`); not the same version (`PLAN_CHANGE_SAME_VERSION`); target must be published and not archived (`PLAN_VERSION_NOT_AVAILABLE`). The 30-day minimum is applied to downgrades too (stricter than spec §8.6, which names price increases only). **There is no immediate plan change in v1**: the pinned version changes only when a period at or after the effective start exists, with no proration, overlap or credit. The owner-facing notice is the `subscription_plan_change_scheduled` lifecycle event (recorded as a notice; delivery stays disabled by `notices_mode`).

### `DELETE .../subscription/plan-change`

Body `{ reason, lock_version }`. Cancels the scheduled change while no invoice for it was issued (`PLAN_CHANGE_NOT_SCHEDULED` 409, `PLAN_CHANGE_ALREADY_APPLIED` 409). Raises `subscription_plan_change_cancelled`.

## Error codes (summary)

`SUBSCRIPTION_SERVICING_DISABLED`, `COMMERCIAL_MODEL_TRANSITION_PENDING`, `SUBSCRIPTION_VERSION_CONFLICT`, `IDEMPOTENCY_KEY_REQUIRED`, `IDEMPOTENCY_KEY_INVALID`, `IDEMPOTENCY_KEY_REUSED`, `REASON_REQUIRED`, `VALIDATION_ERROR`, `BUSINESS_NOT_FOUND`, `BUSINESS_NOT_APPROVED`, `SUBSCRIPTION_NOT_FOUND`, `SUBSCRIPTION_CLOSED`, `SUBSCRIPTION_NOT_MONTHLY`, `SUBSCRIPTION_ALREADY_CURRENT`, `PLAN_VERSION_NOT_AVAILABLE`, `IMMEDIATE_CANCELLATION_NOT_CONFIRMED`, `CANCELLATION_NOT_WITHDRAWABLE`, `COMPLIMENTARY_MONTHS_INVALID`, `PLAN_CHANGE_*` (above).

## State rules

```
no subscription --assign--> current (trialing | active | grace | expired by the clock)
current --cancel(period_end)--> current + cancel pending --uncancel--> current
                                          \--effective instant--> closed (current_guard null)   [no way back]
current --cancel(immediate)--> closed                                                           [no way back]
closed --assign--> a NEW subscription (grace_allowed = false, trial never repeated)
```

## Verification

SQLite: `php artisan test --compact tests/Feature/MonthlyPhase4`. PostgreSQL: `bash scripts/disposable-pg-test.sh phpunit.pgsql.xml --filter PostgresMonthlyAdminControlsRaceTest` (added to the CI filter). UI: `frontend/src/features/superadmin/finance/subscriptions/` (`SubscriptionActions.tsx` dialogs), real-backend journey `frontend/e2e/subscription/admin-controls-real.spec.ts` (seeder `php artisan dev:seed-monthly-admin-controls`, screenshots in `docs/billing/phase4-screenshots/controls-*.png`).
