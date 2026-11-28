# PHASE 2 — Approval, fixed trial and unified access policy (report)

**Plan:** `ORDERPILOT_COMMISSION_PAYG_MASTER_IMPLEMENTATION_PLAN_V1_1.md` (§21 binding) · **Contract:** `docs/billing/BILLING_POLICY_CONTRACT_V1.md`
**Date:** 2026-11-12 · **Status:** STOPPED — AWAITING REVIEW (review round 1 applied, §9). Phase 3 not started. Draft PR #102.

## 1. Branch and scope

| | |
|---|---|
| Branch | `feat/phase-2-trial-approval-access` |
| Base | `b21b436` = head of `docs/phase-1-billing-contract` (Draft PR #100), itself based on `develop` `2e81c9e` |
| PR | Draft, **base `docs/phase-1-billing-contract`** (stacked on #100, so the diff shows only Phase 2). Retarget to `develop` only after #100 is merged. |
| Not in scope / untouched | commission rates, the PKR 75 cap, admission semantics (Phase 3); add-ons; grace (Phase 7); PR #56; PR #101 (Track B). |

## 2. Root causes addressed → change

| Contract rule | Root cause in `develop` | Change |
|---|---|---|
| D3: one approval, 409 on repeat | `approveBusiness` had no state guard; re-approval reset `trial_ends_at` and the subscription. | New `App\Domain\Business\Services\BusinessApprovalService::approve()`: inside one `DB::transaction` it takes a row lock (`lockForUpdate`) on the business; anything not `pending` → `BusinessApprovalException` → **409** `BUSINESS_ALREADY_APPROVED` / `BUSINESS_NOT_PENDING`. |
| D3: fixed 14 days | `trial_days` read unvalidated; PAYG trial length came from a mutable platform setting. | PAYG: `PAYG_TRIAL_DAYS = 14`; any other `trial_days` → **422** (`VALIDATION_ERROR`, `error.details.trial_days`). Legacy weekly: whole number 0..365, otherwise 422. (Direct SuperAdmin creation: see §9, review round 1.) |
| D3: immutable dates | Nothing prevented later edits. | New nullable `businesses.trial_started_at` (additive migration `2026_11_13_000002`). `Business::booted()` throws `TRIAL_DATES_IMMUTABLE` if `trial_started_at`/`trial_ends_at` change once `trial_started_at` is set. Archive → restore → approve keeps the original dates and pricing. |
| T03: atomic approval | Approval was saved before provisioning; `FAILED` / `TEMPLATE_NOT_CONFIGURED` left an approved, unpriced business. | Approval, trial dates, provisioning (its own transactions become savepoints) and the compatibility subscription run in one transaction. If the business can't be priced, it rolls back → **409** `COMMERCIAL_PRICING_NOT_PROVISIONED`, and the business stays `pending`. |
| Phase 1 finding | On re-approval the provisioner checked the weekly template before existing pricing, so it falsely reported `template_not_configured`. | `CommercialPricingProvisioner` now checks `ALREADY_PRICED` first. |
| §4 reject | `rejectBusiness` could flip an approved, trialing business to rejected. | `BusinessApprovalService::reject()`, same lock: only `pending` → `rejected`, otherwise 409 `BUSINESS_NOT_PENDING`. |
| D4: subscription compatibility | Any active paid `Subscription` disabled trial expiry. | For prepaid (PAYG) businesses, `isTrialExpired()` / `isTrialActive()` ignore subscriptions. A PAYG approval writes a compatibility row with amount 0 and status `trialing`. Legacy weekly semantics are unchanged (contract S-4). `app:check-subscription-expirations` (still unscheduled) now skips PAYG businesses (S-5). |
| D5: negative wallet | `WalletService::reserve` refused a 0 hold when available < 0. | A zero hold is allowed on a negative wallet. Any positive hold still needs that much available. |
| Access status consistency | During the trial, `status().wallet_state` was `insufficient` even for a funded wallet (the 0% trial version has no cap → `PHP_INT_MAX`). | `maximumExposureMinor()` evaluates the pricing at `trial_ends_at` while the trial is active: "funded" means "covers the first paid order". Every other caller already gates on an expired trial, so their behaviour is unchanged. |
| Windows Defender fixture | The test wrote a real web-shell line, which Defender quarantined. | `UploadExtensionSafetyTest` writes a **harmless** PHP script; `finfo` still detects `text/x-php`, so the test proves the same rule. **Defender untouched, no exclusions.** `Get-MpComputerStatus.RealTimeProtectionEnabled = True` throughout; no new detection after the change. |
| SuperAdmin UX | `BusinessesListPage` only `console.error`'d a failed approve/reject. A refused approval would look like a dead button. | It now shows the server's message (`window.alert`, same as Business 360 already did). |

## 3. Files

**Application (backend):**
- new `app/Domain/Business/Services/BusinessApprovalService.php` (+ `BusinessApprovalException`, `BusinessApprovalResult`)
- `app/Http/Controllers/Api/V1/SuperAdminController.php` (approve/reject delegate to the service; `storeBusiness` trial length + `trial_started_at`)
- `app/Models/Business.php`
- `app/Domain/CommercialBilling/CommercialPricingProvisioner.php`
- `app/Domain/CommercialBilling/Wallet/WalletService.php`
- `app/Domain/CommercialBilling/Access/BusinessAccessPolicy.php`
- `app/Console/Commands/CheckSubscriptionExpirationsCommand.php`
- new migration `database/migrations/2026_11_13_000002_add_trial_started_at_to_businesses_table.php`

**Frontend:** `src/features/superadmin/pages/BusinessesListPage.tsx` (+3 lines); new test `src/__tests__/approvalRefusalIsShown.test.ts`.

**Tests (backend):**
- `tests/Feature/Phase1/BillingContractTargetSpecTest.php`: Phase 2 targets converted from skipped to executable, plus new targets for immutability, restore, reject, the platform-setting override, legacy validation and the expiry job.
- `tests/Feature/Phase1/BillingBaselineCharacterizationTest.php`: retired the 5 legacy tests whose targets are now executable; re-scoped the 2 that the weekly cohort keeps (S-4) explicitly to weekly businesses.
- `tests/Feature/WalletOrderIntegrationTest.php`: +D1 boundary-second test.
- new `tests/PostgresConcurrency/PostgresBusinessApprovalConcurrencyTest.php`, plus `approve_business`/`reject_business` actions in `wallet_worker.php`.
- new `tests/Support/ConfiguresCommercialPricingTemplate.php`.
- Updated to the new contract:
  - `ApprovalAppliesCommercialPricingTest`: 3 tests rewritten. "Approve again" now expects 409; "missing/incomplete template" now expects 409 with the business left pending.
  - `TrialAndApprovalTest`: configures the template; simulates expiry by moving the clock instead of editing trial dates.
  - `EmailVerificationTest`: configures the template.
  - `UploadExtensionSafetyTest`: the fixture.

**Docs:** `docs/billing/BILLING_POLICY_CONTRACT_V1.md` (implemented codes no longer PROPOSED; restore/reject rows; traceability ✔ for Phase 2) and this report.

No Phase 3 change: `test_legacy_launch_fallback_terms`, `test_legacy_current_fee_includes_delivery_and_is_capped` and `test_legacy_a_capless_override_blocks_a_funded_restaurant_after_the_trial` still pass unchanged, and the D2/T12/D6/T15 targets stay skipped.

## 4. Tests — commands and results (Windows 11, PHP 8.2.12, Node 24.22)

| Command | Result |
|---|---|
| `php artisan test tests/Feature/Phase1` | **26 passed, 4 skipped** (Phase 3/7 targets) |
| Targeted: `--filter='Phase1\|TrialAndApproval\|ApprovalApplies\|WalletOrderIntegration\|EmailVerification\|Prepaid\|SuperAdminDirectCreation\|UploadExtension\|StorefrontTrial\|PremiumFeature'` | **325 passed, 4 skipped** |
| Full backend `BAILEYS_GATEWAY_URL=http://localhost:3001 APP_URL=http://localhost php artisan test` (local `.env` leak overrides, see Phase 1 §4) | **2546 passed, 4 skipped, 0 failed** (15,786 assertions), final run on the submitted code. Phase 1 branch was 2535 passed / 12 skipped / 2 failed (Defender). |
| `phpunit -c phpunit.pgsql.xml --testsuite PostgresConcurrency` on a **fresh** PostgreSQL 16 (`pgvector/pgvector:pg16`, throw-away container) | **OK (69 tests, 747 assertions)**: 65 baseline + 4 new |
| `--filter PostgresBusinessApprovalConcurrencyTest` | **OK (4 tests, 92 assertions)**: 8 parallel approvals → exactly 1; approve vs reject ×3 rounds → one consistent state each; top-up reversal racing 6 zero holds + 6 paid holds → every zero hold granted, ≤ 2 paid holds, balance −50,000, integrity OK; 6 parallel reversals → 1 reversal row |
| `--testsuite PostgresFinancialCycle` | 12 tests: 2 errors, 4 failures, 1 skipped. **Identical to the Phase 0/1 baseline** (stale legacy AI-budget suite, not run by CI) |
| Migration `2026_11_13_000002` on PostgreSQL 16: migrate → rollback `--step=1` → migrate | OK |
| Frontend `vitest run --root D:/…/frontend` (cwd `D:\…`) | **117 files / 1050 tests passed** (1048 baseline + 2 new) |
| `tsc --noEmit -p .` | **0 errors** |
| `vendor/bin/pint --test` on every changed PHP file | pass. Exception: `EmailVerificationTest.php` already failed Pint on the base, and I added only 3 lines without reformatting it. |

### 4.1 Failures and anomalies seen while testing (reported, not hidden)

1. **PostgresConcurrency rerun pollution (pre-existing):** a second run on the same database fails 2 tests: `test_parallel_claims_of_one_payment_reference_by_different_restaurants_create_one_claim` and `test_a_wallet_top_up_and_a_weekly_payment_cannot_both_claim_one_bank_transaction`. They use fixed payment references (`RACE REF 998877`, `CROSS PATH 424242`), so a reference already claimed by the previous run is correctly refused. After `migrate:fresh` (throw-away DB only): 69/69. CI always uses a fresh database. Suggested follow-up, outside Phase 2: make those references unique per run.
2. **Vitest harness (pre-existing, Windows):** four of my frontend runs reported "117 failed / no tests" because the process cwd was `d:\` (lowercase). Those runs are invalid, not failures. The valid run uses a script that `cd`s to `/d/…` first (cwd printed as `D:\…`).
3. Without the two env overrides, the local default run still has the 4 `.env`-caused failures documented in Phase 1 §4. Defender-caused failures: **0** now.

## 5. Financial / access invariants

| Invariant | Evidence |
|---|---|
| No paid fee during the trial; price pinned at creation | D1 boundary test: orders created at 11:59:59 and 12:00:00 get holds and fees of 0 and 7,500. The existing "trial order completed after expiry stays free" test is still green. |
| No half-approved business | T03 target (business left pending, no versions, no subscription, no mode); weekly-path tests (409, then success once the template exists). |
| No trial extension by any path | Targets: repeat (409, snapshot identical), `trial_days` (422), immutability (`TRIAL_DATES_IMMUTABLE`), restore keeps dates, platform setting ignored for PAYG; Postgres: 8 parallel approvals → one trial. |
| No login trap | Existing `PrepaidAccessPolicyTest` (expired PAYG owner logs in, sees status) green. |
| Wallet never overspent; zero hold never blocked | D5 target + Postgres reversal race (integrity `ok`). |
| No AI cost on the wallet | `test_invariant_the_wallet_ledger_has_no_ai_source_type` green. |
| Historical pricing untouched | No change to existing versions or settings; legacy fee/cap characterization tests unchanged and green. |

## 6. Migration impact

- One additive nullable column, `businesses.trial_started_at`. **No backfill:** existing businesses keep `NULL` and their legacy behaviour. The immutability guard applies only to businesses approved after this change. Rollback: `migrate:rollback --step=1` drops the column. The guard is inert while the column is null.
- No data is rewritten. No migration was run anywhere except the local throw-away container.

## 7. Risks and open questions (ranked)

1. **Operational: weekly approvals now need a configured weekly pricing template.** If production runs with `COMMERCIAL_PREPAID_BILLING_ENABLED=false` and no template is set, every approval **and every "activate immediately" direct creation** (since review round 1) will be refused with a clear 409 until a SuperAdmin configures Finance > Setup. This is the intended T03 behaviour, but confirm the production template/flag state (via Track C or an ops check) **before** deploying.
2. **Behaviour change: an approved business can no longer be rejected** (409). Suspension is the route for stopping an approved business. Please confirm product agrees.
3. `isTrialExpired()` / `isTrialActive()` now do one indexed lookup (`business_billing_modes`) per call. That's fine for single requests, but list endpoints calling it per row could add N queries. Mitigation if needed: a cached `billingMode` relation (later phase).
4. The SQL scopes `trialActive` / `trialExpired` / `trialExpiredUnpaid` (SuperAdmin reporting) still exclude paid subscriptions. PAYG compatibility rows are amount 0, so they agree with the model unless someone manually gives a PAYG business a paid subscription. In that case reporting and enforcement would disagree. Recommend aligning in the Phase 9 reporting work.
5. Businesses approved **before** this change have no `trial_started_at`, so the model guard doesn't protect them. The approval path still never resets them (a restore keeps `trial_ends_at`), but direct DB/tinker edits remain possible. A backfill is a data change for Phase 10 approval. See §9.3 for the enforcement scope of the guard itself.
6. `maximumExposureMinor()` changed meaning during an active trial (now "first paid order"). All current callers were checked: they either gate on an expired trial or only feed `status()`. Phase 3 replaces this function anyway.
7. The frontend refusal message uses `window.alert` (consistent with Business 360). A proper toast belongs to Phase 9 UX.
8. Stacked PR: depends on #100. Track B (#101) adds migration `2026_11_13_000001`, and this branch adds `…000002`, so there's no ordering conflict.
9. Still open from Phase 1: no automated Postgres gate for PRs into `develop`; the stale `PostgresFinancialCycle`; production cohort counts (Track C) not authorized.

## 8. Not done

No merge, no deploy, no production/staging migration or config, no production data access. PR #56, #100 and #101 untouched. No commission/cap/add-on/grace work.

```text
PHASE: 2 — Approval, fixed trial and unified access policy
BRANCH: feat/phase-2-trial-approval-access (stacked on docs/phase-1-billing-contract / PR #100)
BASE HEAD: b21b436 (→ develop 2e81c9e)
NEW COMMIT(S): see PR
PR: Draft, base docs/phase-1-billing-contract
SCOPE CHANGED: §3
ROOT CAUSE(S): §2
IMPLEMENTATION: §2
FINANCIAL/ACCESS INVARIANTS: §5 — pass
MIGRATION IMPACT: §6 — one additive nullable column, no backfill, rollback = drop column
TESTS RUN: §4
TESTS NOT RUN: vite build, Playwright/Cypress E2E, staging, CI
RISKS/OPEN QUESTIONS: §7
STAGING/PROD CHANGES: NONE
NEXT PHASE: Phase 3 — recommendation only; not started
STATUS: STOPPED — AWAITING REVIEW
```

---

## 9. Review round 1 (PR #102) — fixes

| # | Review item | Outcome |
|---|---|---|
| 1 | **Blocking:** the `storeBusiness()` immediate-approval path could create an approved weekly business without pricing (PAYG off). | **Fixed by reuse, not duplication.** `storeBusiness` now creates the owner, a **pending** business, membership and hours, then calls the same `BusinessApprovalService::approve()` inside the same outer transaction. Its own trial-length, `trial_started_at`, subscription and provisioning code (about 50 lines) is **removed**. Any refusal (`BusinessApprovalException`) rolls back the whole creation and returns **409** with the service's code. The old response for a failed PAYG set-up was `500 PREPAID_INIT_FAILED`; it is now `409 COMMERCIAL_PRICING_NOT_PROVISIONED`, the same as registration approval. No frontend or webui code referenced the old code (grep). |
| 2 | Regression tests: both paths, PAYG on/off, missing template, rollback, trial timestamps. | New `tests/Feature/Phase2/ApprovalPricingInvariantTest.php` (22 tests, 0 skipped), described in §9.1. `SuperAdminDirectCreationPrepaidTest` updated: its old `test_with_the_rollout_off_the_legacy_weekly_behaviour_is_unchanged` asserted the defect (0 pricing versions), so it is replaced by "weekly and priced from the template" and "no template → refused, nothing left behind". The two rollback tests now expect 409. |
| 3 | Clarify how trial-date immutability is enforced; assess whether more protection is needed. | §9.3. |
| 4 | Direct creation records one consistent approval instant. | Verified and tightened. The service takes **one** instant, truncated to the whole second, and passes it to the trial dates, both pricing boundaries, the compatibility subscription and **now also the PAYG billing mode's `effective_from`**. Before, `BillingModeService::markNewBusinessPrepaid()` called its own `now()`, which could land a second later if the clock ticked mid-transaction. It gained an optional `$effectiveFrom` parameter; other callers are unchanged. Tested with a fractional clock (`10:15:30.678901`) on both paths, PAYG on and off, on SQLite **and PostgreSQL**. |
| 5 | Keep: approved businesses cannot be rejected; suspension is the supported action. | Kept. Explicit test `test_an_approved_business_cannot_be_rejected_and_stays_approved` (409 `BUSINESS_NOT_PENDING`; the business stays approved and active). |
| 6 | Focused, full backend and PostgreSQL concurrency tests on a fresh disposable DB. | §9.2. |
| 7 | Draft only; no merge/deploy; PRs #56/#100/#101 untouched; no prod data; no Phase 3. | Complied. Pushed to the same branch only. |

### 9.1 New regression suite (`ApprovalPricingInvariantTest`)

- **Matrix, 8 cases** (path {registration approval, direct creation} × PAYG {on, off} × weekly template {configured, missing}):
  - Succeeds when PAYG is on or a template exists: the business is approved and active, has 2 pricing versions (0% trial and paid), is prepaid only when PAYG is on, and has one `trialing` subscription with amount 0.
  - Otherwise it returns **409** `COMMERCIAL_PRICING_NOT_PROVISIONED`:
    - registration: the business stays pending, both trial dates are `NULL`, and there is no subscription;
    - direct creation: no business and no owner account remain.
  - Every case ends with a global assertion: **no active, approved business without a pricing version exists.**
- **Rollback, 4 cases** (path × PAYG): the pricing store throws mid-provisioning, giving 409.
  - registration: pending, no billing mode, no subscription;
  - direct creation: businesses, members, hours, subscriptions, billing modes and pricing versions are all empty.
- **Trial length, 4 cases:** with the platform setting at 30 days, PAYG still gets 14 days and weekly gets 30 (legacy), on both paths.
- **One approval instant, 4 cases:**
  - clock `2026-11-20 10:15:30.678901`;
  - `trial_started_at` = trial version `effective_from` = billing-mode `effective_from` (PAYG) = subscription `starts_at` = `10:15:30`;
  - `trial_ends_at` = trial version `effective_until` = paid version `effective_from` = subscription `trial_ends_at` = `current_period_ends_at` = `2026-12-04 10:15:30`;
  - the API response carries the same values.
- **Event-bypass guard** (§9.3) and the **reject decision** (item 5).

### 9.2 Results (this round, on the pushed code)

| Command | Result |
|---|---|
| `php artisan test tests/Feature/Phase2 tests/Feature/SuperAdminDirectCreationPrepaidTest.php` (SQLite) | **29 passed** |
| Same files + `tests/Feature/Phase1` against **PostgreSQL 16** (temporary copy of `phpunit.xml` kept outside the repo, throw-away container) | **OK: 59 tests, 383 assertions, 4 skipped** (the Phase 3/7 targets) |
| `phpunit -c phpunit.pgsql.xml --testsuite PostgresConcurrency` after `migrate:fresh` on a new throw-away `pgvector/pgvector:pg16` container | **OK (69 tests, 749 assertions)** |
| `--testsuite PostgresFinancialCycle` | 2 errors, 4 failures, 1 skipped: **unchanged** stale legacy-AI baseline |
| Full backend `BAILEYS_GATEWAY_URL=http://localhost:3001 APP_URL=http://localhost php artisan test` | **2569 passed, 4 skipped, 0 failed** (15,934 assertions), on the pushed code. The first full run this round had **2 failures**: `AuthTest > existing login and superadmin business creation unaffected when public signup di…` and `SuperAdminTest > superadmin created business receives lowercase slug`. Both created an *active weekly* restaurant directly with no pricing template and expected 201. That is exactly the case item 1 now refuses (409), so each test now configures the template (+3 lines each, no other change). |
| Frontend | not re-run this round: no frontend file changed since §4 (1050/1050, `tsc` 0 errors) |
| `pint --test` on changed PHP files | pass. An unrelated file Pint touched (`DeliveryZoneService.php`) was reverted. |

### 9.3 Trial-date immutability: what enforces it, and the threat assessment

**Mechanism.** The rule is enforced in the **application layer, by an Eloquent model event**: `Business::booted()` registers `static::updating(...)`, which throws `TRIAL_DATES_IMMUTABLE` when `trial_started_at` was already set and either `trial_started_at` or `trial_ends_at` is dirty. It is **not** a database constraint or trigger. It therefore applies to every write made through the `Business` model (`save`, `update`, `fill`/`forceFill` + `save`, `updateOrCreate`). It does **not** apply to:
- query-builder updates (`Business::query()->update(...)`, `DB::table('businesses')->update(...)`);
- raw SQL;
- `saveQuietly()` / `updateQuietly()` / `withoutEvents()`;
- anyone with direct database access.

**Where writes actually happen today** (searched in `app/`):
- The only code that writes either trial column is `BusinessApprovalService`.
- No `saveQuietly`, `withoutEvents`, query-builder or raw update touches `businesses`. The `saveQuietly` calls in `app/` are on messages, gateway events and conversations.
- No endpoint mass-assigns request input into a `Business`.
- No API accepts trial dates.

So **every current application write path is covered by the guard.**

**Threats and decisions:**

| Threat | Covered by | Additional protection? |
|---|---|---|
| A product path extends a trial (repeat approval, restore, `trial_days`, platform setting) | Service state machine + 409/422 + the event guard; Postgres race test | none needed |
| Future application code writes trial dates through the query builder or a quiet save | **New test** `test_no_application_code_writes_a_business_without_model_events`. It fails CI if `app/` gains a `DB::table('businesses')…->update/insert/upsert`, a `Business::…->update(` query, `withoutEvents`, or `$business->saveQuietly/updateQuietly`. The pattern is self-checked against all three shapes, so an empty result means "none found", not "the pattern matches nothing". | this test (no runtime cost) |
| An operator or engineer with database or tinker access | Out of the application's reach. A DB trigger would not stop someone who can also drop it, and it would block a future audited repair workflow. | **None added.** No concrete threat today. If a requirement arises (for example, auditors need tamper evidence), the proportionate measure is an append-only audit of trial-date changes, not a trigger. |
| Businesses approved before Phase 2 (`trial_started_at` NULL) | Approval and restore never reset their dates; the guard does not apply to them | Backfill = Phase 10 data change, needs approval |

A DB trigger and a dedicated audit table were considered and **not added**: no concrete threat model justifies them, they would make SQLite and PostgreSQL tests diverge, and they would add a migration with production impact.

### 9.4 Files changed in this round

- `app/Http/Controllers/Api/V1/SuperAdminController.php`: `storeBusiness` delegates to the service; unused imports removed by Pint.
- `app/Domain/Business/Services/BusinessApprovalService.php`: whole-second approval instant; comment.
- `app/Domain/CommercialBilling/BillingModeService.php`: optional `$effectiveFrom`.
- `app/Domain/CommercialBilling/CommercialPricingProvisioner.php`: passes the approval instant to the billing mode.
- `tests/Feature/SuperAdminDirectCreationPrepaidTest.php`
- `tests/Feature/AuthTest.php`, `tests/Feature/SuperAdminTest.php`: configure the weekly template before an active direct creation (+3 lines each)
- new `tests/Feature/Phase2/ApprovalPricingInvariantTest.php`
- this report
