# PHASE 7 — Commercial access lifecycle, grace, pausing and recovery (report)

**Plan:** Master Plan V1.1, Phase 7 (§4.2, §8 "Zero / insufficient balance", §11 `business_service_access_transitions`, T13–T16) · **Contract:** `docs/billing/BILLING_POLICY_CONTRACT_V1.md` §2, W-5d, §11, **new §11a (L-1 … L-11)**, §12, §13.11, §15.3, §16
**Date:** 2026-11-13 · **Status:** STOPPED — AWAITING RE-REVIEW (review round 1 applied, §10). Phase 8 not started. Draft PR #108.

```text
PHASE:        7 — Commercial access lifecycle, grace period, pausing and recovery
BRANCH:       feat/phase-7-commercial-access-lifecycle (new, isolated)
BASE HEAD:    92cbc4f (feat/phase-6-entitlements, Draft PR #107 — unchanged, unmerged)
NEW COMMITS:  e9b888f (implementation), b3ecc3a (docs), review round 1 (§10)
PR:           Draft #108 https://github.com/OrderPilotpk/orderpilot-v2/pull/108 (base feat/phase-6-entitlements)
STAGING/PROD: NONE. No deployment, no shared database, no production access, no env change.
FLAGS:        COMMERCIAL_ACCESS_LIFECYCLE_MODE=off (new, default), COMMERCIAL_ACCESS_GRACE_HOURS unset (new, no default);
              COMMERCIAL_ADDON_PURCHASES_ENABLED=false, COMMERCIAL_PAYG_COMMISSION_V2=false, META_BILLING_CAPTURE_ENABLED=false (untouched)
```

## 1. Trace (read before any change)

| Entry point | Finding before Phase 7 |
|---|---|
| Dashboard access | `EnsureBusinessMember` → suspended (`is_active=false`) → 403 `BUSINESS_SUSPENDED` first; then `isTrialExpired() && !canUseDashboard()` → 403 `TRIAL_EXPIRED` for **weekly** only. `AuthService` login: pending/rejected → suspended → weekly expired. PAYG owners are never locked out (kept). |
| Public storefront | `StorefrontTenantResolver` resolves only active, approved restaurants (else 404). `EnsureStorefrontTrialActive` → `canUseStorefront()`: weekly expired → 403 `TRIAL_EXPIRED`; **expired PAYG open regardless of funds** (contract §11 gap, Phase 0 pitfall 8). Order tracking (`orders/{id}/status`) is outside that middleware. |
| QR / web ordering | `placeOrder` / `placeWebOrder`: one transaction, business row lock, idempotency replay, then `CommercialOrderIntakeGuard::assertIntakeAllowed` (weekly `CommercialBillingAccountControl` restriction). QR/web orders are never commissioned and never touch the wallet. |
| WhatsApp AI admission | `ProcessConversationMessage`: `is_active` → `isAiEnabled()` (expired PAYG needs `expiredPrepaidMayTakeAiOrders` = funds ≥ admission floor) → no model call when off. `CreateOrderTool` → `createFromCart`: business lock → intake guard → order → `holdWalletCommission` → `WalletOrderLifecycle::reserveForOrder` holds the **exact** fee under the wallet lock, or the whole order rolls back (`ORDERING_TEMPORARILY_UNAVAILABLE`). Already exact and immediate — Phase 7 must stay out of it. |
| Wallet state changes | Every mutation (credit, hold, resize, settle, release, reversal, add-on debit) goes through `WalletService::execute` (wallet row lock, idempotency). Callers lock business → wallet. Top-up verify/reverse: `WalletTopUpService` (SuperAdmin, audited). Only reversals can make a balance negative (D5). |
| SuperAdmin suspension | `toggleBusinessStatus` flips `is_active` + suspension metadata and revokes tokens. Independent of billing. |
| Queues / scheduler | `routes/console.php` jobs (statements, order-billing reconciliation, AI financialization …). No access-state job, no durable access state. |
| Notifications | Only auth mails and the internal `BusinessIncidentService` / `BotAlertMail` (platform-owner ops incidents: no uniqueness, no reason, no audit trail). **No customer billing notification channel exists**; none was added. |
| KDS | `kds.station` routes act on existing orders only. |

