# PHASE 10 — Integration & release validation (report)

**Plan:** Master Plan V1.1 — Phase 10 (legacy migration / cohort cutover, *approval required*), Phase 11 (release gate), §13 QA matrix T01–T40, §21.4 permission gates · **Contract:** `BILLING_POLICY_CONTRACT_V1.md` §13 (invariants), §14 (migration and cutover), §15 (open sign-offs)
**Date:** 2026-11-14 · **Status:** STOPPED — AWAITING REVIEW. Phase 11 not started. **Release readiness: NOT READY** (§9).

```text
BRANCH:       feat/phase-10-integration-release-validation (from feat/phase-9-superadmin-billing-controls @ 14af637)
PR:           Draft, base feat/phase-9-superadmin-billing-controls (PRs #107-#110 unchanged)
STAGING/PROD: NONE. No deployment, no shared or production database, no live migration or backfill.
MIGRATIONS:   NONE added in this phase.
FLAGS:        all OFF in the repository. The E2E script switches prepaid billing, PAYG v2 and lifecycle "observe" ON only inside
              its own disposable server process; nothing is written to an .env file.
```

## 1. Requirement checklist

| # | Requirement (brief / plan) | Status | Evidence |
|---|---|---|---|
| 1 | Read plan Phase 10, cutover/release requirements and the contract | **Done** | Plan Phase 10 is *legacy migration / cohort cutover — approval required*; Phase 11 is staging/limited rollout/production gate; contract §14. See "Scope decision" below. |
| 2 | Audit the stacked integration #107-#110 vs `develop` | **Done** | §2 |
| 3 | Financial lifecycle correctness (signup → trial → top-up → pins → hold/settle/release/refund/reverse → incidents → grace/pause → PAYG/weekly isolation) | **Done with gaps** | `Phase10/PaygLifecycleIntegrationTest` (SQLite and PostgreSQL), §3 |
| 4 | Reproduce and resolve the six `PostgresFinancialCycle` failures | **Done** | §4 |
| 5 | Migrations and rollback on disposable PostgreSQL | **Done** | `PostgresBillingMigrationRollbackTest`, §5 |
| 6 | Backend, PostgreSQL concurrency, financial-cycle, dashboard, storefront suites | **Done** | §6 |
| 7 | Seeded browser E2E, Restaurant and SuperAdmin | **Done (10/10)** | `frontend/e2e/phase10-billing-release.spec.ts`, §7 |
| 8 | Authorization, accessibility, audit logs, flag behaviour, safe rollback review | **Done** | §8 |
| 9 | Migration dependency matrix, release checklist, rollback procedure | **Done** | §5, §10, §11 |
| 10 | Dry-run per-business legacy cutover report; backfill | **NOT built — by design** | Plan marks Phase 10 *approval required*; contract §14 needs counts-only production inventory first (plan §21.4 Track C, "not yet authorized") and a per-business conversion policy that is a product decision. No write, backfill or conversion exists in this PR. |

**Scope decision.** The brief's title ("Integration & release validation") spans the plan's Phase 10 and Phase 11. I did the validation, the defect resolution and the release documents. I did **not** invent a conversion policy or write a cutover/backfill: that needs the owner-authorised production inventory and per-cohort decisions (§9, blockers B3/B4). A read-only dry-run report can be built once those are authorised; it needs real legacy data to be meaningful.

## 2. Integration audit (stack vs `develop`)