Root causes: (1) no durable commercial-access state or transition history; (2) the expired-PAYG storefront has no funding-aware policy; (3) a negative wallet raises nothing for SuperAdmin.

## 2. What was built

### 2.1 Activation (requirement 3, 6; L-1)
`config/commercial_billing.php` → `access_lifecycle`:

| Setting | Env | Default |
|---|---|---|
| mode | `COMMERCIAL_ACCESS_LIFECYCLE_MODE` | **`off`** — nothing recorded, behaviour identical to Phase 6 |
| grace length | `COMMERCIAL_ACCESS_GRACE_HOURS` | **unset** — no default; whole hours 1..720 |
| storefront policy | `COMMERCIAL_ACCESS_{GRACE,PAUSED}_{TABLE_QR,WEB}` | PROPOSED: grace `open`/`open`, paused `closed`/`closed` |

`observe` records state, transitions and incidents without restricting anything (shadow mode). `enforce` applies the storefront policy **only** with an explicit grace length; without one it behaves as observe (`policy_configured: false`). Malformed values never restrict. **72 h appears only in tests, as a labelled test value.**

### 2.2 Durable, auditable state (requirement 1; L-2, L-5)
- `business_commercial_access_states` — one row per PAYG restaurant: state, reason, the latest grace episode (start, end, hours pinned at start, mode at start, funding marker), last sequence. It is also the per-restaurant lock.
- `business_commercial_access_transitions` — append-only, immutable model (update/delete refused), unique `(business_id, sequence)`: from/to, reason, trigger (`wallet_change` / `scheduled_reconciliation` / `manual`), grace times and hours, policy mode, available funds, admission floor, wallet transaction id, funding marker.
- `CommercialAccessLifecycle::decide()` derives the state from the row + live wallet + clock (read-only; exact to the second). `reconcile()` records a change once under `SELECT … FOR UPDATE` on the state row, taken after any business/wallet lock (no inversion); nothing changed → nothing written.
- Triggers: `WalletService::execute` registers `DB::afterCommit` → `walletChanged()` (never for a replay or rollback; never throws — the money already committed); `commercial:reconcile-access-lifecycle` every 5 min (`withoutOverlapping`, `onOneServer`) for time-based transitions and repair.

### 2.3 States and precedence (requirements 2, 12; L-3)
`healthy` (funds ≥ admission floor; or pricing unreadable — an OrderPilot problem, never a shortfall) → `grace` (short) → `paused` (grace elapsed) → `healthy` on funding. Running trials are `healthy (TRIAL_ACTIVE)`; weekly / unapproved are `not_applicable`. Suspension, approval, security and tenant checks run first at every entry point and are untouched; the lifecycle never writes `is_active`.

### 2.4 WhatsApp AI orders (requirement 4; L-4)
No change to the admission path. Grace is not an input anywhere in it. Proven: an expired, unfunded trial refuses the first paid AI order one second after the trial ends with no job run; a PKR 30 wallet refuses a PKR 100 commission and admits a PKR 25 one; a forged `healthy` row on an empty wallet admits nothing and a forged `paused` row on a funded wallet refuses nothing; the queue worker makes no model call in grace.

### 2.5 Storefront / QR / web (requirement 6; L-6)
`assertPublicOrderingAllowed()` in both public order transactions, after the idempotency replay (a retried existing order is always returned) → 403 `ONLINE_ORDERING_PAUSED`, customer-safe text, no billing detail. The menu stays readable and carries `restaurant.onlineOrdering {tableQr, web, pausedMessage}`. Unaffected: existing orders and fulfilment, tracking, table visits/service requests, dashboard orders, KDS, inbox, login, billing, top-ups.