`develop` is `65a945e` (PR #106, billing Phases 1-5). The stack is **13 commits ahead, 0 behind**; merge-base = `develop`, so no rebase is pending.

| PR | Phases | Schema | Notes |
|---|---|---|---|
| #107 | 6 entitlements / add-on catalog | **`2026_11_17_000001`** `addon_catalog_versions`, `business_addon_purchases` | purchases switched OFF |
| #108 | 7 commercial access lifecycle | **`2026_11_18_000001`** `business_commercial_access_states`, `..._transitions`, `commercial_finance_incidents` (+ partial unique index) | mode `off`, no grace default |
| #109 | 8 restaurant billing UI | none | reads `/billing/summary` |
| #110 | 9 SuperAdmin PAYG controls | none | read-only endpoints; test-safety guards |

Migration dependency matrix (everything the stack added; Phases 1-5 are already in `develop`):

| Migration | Creates / alters | Depends on | Rollback (`down`) | Data lost on rollback |
|---|---|---|---|---|
| 2026_11_17_000001 | `addon_catalog_versions` (unique `sku,version`), `business_addon_purchases` (FK `businesses` cascade, FK `addon_catalog_versions`; idempotency + period uniques) | `businesses` | drops both, newest first | purchase rows and catalog versions (none exist while purchases are OFF) |
| 2026_11_18_000001 | `business_commercial_access_states` (PK = FK `businesses`), `..._transitions` (FK, unique `business_id,sequence`), `commercial_finance_incidents` (FK, queue indexes, partial unique open-incident index) | `businesses` | drops the index, then the three tables | state/transition/incident history (export first; nothing references them) |

No migration touches an existing table's rows; both are additive. No existing table references the new tables. Wallet ledger, top-ups, pricing versions, statements and legacy weekly tables are untouched. Frontend API compatibility: Phase 8/9 clients use only new read endpoints and existing Phase 5-7 endpoints; the dashboard build, `tsc` and 1136 tests pass against them. Legacy weekly behaviour is unchanged: a weekly restaurant cannot hold wallet funds (`WALLET_NOT_PREPAID`), has no wallet movement, and is counted only as "legacy" in the PAYG overview (`PaygLifecycleIntegrationTest`, E2E).

## 3. Financial lifecycle validation

`Phase10/PaygLifecycleIntegrationTest` takes one restaurant through the real HTTP signup and approval, the real order lifecycle and the real SuperAdmin endpoints with a deterministic clock, asserting after each step that the wallet equals the sum of its immutable ledger (`verifyIntegrity` + independent SQL sums + the SuperAdmin read model). It also runs on PostgreSQL. Steps verified:

signup pending (no trial, no pricing, no money) → approval gives **exactly 14 days from the approval instant**, 0% trial version, repeat approval **409** with unchanged dates → day-3 top-up credited, trial unchanged → order created 1 s before the end is pinned at 0% and **stays free after completing past the end**, top-up not consumed → post-trial order: Rs 2,000 items + Rs 200 delivery holds Rs 100 (5 % of items only), settles once, a repeated completion adds no second debit → cancel releases the hold → SuperAdmin-only full commission refund exactly once (owner 403, repeat 409) → recalled top-up leaves the wallet negative, incident opens, owner 403 on acknowledge, resolve refused while negative (409), recovery top-up clears it, resolve succeeds → read model shows no mismatch → under an **explicit test policy** (enforce, grace 2 h; no default exists) the wallet at zero is `grace`, then `paused` after the configured hours.

Gaps found by auditing the QA matrix against the suite (every T-id mapped to a test body):

| Result | Ids |
|---|---|
| Covered before this phase | T01-T13, T15-T17(partial)-T20, T22-T24, T26, T32, T33, T38, T39 |
| **Added in this phase** | T27 (insufficient funds stays locked, ledger untouched), T28 (paid add-on keeps its paid expiry when the wallet reaches zero), T31 (manager/operator/outsider cannot purchase, no money moves) — `Phase10/AddonAccessGapTest`; T02/T04-T07/T09/T10/T14-T16 re-proven end to end in the lifecycle test |
| Partial | T14 (grace for non-costly features beyond QR/web), T17/T18 (1,000/1,001 boundary at the real default and template category are not asserted together), T21 (missing pass-through consent incident), T37 (history preserved on conversion, but no cutover exists), T40 (upgrade-path field) |
| **Not built** | **T34** wallet 50/90 % alerts, **T35** trial D-4/D-2 notifications, **T36** Meta 80/100 % alerts (no alert/notification code exists), T29/T30 (auto-renew and renewal cancel — intentionally not built) |

Observation (product decision, not changed): the owner "AI provider calls" API returns the call's provider cost (`provider_cost_usd/pkr`) but, correctly, not the managed fee or billable total. Plan §5.5 treats AI cost as internal; whether restaurants should see provider cost needs a decision.

## 4. The six `PostgresFinancialCycle` failures

Reproduced identically on `ffba501` and on this branch with the verified runner (6 failed / 5 passed / 1 skipped). Causes — **all six are stale tests; none is a wallet/commission defect**:

| Test | Actual cause | Class |
|---|---|---|
| prepaid full cycle | asserted a settled **spend reservation**; the managed runtime has not created one since commit `26d9a7a` ("decouple AI runtime", `authorizeManagedRuntime()` returns approved) | stale contract |
| missing billing configuration fails closed before HTTP | asserted the runtime denial the same commit removed | stale contract |
| insufficient prepaid budget denies before HTTP | same | stale contract |
| incomplete metering protects reservations | `findOrFail` of a reservation that no longer exists masked the real exception | stale contract |
| scheduled commands idempotent | asserted a settled reservation | stale contract |
| API endpoints return authoritative data | (a) owner API no longer exposes managed-fee/billable total (deliberate), (b) admin overview reports internal provider cost now, (c) `SUPERADMIN_2FA_REQUIRED` missing from `phpunit.pgsql.xml` (403), (d) the prepaid test's statement period was hard-coded to Sept 2026 while the call used the real clock — it silently stopped matching |  stale contract + 2 fixture defects |

Fix (tests/config only, no production code): the tests now pin the **current** contract — no reservation is created or settled, the call itself is financialized, legacy `authorize()` still fails closed (billing configuration required, insufficient budget) and is asserted directly, the owner API must **not** expose fee/billable total, the overview asserts internal provider cost, the clock is pinned into the statement period, 2FA is disabled in the PG test config. Nothing was removed or skipped; three tests were renamed to say what they now prove. Result: **11 passed, 1 skipped** (the BYOK live smoke needs a real credential — unchanged).

**Release blocker B1 (product decision, not fixed here):** the cause behind five of these is that the managed AI runtime has **no spend gate or per-restaurant budget** (plan §21.3 item 6, "unbounded managed AI runtime"). That was a deliberate decoupling, but a runaway conversation can generate provider cost with no ceiling. A budget/rate-limit policy that "does not surprise-charge customers" must be decided before any rollout.

## 5. Migration validation on disposable PostgreSQL

`PostgresBillingMigrationRollbackTest` (guarded runner, fresh container): rolls back **every billing migration of the stack (2026_11_12 … 2026_11_18, 12 migrations) newest-first**, asserts all 10 added tables and `businesses.trial_started_at` are gone, that pre-existing tables (`businesses`, wallets, ledger, top-ups, pricing versions, billing modes, users) and a probe business survive, re-applies everything, asserts all 10 tables/the column/the partial unique index are back, and that a second `migrate` is a no-op. 50 assertions, passing.

## 6. Test evidence (Windows 11, PHP 8.2.12, Node 24; disposable `pgvector/pgvector:pg16` containers on 127.0.0.1:55xxx, one per run, removed afterwards)

| Suite | Result |
|---|---|
| Laravel full suite (SQLite) | **2769 passed** (17 873 assertions) |
| PostgreSQL `PostgresConcurrency` (incl. migration rollback, live guard, cost, Phase 9 races) | **102 passed** (1455 assertions) |
| PostgreSQL `PostgresFinancialCycle` | **11 passed, 1 skipped** (was 5 passed / 6 failed) |
| PostgreSQL `PostgresFinancialReads` (Phase 8 + 9 + 10 feature tests on the PostgreSQL engine) | **38 passed** (492 assertions) |
| Dashboard Vitest / `tsc` / build | **1136 passed** (121 files) / clean / OK |
| Storefront Vitest / `tsc` | **119 passed** / clean |
| Seeded browser E2E | **10 passed** (§7) |
| Pint on changed PHP | passes |

One flake found and fixed: `PostgresPrepaidAdminReadCostTest` hit a unique-slug collision once in a full run (`uniqid()` can repeat within a microsecond); it now uses random tags and passed repeatedly afterwards.

## 7. Seeded browser E2E

`bash scripts/disposable-pg-test.sh --exec bash scripts/e2e-run.sh` starts a throw-away PostgreSQL, seeds synthetic data (`tests/E2E/seed.php`: SuperAdmin; a funded post-trial restaurant with owner + manager and a pending claim; a restaurant left negative by a recalled top-up with an open incident; a legacy weekly restaurant), serves the API (`php -S`) and the dashboard (Vite), runs Playwright in Chromium, then stops everything. Ten flows pass: funded owner sees the exact wallet (a pending claim is not money); manager sees it with add-funds disabled; negative wallet shown plainly; weekly restaurant gets no wallet; **real signup → pending → SuperAdmin approval = exactly 14 days → repeat approval 409 → new owner signs in and sees the trial**; SuperAdmin PAYG health, list and drill-down agree with the seeded ledger (no mismatch); incident acknowledged through the confirmation dialog with a **double click producing exactly one audited acknowledgement**; a pending claim verified (balance 1,000 → 1,600, ledger matches, replay does not credit twice); weekly restaurant outside the cohort; an owner gets **403** on the SuperAdmin API. Screenshots: `docs/billing/phase10/`. Two real findings while building it: self-registered owners must verify their email before signing in (the E2E replaces the mail click with a fixture script for `@e2e.test` addresses in the disposable DB only), and approval requires the legacy `plans` catalogue (decision D4) — a database without it returns 500 instead of a clean error; every real database has it, so this is noted, not changed.

## 8. Review notes

- **Authorization:** SuperAdmin endpoints 403 for owner/manager/operator/outsider and 401 anonymous (Phase 9 tests + E2E); incident actions and commission refunds SuperAdmin-only; add-on purchase owner-only (T31 added); top-up verification refuses self-verification; tenant drill-down tests keep restaurants apart.
- **Accessibility:** component-level assertions (roles, names, labelled tables, `aria-pressed`, alerts, dialog focus return) from Phase 9; Chromium visual pass at 1280/390 px in Phase 9 (screenshots). Not covered: Firefox/WebKit, a real screen reader.
- **Audit logs:** acknowledgement/resolve/refund/approval/price changes write audit rows; E2E proves one row for a double submission.
- **Feature flags:** `Phase10/BillingFlagDefaultsTest` — with no billing variable set, every activation flag is OFF, grace length is `null`, no add-on is sellable, Meta pass-through and auto-renewal report "not implemented".
- **Safe rollback:** see §11.

## 9. Release-readiness assessment — **NOT READY for any live rollout**

Engineering evidence is green and reproducible; what remains are decisions and unbuilt features, not test failures.

| ID | Blocker | Needs |
|---|---|---|
| B1 | Managed AI runtime has no spend gate / per-restaurant ceiling (§4) | product decision on budget/rate limit |
| B2 | Alerts not built: wallet 50/90 %, trial D-4/D-2, Meta 80/100 % (T34-T36); plan Phase 7/11 gate needs delayed-notification and negative-wallet alerting | build + owner copy approval |
| B3 | Legacy cutover (plan Phase 10) not started: no inventory, dry-run report, conversion policy | owner authorisation of counts-only production inventory (§21.4 Track C) and per-cohort policy |
| B4 | Existing uncapped/converted cohort exposure unknown (`PHP_INT_MAX` fallback, plan §21.3 item 8) | the same inventory |
| B5 | Staging-only evidence missing: Meta billing month/timezone per WABA, real provider invoices reconciliation, 1,000/1,001 at the real default | staging with real-like data (Phase 11) |

Outstanding product approvals (contract §15, unchanged): default commission confirmation and whether any existing tenant moves; maximum order value; grace length and per-channel grace/pause policy and notifications; add-on SKUs, prices, periods, cancellation/refund, auto-renew and the purchases flag; Meta pass-through enablement and billing-owner source; Meta capture retention; trial-length setting for legacy; Meta billing month. Also: whether owners should see AI provider cost (§3).

## 10. Release checklist (to be executed by the owner, in staging first — nothing here was run against staging)

1. Merge order #107 → #108 → #109 → #110 → this PR, each only after its own review; no PR is merged by this work.
2. Take a verified database backup. Run `php artisan migrate --pretend` and review the two additive migrations; run them in a maintenance window. No backfill is required (flags OFF).
3. Deploy with **all flags OFF**: `COMMERCIAL_PREPAID_BILLING_ENABLED`, `COMMERCIAL_PAYG_COMMISSION_V2`, `COMMERCIAL_ADDON_PURCHASES_ENABLED`, `COMMERCIAL_ACCESS_LIFECYCLE_MODE=off`, no `COMMERCIAL_ACCESS_GRACE_HOURS`, `META_BILLING_CAPTURE_ENABLED` per its own approval. Confirm via SuperAdmin → Finance → PAYG → Pricing & Features.
4. Smoke: legacy weekly restaurant orders and statements unchanged; PAYG tab loads empty/healthy; no `ledger mismatch`.
5. Resolve blockers B1-B5 and obtain the §9 approvals in writing.
6. Staging: run `scripts/e2e-run.sh`-equivalent seeded flows against a staging clone, the PostgreSQL suites, and the plan Phase 11 end-to-end list; then lifecycle mode `observe`, shadow reports, cohort-by-cohort enablement with owner communication.
7. Production flags only on explicit written authorisation.

## 11. Rollback procedure

| Situation | Action |
|---|---|
| A flag turned on misbehaves | Turn that flag OFF (config/env + cache clear). Wallets and ledgers are append-only and stay; no data is deleted. `prepaid_enabled=false` never reverts restaurants already prepaid (by design). |
| Lifecycle `observe`/`enforce` blocks intake wrongly | Set `COMMERCIAL_ACCESS_LIFECYCLE_MODE=off` — immediate, no migration. |
| A wrong commission was charged | SuperAdmin full refund (decision D6): a compensating reversal entry, never a delete. |
| A wrong top-up credit | SuperAdmin reversal; a resulting negative wallet raises an incident and is recovered by a verified top-up. |
| Schema rollback needed | Only if nothing uses the tables: export `commercial_finance_incidents`/transitions/states and add-on tables, then `php artisan migrate:rollback --step=2` (validated on PostgreSQL; both `down()` are exact inverses). |
| Application rollback | Redeploy the previous release; the additive tables are ignored by older code. |

## 12. Risks

- Everything above ran on disposable databases with synthetic data; no staging or provider evidence exists (B5).
- The legacy cutover is the highest-risk workstream and has no code yet (B3/B4).
- Alerts are absent: a negative or empty wallet is visible only in the UI today (B2).
- The E2E uses a Windows-specific browser path and process cleanup; it is a release-validation tool, not a CI job.