### 2.6 Grace clock and recovery (requirements 7, 9; L-7, L-8)
- A new shortfall continues the previous episode's clock unless verified, non-reversed top-up money **grew** since it started (a money marker, not a timestamp, so same-second events are ordered exactly). Hold churn, released holds, commission refunds and recalled money never reset it; past the end → `paused` at once (`GRACE_ALREADY_USED`).
- An episode recorded in `observe` gets a full grace when `enforce` starts (no surprise pause at switch-on).
- Recovery: verified funds reaching the floor → `healthy`; trial dates and every historical wallet row unchanged (asserted row by row).

### 2.7 Negative wallet → finance incident (requirement 8; L-9)
`commercial_finance_incidents` (`wallet_negative_balance`): open → acknowledged (optional, while the debt remains; still outstanding) → cleared (balance ≥ 0 again; a fact) → resolved (SuperAdmin, 3–500 character reason, **only after clearance**). The opening and clearing transactions are traced from the ledger, or recorded as `unresolved`. At most one uncleared per restaurant/kind (partial unique index, PostgreSQL + SQLite). Opening facts immutable. **No automatic charge, hold or debit** to recover the debt; the negative balance simply keeps positive holds refused (W-5b) and the restaurant in grace/paused. Corrected in review round 1 (§10).

### 2.8 Endpoints (L-10)
Tenant (owner/manager): `GET /api/v1/billing/access`; `/workspace` + `commercial_access`. SuperAdmin: `GET …/commercial-billing/businesses/{business}/access-lifecycle`, `GET …/finance-incidents?status=`, `POST …/finance-incidents/{incident}/resolve` (30/min).

### 2.9 Deliberately not done
Any customer/owner notification (no channel approved); alerts (trial D−4/D−2, wallet 50/90 %, Meta 80/100 %) — not in this phase's requested scope; frontend/UI (Phase 8); SuperAdmin policy editor (Phase 9); enabling the lifecycle anywhere; mirroring incidents into the ops "Business Issues" e-mail; any change to approval, trial, pricing, commission, add-ons, Meta capture, legacy weekly billing.

## 3. Proposed policy decisions (need product sign-off — none is assumed)

| # | Decision | Built default | Recommendation |
|---|---|---|---|
| P1 | Grace length | **none** (must be set) | 72 h per plan §2.2, after a staging `observe` run |
| P2 | Channels during grace | QR open, web open | keep both open (non-costly, no commission) |
| P3 | Channels when paused | QR closed, web closed | per plan §4.2; product may keep dine-in QR open (supported by config) |
| P4 | Supplemental order at an already-open table visit while paused | treated as new intake (refused) | confirm; alternative: allow within an open visit |
| P5 | Restaurant's own dashboard orders while paused | allowed (not public, not commissioned) | keep |
| P6 | What counts as "new funding" for a fresh grace | growth of verified, non-reversed top-up money | keep; holds/refunds never reset |
| P7 | Rollout | off → observe (staging) → enforce | observe ≥ 1 week on staging, review transitions |
| P8 | Who is told, and how | nobody (no channel) | owner dashboard banner (Phase 8); e-mail only if approved |
| P9 | Finance incident visibility | SuperAdmin API only | also surface in SuperAdmin UI (Phase 9); optional ops e-mail |
| P10 | Debt from a negative wallet | only offset by later verified top-ups (ledger arithmetic); no automatic charge | confirm the wording shown to owners |

## 4. Files

| File | Change |
|---|---|
| `app/Domain/CommercialBilling/Access/{CommercialAccessLifecycle, CommercialAccessDecision, CommercialAccessPolicySettings, CommercialAccessPausedException, CommercialFinanceIncidentService}.php` | new |
| `app/Models/{BusinessCommercialAccessState, BusinessCommercialAccessTransition, CommercialFinanceIncident}.php` | new (transition immutable; incident write-once) |
| `database/migrations/2026_11_18_000001_create_commercial_access_lifecycle_tables.php` | new (3 tables + partial unique index) |
| `app/Console/Commands/CommercialReconcileAccessLifecycleCommand.php`, `routes/console.php` | new command, scheduled every 5 min (no-op while off) |
| `app/Http/Controllers/Api/V1/{CommercialAccessController, CommercialAccessAdminController}.php`, `routes/api.php` | 1 tenant + 3 SuperAdmin routes |
| `app/Domain/CommercialBilling/Wallet/WalletService.php` | after-commit lifecycle hook (no money logic changed) |
| `app/Http/Controllers/Api/V1/StorefrontController.php` | policy check in both public order paths; `onlineOrdering` on the menu |
| `app/Services/WorkspaceService.php` | + `commercial_access` |
| `config/commercial_billing.php` | + `access_lifecycle` (off) |
| `tests/Feature/Phase7/CommercialAccessLifecycleTest.php`, `tests/PostgresConcurrency/PostgresCommercialAccessLifecycleConcurrencyTest.php` | new |
| `tests/PostgresConcurrency/wallet_worker.php` | + `reconcile_access` action |
| `tests/Feature/Phase1/BillingContractTargetSpecTest.php` | T15 target **executable** (skip removed) |
| `tests/Feature/Phase1/BillingBaselineCharacterizationTest.php` | `legacy_…_storefront_stays_open` → default-off invariant (still green) |
| `docs/billing/BILLING_POLICY_CONTRACT_V1.md` | §11a and related rows |

## 5. Migration and rollback impact

- **Additive only:** three new, empty tables and one partial unique index on one of them. No existing table altered, no backfill, no existing row read-modified-written, no historical ledger row touched. Verified on PostgreSQL 16 and SQLite.
- **Deploy impact with defaults:** none in behaviour. While `off`, no row is written, `decide()` returns `not_applicable / LIFECYCLE_OFF`, every channel stays open; the scheduled command exits immediately; the wallet hook returns after one config read. Additive JSON only: `/workspace.commercial_access`, menu `restaurant.onlineOrdering` (both open).
- **Kill switch (no deploy):** set `COMMERCIAL_ACCESS_LIFECYCLE_MODE=off` → Phase 6 behaviour at once. Rows are kept; switching back on resumes from them (a restaurant whose recorded grace has elapsed and is still short is paused again).
- **Code rollback:** revert the commit, then `migrate:rollback --step=1` drops the three tables. Their history (transitions, incidents) is lost — export it first if the lifecycle was ever on. No wallet, order, pricing or trial data depends on them.
- **Not run on any shared, staging or production database.**

## 6. Test evidence (Windows 11, PHP 8.2.12; throw-away `pgvector/pgvector:pg16` container on 127.0.0.1:55432 — the local PostgreSQL service on 5432 was not touched)

### 6.1 Results

| Suite | Result |
|---|---|
| `tests/Feature/Phase7` (SQLite) | **19 passed** (231 assertions) |
| `tests/Feature/Phase1` (SQLite) | **28 passed, 0 skipped** — T15 now executable (was the only skip of the suite) |
| Full backend suite (SQLite), `BAILEYS_GATEWAY_URL=http://localhost:3001 APP_URL=http://localhost php artisan test` | **2,678 passed, 0 skipped, 0 failed** (16,995 assertions) = 2,658 (Phase 6) + 19 new + T15 |
| `PostgresConcurrency`, `migrate:fresh`, run 1 / run 2 | **92 / 92 passed** (88 baseline + 4 new) |
| `PostgresCommercialAccessLifecycleConcurrencyTest` rerun on the same non-fresh DB | 4 passed (rerun-safe) |
| `PostgresFinancialCycle`, fresh DB | 2 errors, 4 failures, 1 skipped — the **unchanged pre-existing baseline** (Phases 0–6) |
| On PostgreSQL (APP_ENV=testing, DB → container): Phase 7 / Phase 1 / Phase 6 / Phase 3 / `PrepaidAccessPolicyTest` / `WalletOrderIntegrationTest` / `StorefrontTrialExpiredTest` / `StorefrontWebOrderingTest` | 19 / 28 / 18 / 23 / 15 / 18 / 9 / 10 passed (PG insert counters on the Phase 7 tables confirm the engine) |
| Migration on PostgreSQL 16: migrate → rollback (with 4 transitions, 1 incident, 10 wallet rows present) → migrate | 3 tables dropped and recreated; the 10 wallet rows untouched; partial index present |
| Pint `--test` on every new/changed PHP file except `StorefrontController.php`, `WorkspaceService.php`, `routes/api.php` (non-compliant on the base; only Phase 7 lines added, not reformatted) | passed |
| Frontend | **not run: no frontend file changed** in this phase |

Two notes on how the evidence was obtained:
- The first full `PostgresConcurrency` run had 1 error + 1 failure in the older `PostgresWalletConcurrencyTest` (`PAYG_PRICING_IMPACT_CONFIRMATION_REQUIRED … 4 restaurants`). Same cause as Phase 3 §9.2: the suites share one database and run alphabetically; my new suite left 4 restaurants on *global* prices, and the activation safeguard correctly refused a later global-terms save. Fixed in my test (explicit `payg_override` at the Phase 3 terms), then 92/92 twice.
- Running feature suites with `phpunit.pgsql.xml` (APP_ENV `pgsql.testing`) fails SuperAdmin routes with 403 (2FA enforcement keys on `environment('testing')`), independent of this phase. The PostgreSQL feature runs above used a temporary, uncommitted copy of `phpunit.xml` with only the DB settings pointed at the container (deleted afterwards).

### 6.2 What the tests prove
- **Default off:** no row, no transition, no incident (even after a reversal into debt); the scheduled command reports off; QR and web orders succeed for an expired, unfunded restaurant; the menu shows both channels open.
- **Enforce without a grace length** never pauses (30 days later still grace, `policy_configured: false`). Malformed hours/mode/channel values never restrict.
- **AI orders (T13/T14):** see §2.4; plus the real queue job makes **no model call** in grace and keeps the inbound message.
- **T15:** grace recorded by the wallet change that caused it (`INSUFFICIENT_FUNDS`, trigger `wallet_change`, ends exactly +72 h); at 72 h − 1 s QR and web are accepted; at 72 h, with no job run, both are 403 `ONLINE_ORDERING_PAUSED` with the friendly message and no "wallet" in the body; the menu still loads with `onlineOrdering` false; two scheduler runs record `grace → paused (GRACE_ELAPSED)` exactly once; an accepted AI order is completed and settles. The Phase 1 target does the same through the real signup → approval → 14-day trial path, and an idempotent retry of an accepted web order still returns it.
- **Configurable policy:** grace web closed / paused QR open behaves exactly so.
- **Recovery:** a pending claim changes nothing; SuperAdmin verification records `→ healthy (FUNDED)` naming the credit; QR, web and AI resume; trial dates and every earlier wallet row are byte-identical; ledger integrity ok.
- **No grace reset:** hold → grace; release → healthy; new hold 60 h later continues the same clock (ends at +72 h); after +72 h a new shortfall is paused at once (`GRACE_ALREADY_USED`); a new verified top-up gives a fresh grace; 7 contiguous transitions.
- **Observe → enforce:** an observe episode 100 h old is not enforced, then gets a full 72 h once enforcement starts (re-anchored, recorded with mode `enforce`).
- **T16:** suspended, then funded: commercially healthy, but storefront 404, login 403 `BUSINESS_SUSPENDED`, bot off, `is_active` untouched; only SuperAdmin reactivation reopens.
- **Paused restaurant keeps:** login, wallet, billing orders/overview, restaurant orders, `/billing/access`, `/workspace`, top-up submission, dashboard orders.
- **Finance incidents:** one incident with the reversal that caused it, audited; scheduler ×3 → still one, no new wallet rows; partial top-up → still open and still in grace; covering top-up → cleared; owner 403, short reason 422, SuperAdmin resolve, identical replay, conflicting 409; opening facts immutable. During the trial: incident opened, trial stays healthy, a 0 % order still admitted (D5).
- **Idempotency / immutability:** 5 reconciles + 2 command runs → 1 transition; transition update and state delete refused. **Legacy weekly:** not applicable, no row, `TRIAL_EXPIRED` storefront unchanged. **Pricing unreadable** and **running trial:** never a shortfall. **Tenant scope:** owner/manager yes; operator, another tenant and non-SuperAdmins refused.
- **PostgreSQL:** 8 parallel reconciliations → exactly 1 transition; top-up ∥ 3 order holds ∥ 4 reconciliations → final state healthy, exactly one `paused → healthy`, contiguous sequence, balances exact, no overspend, integrity ok; 3 parallel reversals of one top-up ∥ 5 reconciliations → one reversal, one incident, no recovery charge, a second burst changes nothing; 2 simultaneous top-ups ∥ 4 reconciliations → one recovery, no flapping, trial untouched.

### 6.3 Negative controls (each reintroduced, then restored; file hashes verified)

| Defect reintroduced | Result |
|---|---|
| No row lock on the state row (PostgreSQL) | the parallel-reconciliation / incident races fail **3 of 3 runs** |
| Every shortfall treated as new funding (grace reset by hold churn) | the no-reset test fails |
| Storefront web check removed | 5 tests fail (Phase 7 + the T15 target) |
| Grace admits an AI order without its hold | 6 tests fail |

## 7. Financial / access invariants

| Invariant | Result | Evidence |
|---|---|---|
| Grace never admits an AI order the wallet cannot cover | pass | AI admission tests; worker test |
| Unfunded expired trial refuses paid AI orders immediately | pass | 1 s after trial end, no job run |
| Suspension wins over funding and the lifecycle | pass | T16 test (storefront 404, login 403, bot off) |
| Dashboard, billing, top-ups, history, existing orders kept when paused | pass | paused-restaurant test, T15 |
| Recovery never restarts the trial nor changes past charges | pass | row-by-row ledger comparison; PG simultaneous top-ups |
| No money moved by the lifecycle; no automatic debt recovery | pass | ledger row counts in incident tests (SQLite + PG) |
| One transition per change; one incident per episode under concurrency | pass | PG parallel tests |
| Ledger integrity (`verifyIntegrity`) | pass | every PG test |
| Legacy weekly unchanged | pass | weekly test + existing suites |
| No AI / Meta wallet source (A-1, §13.9) | pass | unchanged Phase 1/5 invariants green |

## 8. Risks / open questions (ranked)

1. **Product sign-off needed before `enforce`** (§3 P1–P4, P8). Until then nothing is restricted.
2. **Grace starts when first recorded.** After a trial ends, the clock starts at the first evaluation (≤ 5 min with the scheduler; immediately on any wallet change). If the scheduler stops, a trial-end grace never expires (fails open). Monitor the scheduled job.
3. **Supplemental table orders** are refused while paused (P4) — a diner mid-visit could be affected at the exact pause second.
4. **Menu read cost** while tracking: about five extra queries per menu view (billing mode, state row, pricing preview, wallet). Fine for current volumes; cache if needed.
5. **No notification**: owners learn of grace/pause only via the dashboard API until Phase 8.
6. **Incidents are SuperAdmin-API only** (no UI until Phase 9; not mirrored into the ops e-mail).
7. Re-enabling after a long `off` period pauses restaurants whose recorded grace elapsed (by design; documented kill-switch semantics).

## 9. Next phase (recommendation only — not started)
Phase 8 (restaurant UI): display `commercial_access` (grace countdown, paused banner, "top up to resume"), storefront pause message from `onlineOrdering`, paid-but-paused add-on wording. Before that: product decisions §3, then a staging `observe` run.

## 10. Review round 1 (PR #108 at `b3ecc3a`) — corrections

### 10.1 Findings → outcome

| # | Finding | Fix |
|---|---|---|
| 1 (P1) | `resolve()` accepted an incident whose wallet was still negative. The default (unresolved) queue then hid it, while `syncNegativeBalance()` still treated it as uncleared and refused a replacement: an outstanding debt could vanish from SuperAdmin monitoring. | **Resolution now requires actual clearance.** While `cleared_at` is null, `resolve()` returns 409 `FINANCE_INCIDENT_NOT_CLEARED`; the model also refuses saving `resolved_at` without `cleared_at` (backstop). **Acknowledgement is a separate action** (`POST …/finance-incidents/{incident}/acknowledge`, note 3–500 chars, SuperAdmin, audited, replay-safe; 409 `FINANCE_INCIDENT_ALREADY_ACKNOWLEDGED` / `…_ALREADY_CLEARED`). It records that staff know, and the incident **stays outstanding**. States: open → acknowledged → cleared → resolved. Because resolved ⇒ cleared, an uncleared incident is always in the default queue, and a later negative episode always gets a new incident. The queue adds the filters `outstanding` and `acknowledged`, each row's `current_balance_minor`, and `outstanding_total`. Writers are ordered by a row lock on the incident: the sync locks the uncleared incident under the restaurant's state-row lock, and acknowledge/resolve lock it too. |
| 2 (P1) | `syncNegativeBalance()` used the transaction id of whichever callback ran. If the reversal's own after-commit evaluation was missed, a later transaction (for example a zero-amount hold) was recorded as the cause. | **The cause is traced from the ledger.** A row crossed below zero iff `balance_after_minor < 0` and its own previous balance (`balance_after_minor − balance_delta_minor`) was ≥ 0. That is a fact of the row, so no ordering is needed. The opening transaction is the latest such row; the clearing transaction is the latest row that crossed back. Rows have UUID ids and second-precision timestamps. If several crossings share the latest second, or an opposite crossing is later (contradicting the current balance), the cause is recorded as **`unresolved`** and no transaction is named. The callback's id is only recorded in the audit (`reported_wallet_transaction_id`, `reported_matches`). `opening_balance_minor` is the balance right after the causing row; the new `detected_balance_minor` is the balance when it was recorded. Zero-amount activity can never be a crossing (its previous balance equals its after-balance). |

### 10.2 Files changed in this round

| File | Change |
|---|---|
| `app/Domain/CommercialBilling/Access/CommercialFinanceIncidentService.php` | ledger-traced attribution (`crossing()`), `acknowledge()`, clearance-gated `resolve()`, incident row locks |
| `app/Models/CommercialFinanceIncident.php` | acknowledged status, `outstanding()`, cause constants, write-once acknowledgement, resolve-needs-clearance backstop |
| `database/migrations/2026_11_18_000001_create_commercial_access_lifecycle_tables.php` | + `opening_cause`, `detected_balance_minor`, `acknowledged_at/_by_id`, `acknowledgement_note`, `clearing_cause`. **Amended in place:** this unmerged migration has only ever run on throw-away databases. Still additive; rollback unchanged. |
| `app/Http/Controllers/Api/V1/CommercialAccessAdminController.php`, `routes/api.php` | acknowledge route; 409 mapping; queue filters, current balance, `outstanding_total` |
| `tests/Feature/Phase7/FinanceIncidentLifecycleTest.php` | new, 7 tests |
| `tests/PostgresConcurrency/PostgresCommercialAccessLifecycleConcurrencyTest.php`, `wallet_worker.php` | + 3 races; `acknowledge_incident` / `resolve_incident` worker actions |
| `docs/billing/BILLING_POLICY_CONTRACT_V1.md` | W-5d, L-9, L-10, §12 codes |

`COMMERCIAL_ACCESS_LIFECYCLE_MODE` stays `off`; no grace length is configured. 72 h appears only as a labelled test value.

### 10.3 Results (final code of this round)

| Suite | Result |
|---|---|
| `tests/Feature/Phase7` (SQLite) | **26 passed** (342 assertions) = 19 + 7 new |
| `tests/Feature/Phase1` (SQLite) | **28 passed, 0 skipped** |
| Full backend suite (SQLite) | **2,685 passed, 0 skipped, 0 failed** (17,106 assertions) = 2,678 + 7 |
| `PostgresConcurrency` on two **new** disposable containers (`migrate:fresh` each) | **95 / 95 passed** both runs (88 baseline + 7 Phase 7) |
| `PostgresCommercialAccessLifecycleConcurrencyTest` rerun on the same non-fresh DB | 7 passed |
| `PostgresFinancialCycle` | 2 errors, 4 failures, 1 skipped: unchanged pre-existing baseline |
| Phase 7 / Phase 1 feature tests on PostgreSQL (APP_ENV=testing, temporary uncommitted config; engine confirmed by PG insert counters) | 26 / 28 passed |
| Pint on the changed files | passed |

New tests prove:
- **Resolving while negative** is refused three times in a row (same and different reasons), and nothing changes. The incident stays in the default, `outstanding` and `open` queues with its current balance.
- **Acknowledgement** works: the same note replays, a different note is 409, and the incident is still listed as outstanding (`acknowledged`). Resolving remains refused.
- **A partial top-up** (−30,000 → −20,000) leaves the same incident outstanding, and no second incident opens.
- **The covering top-up** clears it, traced to that credit (`identified`). A late acknowledgement is then 409 `ALREADY_CLEARED`; resolve, replay and a conflicting resolution behave as specified. A later negative episode opens a new outstanding incident. The model backstop refuses a direct resolution without clearance.
- **A missed reversal callback** followed by a zero-amount hold and its release: the incident names the reversal, with balance −30,000. The audit shows the callback reported the zero hold (`reported_matches: false`).
- **The scheduler** recovers a missed opening and a missed clearing with the true transactions. Three crossings within one second give `unresolved` with no transaction; a clearing in its own second is `identified`. On the normal path the reported id matches.
- **PostgreSQL races:**
  - 4 parallel resolutions + 3 parallel acknowledgements + 2 reconciliations while negative: every resolution gets `NOT_CLEARED`; one acknowledgement is recorded and two replay; still outstanding.
  - Two partial top-ups (20,000 each on −30,000) in parallel with 4 resolutions and 2 reconciliations: at most one real resolution, never before clearance. The clearing names the one credit that crossed zero; the balance is exactly 10,000; it is eventually resolvable, with replay and conflict as specified; ledger integrity ok.
  - A missed reversal callback, then three parallel zero-amount holds (each callback reporting its own id), then parallel schedulers: one incident naming the reversal.

### 10.4 Negative controls (each reintroduced, then restored; file hashes verified)

| Defect reintroduced | Result |
|---|---|
| Resolution allowed while negative (service rule and model backstop removed) | 2 SQLite tests fail; the PostgreSQL resolution race fails |
| Opening/clearing taken from the reported callback transaction | 2 SQLite tests fail; the PostgreSQL missed-callback race fails **3 of 3 runs**. A first version of that race also ran reconcilers in parallel, and they could win and mask the defect, so it was restructured to be deterministic. |

### 10.5 Remaining risks (updated)

1. **Unresolved causes.** With second-precision timestamps and no ledger sequence, several zero-crossings of one wallet within one second leave the cause `unresolved` (shown as such, never guessed). A strict per-wallet ledger sequence would remove this; that is a change to the wallet table, so it was not done here.
2. **Acknowledged debts can stay open indefinitely** by design. There is no automatic write-off or collection; product must define how a debt that is never covered is closed (§3 P10). Today it can only be cleared by verified funds.
3. Unchanged from §8: sign-off needed before `enforce`; grace starts when first recorded; supplemental table orders while paused; menu read cost while tracking; no notifications; incidents are API-only until the SuperAdmin UI (Phase 9).
