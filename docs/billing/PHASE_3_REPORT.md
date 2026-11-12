# PHASE 3 — Commission engine, uncapped admission and commission refunds (report)

**Plan:** `ORDERPILOT_COMMISSION_PAYG_MASTER_IMPLEMENTATION_PLAN_V1_1.md` (§5.3, §21: D1/D2/D6) · **Contract:** `docs/billing/BILLING_POLICY_CONTRACT_V1.md` §7–§9
**Date:** 2026-11-12 · **Status:** STOPPED — AWAITING REVIEW (review round 1 applied, §9). Phase 4 not started. Draft PR #103.

## 1. Branch, base, PR

| | |
|---|---|
| Branch | `feat/phase-3-commission-admission` |
| Base | `b0bd8b1` = head of `feat/phase-2-trial-approval-access` (Draft PR #102), which is stacked on #100 → `develop` `2e81c9e` |
| PR | Draft, **base `feat/phase-2-trial-approval-access`** (stacked; shows only Phase 3) |
| Untouched | PRs #56, #100, #101, #102; `develop`; any shared DB; production config/data |

## 2. The one decision to review first: activation switch

The brief says the 5% default is "approved for implementation and testing, not for production activation" and that no existing restaurant may be silently repriced. Production's PAYG settings are unknown: no saved terms row would mean the built-in defaults are live. So changing the built-in defaults in code would itself be an activation on deploy.

**Implemented:** `config('commercial_billing.payg_commission_v2')`, read from env `COMMERCIAL_PAYG_COMMISSION_V2`, **default `false`**.

| Switch | Built-in terms (used until a SuperAdmin saves a version) | Basis of a version a SuperAdmin saves |
|---|---|---|
| off (default; deploy = no change) | 3%, PKR 75 cap, items + delivery (exactly as today) | items + delivery (as today) |
| on (activation, needs sign-off) | **5%, no cap, discounted items only** | items only |

Either way the cap can now be `null` (no maximum), and the SuperAdmin can save uncapped terms through the API.

**Why existing restaurants are never repriced** (tested):
- A restaurant's pinned price is refreshed only when a *different saved* terms row takes effect (`PaygPricingResolver::builtFrom()` compares saved-row ids; built-in terms always have id `null`).
- So flipping the switch changes only the prices of restaurants priced **after** the flip.
- Trial versions, overrides, legacy weekly prices and every historical version and transaction are untouched.

If you prefer the code default to be 5% outright, set the env var or change the one config line. The engine is identical.

## 3. Scope → implementation

| # | Requirement | Implementation | Evidence (tests) |
|---|---|---|---|
| 1 | 5% on the discounted items subtotal; no delivery, taxes or tips | Terms carry `eligibleComponents`. New versions use `['items']`. The fee is `round_half_up(max(0, Σ item line totals − discount) × bps / 10000)` (unchanged engine `EligibleOrderValueCalculator` + `CommercialMoney`). The calculator has no tax or tip component. | PKR 2,000 + PKR 200 delivery → **10,000 paisa** (hold = settle = debit = entry fee); PKR 1,999.99 − PKR 100 discount (+150 delivery) → **9,500**; half-up 10 paisa → 1, 9 → 0 |
| 2 | Remove the PKR 75 cap for new versions only | `payg_pricing_settings.max_fee_minor` nullable; built-in v2 terms and SuperAdmin `max_fee_minor: null` give uncapped versions. Capped versions keep `min(fee, cap)`. | PKR 50,000 → **250,000** (not 7,500); legacy restaurant after activation still **7,500** and still includes delivery; its version count unchanged |
| 3 | Replace cap-based `PHP_INT_MAX` admission with the exact per-order fee and an atomic hold | `BusinessAccessPolicy::maximumExposureMinor()` is **removed**. New `admissionFloorMinor()` is the bot's early gate: cap for capped prices, `max(1, minimum fee)` for uncapped, 0 for a 0% price, `null` when pricing can't be read. There is no synthetic infinity. The authoritative check stays the exact fee held in `createFromCart` → `reserveForOrder` → `WalletService::reserve` under the wallet row lock, in the order's own transaction (order and hold, or neither). | floor cases (1 / 500 / 7,500 / 0); Postgres: 8 parallel uncapped orders of 10,000 / 3,000 on 25,000 → every hold is the exact fee, reserved ≤ balance, integrity OK (3 consecutive runs) |
| 4 | Insufficient funds reject only that order | Unchanged by design: refusal is per order (`CommercialOrderRestrictedException`, customer-safe message). The floor now admits an uncapped restaurant from any positive balance instead of blocking it entirely. New status reason `PRICING_UNAVAILABLE` (not "top up") when pricing can't be read. | Wallet PKR 50: a PKR 2,000 order (fee 100) is refused with no order row and the wallet unchanged; a PKR 500 order (fee 25) is accepted; the owner's `/billing/wallet` and `/auth/me` stay 200; `PREPAID_FUNDED`; AI on |
| 5 | SuperAdmin-only full reversal: reasons, idempotency, immutable audit, reporting | `CommissionRefundService` + `POST /api/v1/superadmin/commercial-billing/businesses/{business}/orders/{order}/commission-refund` (throttle 30/min). Reason codes `dispute_upheld`, `incorrect_charge`, `duplicate_charge`, `administrative_correction`, plus a 3–500 character reason and an 8–160 character idempotency key. Order row locked; reuses `WalletOrderLifecycle::reverseSettlement` (one reversal per debit, DB-unique). Writes an audit record (`wallet_commission_refunded`: actor, reason, original debit, amount, order status). `CommercialAuditRecord` updates are refused. The order's status is not changed. Overview reports `refunded_fee`, `accrued_net_fee` and `prepaid_wallet.commissions_refunded`; `net_commissions_collected` was already net of reversals. | full refund of 10,000, balance restored, order still `completed`, reversal row references the debit; same key → `replayed: true`; another key → 409 `COMMISSION_ALREADY_REFUNDED`; owner → 403; other tenant → 404; held-not-charged or 0-fee trial order → 422; key reused for another order → 409; audit `update` → `COMMERCIAL_AUDIT_IMMUTABLE`; overview 10,000 gross / 10,000 refunded / 0 net, top-ups unaffected; Postgres: 8 parallel refunds (4 same key, 4 different) → exactly 1 reversal and 1 audit record |
| 6 | Trial-created orders keep 0% | Unchanged (pinned at creation, D1). Re-verified under the v2 terms. | trial order (hold 0) completed after expiry → fee 0, wallet unchanged; Phase 2 boundary-second test still green |
| 7 | AI costs never charge the wallet | No change to `WalletService` source types; nothing in Phase 3 touches AI billing. | `test_invariant_the_wallet_ledger_has_no_ai_source_type` green |
| 8 | Billable source stays `whatsapp_ai` | `BILLABLE_SOURCES` unchanged. | QR (`qr_menu`) and web orders completed → no hold, no debit, fee 0 |
| 9 | Financial, Postgres and legacy/uncapped regression tests | §6 | §6 |

## 4. Files

**Backend application**
- new migration `database/migrations/2026_11_14_000001_add_commission_v2_terms_to_payg_pricing_settings.php`
- `config/commercial_billing.php`: `payg_commission_v2` switch, Phase 3 `payg_defaults`, original `payg_launch_defaults`
- `app/Models/PaygPricingSetting.php`: `eligible_value_components`
- `app/Domain/CommercialBilling/Payg/PaygPricingTerms.php`: nullable cap, components
- `app/Domain/CommercialBilling/Payg/PaygPricingSettingsService.php`:
  - `LAUNCH_ELIGIBLE_COMPONENTS` / `ITEMS_ONLY_COMPONENTS` replace `ELIGIBLE_COMPONENTS`;
  - switch-aware `defaults()`;
  - `update()` accepts a `null` cap and records components;
  - `view()` exposes `commission_v2_enabled`.
- `app/Domain/CommercialBilling/Payg/PaygPricingResolver.php`: components and cap come from the terms
- `app/Domain/CommercialBilling/Access/BusinessAccessPolicy.php`: `admissionFloorMinor()`, `PRICING_UNAVAILABLE`
- new `app/Domain/CommercialBilling/Wallet/CommissionRefundService.php` (+ `…Exception`, `…Result`)
- `app/Models/CommercialAuditRecord.php`: update-immutable
- `app/Http/Controllers/Api/V1/CommercialBillingAdminController.php`: refund action; `max_fee_minor` is `present|nullable`
- `routes/api.php`: refund route
- `app/Domain/CommercialBilling/CommercialAdminReadService.php`: refund figures in the overview

**Frontend**
- `src/features/superadmin/api/commercialBillingAdminApi.ts`: cap `number | null`, components, switch flag
- `src/features/superadmin/finance/PaygPricingSection.tsx`:
  - "No maximum" instead of a false amount;
  - the basis line ("delivery is not charged");
  - a blank cap keeps `null`.
- new test `src/__tests__/paygUncappedTerms.test.tsx`

**Tests (backend)**
- new `tests/Feature/Phase3/CommissionAdmissionRefundTest.php` (15 tests)
- new `tests/PostgresConcurrency/PostgresCommissionConcurrencyTest.php` (3 races)
- `tests/PostgresConcurrency/wallet_worker.php`: `refund_commission` action; per-job `commercial_billing.*` config (allow-listed)
- `tests/Feature/Phase1/BillingContractTargetSpecTest.php`: D2, T12 and D6 targets **converted from skipped to executable**; trial-funding target uses `admissionFloorMinor`
- `tests/Feature/Phase1/BillingBaselineCharacterizationTest.php`:
  - retired `legacy_a_capless_override_blocks…` (`PHP_INT_MAX`) and `legacy_reverse_settlement_has_no_caller…`;
  - the launch-terms and launch-fee tests became **invariants** (switch off = launch terms; launch prices keep items + delivery and the cap forever).
- `tests/Feature/PrepaidAccessPolicyTest.php`: `…uncapped pricing fails closed…` rewritten as `…uncapped pricing admits a funded restaurant from its minimum fee…`; the standard capped floor is asserted to be exactly 7,500.
- `tests/Feature/PremiumFeatureLockTest.php`: helper renamed to the floor (same value for capped terms).

**Docs:** this report; `BILLING_POLICY_CONTRACT_V1.md` (C-4, C-5, C-6, R-7 implemented; error codes; traceability ✔ for Phase 3).

## 5. Migration impact

- `payg_pricing_settings`: `max_fee_minor` → nullable; new nullable json `eligible_value_components`. **No row is rewritten**; existing rows read as items + delivery with their cap.
- `business_billing_pricing_versions`, wallet tables, orders and billing entries: **no schema change, no data change**.
- Rollback: `migrate:rollback --step=1`. It refuses, with an explanation, once an uncapped terms row exists, because restoring NOT NULL would have to invent a cap.
- Verified on a throw-away PostgreSQL 16: migrate → rollback → migrate, and `\d payg_pricing_settings` shows both columns nullable.
- Not run on any shared or production database.

## 6. Test evidence (Windows 11, PHP 8.2.12, Node 24.22; throw-away `pgvector/pgvector:pg16` container)

| Command | Result |
|---|---|
| `php artisan test tests/Feature/Phase3` | **15 passed** (119 assertions) |
| `php artisan test tests/Feature/Phase1` | **27 passed, 1 skipped** (T15 — Phase 7) |
| Full backend `BAILEYS_GATEWAY_URL=http://localhost:3001 APP_URL=http://localhost php artisan test` | **2585 passed, 1 skipped, 0 failed** (16,071 assertions) |
| Phase 1–3 + `PrepaidAccessPolicyTest` + `WalletOrderIntegrationTest` against **PostgreSQL** (temporary `phpunit.xml` copy outside the repo) | **98 passed, 1 skipped** |
| `phpunit -c phpunit.pgsql.xml --testsuite PostgresConcurrency` after `migrate:fresh` | **OK (72 tests, 806 assertions)**: 69 baseline + 3 new |
| `--filter PostgresCommissionConcurrencyTest`, 3 consecutive runs | OK ×3 |
| `--testsuite PostgresFinancialCycle` | 2 errors, 4 failures, 1 skipped: **pre-existing**, identical to Phase 0–2 (stale legacy AI-budget suite, not in CI) |
| Frontend `vitest run --root D:/…` (cwd `D:\…`) | **118 files / 1053 tests passed** (1050 + 3 new) |
| `tsc --noEmit -p .` | **0 errors** |
| `pint --test` on changed PHP | pass, except `CommercialAdminReadService.php` and `routes/api.php`, which already failed Pint on the base (not reformatted) |

**Failures seen during the work (all resolved, none hidden):**
- **First Postgres run of the uncapped-order race: 1 failure.** The *test's* expected-fee map compared a `float`-cast `subtotal` with the string `'2000.00'`, so it labelled every order as PKR 600. The database showed every PKR 600 order held 3,000 and every PKR 2,000 order 10,000, which is correct. The map now records each order's fee when the order is created.
- **10 failures in the existing suites after the engine change:** tests calling the removed `maximumExposureMinor()`, or pinning the `PHP_INT_MAX` rule. Each was converted, as listed in §4. `SuperAdminRestaurantWalletSummaryTest` failed because I had added a field to the per-restaurant wallet summary, whose two-figure shape is a deliberate contract. I **reverted that addition** (refunds are already netted in `net_commissions_collected`) and kept the extra figure only on the platform overview.
- **Pre-existing, unchanged:** `PostgresFinancialCycle` (above); the local `.env` leak that needs the two env overrides; Postgres reruns on a non-fresh DB pollute 2 old wallet tests.

## 7. Risks and open questions (ranked)

1. **Activation design (§2).** 5% / uncapped / items-only is live only with `COMMERCIAL_PAYG_COMMISSION_V2=true`. Please confirm the gate, or ask for the code default to be flipped.
2. **A SuperAdmin save moves global-term restaurants.** This was already the behaviour: when a SuperAdmin saves new global terms, every restaurant on global terms moves to them at its next order (forward-only, audited). With the switch on, saved terms are items-only and may be uncapped, so such a save would change those restaurants' *basis* as well as their rate. The Finance › Setup screen does not yet warn about that (Phase 9). Overrides, trials and legacy prices are never affected.
3. **Bot gate for uncapped prices is 1 paisa.** The bot stays on while the wallet is positive. A customer can therefore chat, then have the order refused at creation (customer-safe message) if its exact fee exceeds the balance. A higher floor (e.g. the fee of a typical order) is a product choice.
4. **No maximum single-order value guard yet** (contract C-6, PROPOSED). With no cap, the fee scales with order value, and the hold makes it safe financially, not abuse-proof.
5. **Refund reporting period:** `accrued_gross_fee` is by completion date (immutable entries), while `refunded_fee` is by refund posting date. Refunding a December order in January shows a negative net in January. This is labelled in code; Phase 9 should display it clearly.
6. **No refund UI yet.** SuperAdmins use the API; a screen belongs to Phase 9. Removing a cap through the Setup UI is also not supported (blank keeps the current cap); the API accepts `null`.
7. Audit immutability, like trial-date immutability, is an Eloquent guard. Raw SQL is out of scope; this matches the Phase 2 threat assessment.
8. Still open from earlier phases: no automated Postgres gate for PRs into `develop`; the stale `PostgresFinancialCycle`; production counts (Track C) unauthorized; operational check of the PAYG flag and template before any deploy.

## 8. Not done

No Phase 4+ work (AI cost reporting, Meta metering, add-ons, grace). No merge, deploy, shared or production migration, production setting or data access. PRs #56, #100, #101 and #102 unchanged.

```text
PHASE: 3 — Commission engine, uncapped exposure and wallet correctness
BRANCH: feat/phase-3-commission-admission (stacked on feat/phase-2-trial-approval-access / PR #102)
BASE HEAD: b0bd8b1
NEW COMMIT(S): see PR
PR: Draft, base feat/phase-2-trial-approval-access
SCOPE CHANGED: §4
ROOT CAUSE(S): cap-based admission (PHP_INT_MAX for uncapped), fixed items+delivery basis, unwired reversal — §3
IMPLEMENTATION: §3 (Phase 3 terms behind COMMERCIAL_PAYG_COMMISSION_V2, default off)
FINANCIAL/ACCESS INVARIANTS: exact hold = settle = debit; never over-reserved; one refund per debit; no repricing; AI never on wallet — pass
MIGRATION IMPACT: §5 — additive/nullable on payg_pricing_settings only; guarded rollback
TESTS RUN: §6
TESTS NOT RUN: vite build, Playwright/Cypress E2E, staging, CI
RISKS/OPEN QUESTIONS: §7
STAGING/PROD CHANGES: NONE
NEXT PHASE: Phase 4 — recommendation only; not started
STATUS: STOPPED — AWAITING REVIEW
```

---

## 9. Review round 1 (PR #103) — fixes

### 9.1 Findings → outcome

| # | Finding | Root cause | Fix | Evidence |
|---|---|---|---|---|
| 1 (P0) | The same refund idempotency key could refund two **different** orders concurrently | The service locked only the order. `commercial_audit_records.idempotency_key` has no uniqueness, so two transactions on different orders could both pass the "key already used?" check. | (a) **Serialization:** all refunds of one restaurant take its row lock first (`SELECT … FOR UPDATE`, lock order business → order → wallet, the same order creation and listing use, so no new deadlock path). (b) **Backstop:** new migration `2026_11_14_000002` adds a **partial** unique index `commercial_audit_refund_idempotency_unique (business_id, idempotency_key) WHERE action = 'wallet_commission_refunded' AND idempotency_key IS NOT NULL`. No other or historical audit row is constrained or rewritten. A violation is caught **outside** the transaction, so its wallet reversal is rolled back too, and the caller gets 409 `COMMISSION_REFUND_KEY_REUSED`. Same-order retries still replay. | Postgres: `test_one_refund_key_racing_on_two_orders_refunds_exactly_one`, 6 workers (3 per order, same key) × 3 rounds → exactly 1 first-hand success, every other worker refused with "already used for another"; 1 reversal, 1 audit record; the winner's retry replays; the loser is refundable with a new key. **Negative control:** with the business lock and the index removed (throw-away DB only, restored byte-for-byte afterwards), the same test **fails** with 2 refunds. Afterwards PostgreSQL refused to create the unique index over the duplicates that run produced, which also shows the backstop works. SQLite: sequential same key on another order → 409; replay → 200; DB refuses a duplicate refund key, allows the same key for another restaurant or another audit action. |
| 2 (P1) | A capped (launch-terms) restaurant needed the full PKR 75 available before taking any order | `admissionFloorMinor()` returned the **cap**, the most an order can cost, as the bot's gate. | The floor is now the **smallest** fee an order can cost: the minimum fee or 1 paisa, for capped and uncapped prices alike (0 if the price cannot charge anything). Caps are unchanged and still bound every fee. The exact per-order hold stays authoritative. | `test_a_capped_restaurant_with_pkr_30_takes_an_order_whose_exact_fee_fits`: PKR 30 wallet, launch terms; a PKR 333 order holds 999 paisa (accepted); a PKR 2,000 order (fee PKR 60) is refused; cap still 7,500. Floor cases: capped/no minimum → 1, capped/PKR 5 minimum → 500, cap 0 → 0. Updated: `PrepaidAccessPolicyTest` (capped override floor = its PKR 5 minimum; launch terms floor = 1), the Phase 1 capped-admission invariant, and the trial-funding target. |
| 3 (P1) | Contract R-4 said the billing entry is "marked reversed"; the code keeps it `charged` | Contract wording did not match the immutable-ledger design. | **Kept immutable gross entries** and updated the contract: refund status is **derived** from the wallet reversal. The read models (`CommercialReadService::orders()`/`order()`, shared by the owner and SuperAdmin order screens) now return `commission_refund` (amount, time, reversal id) and `net_fee`, loaded in one batched query per page; `fee`/`billing_status` stay the gross. Contract R-4/R-5 rewritten. | `test_a_refunded_order_keeps_its_gross_entry_and_finance_reads_show_the_refund`: the entry's attributes are identical before and after; admin list → `charged`, fee 10,000, refunded 10,000, net 0; an unrefunded row → `commission_refund: null`, net = fee; admin detail and the owner's own list show the same. |
| 4 (P1) | Activation safeguards | Built-in terms never move a priced restaurant, but a SuperAdmin **save** of global terms moves every restaurant on global terms at its next order. With the switch on, that save would silently change their basis to items-only and could remove their cap. | Switch stays **off** by default. `PaygPricingSettingsService::impactOf()` counts restaurants with a global price in force at or after the effective time whose basis would change (`basis_change`) or whose cap would be removed (`cap_removed`). Overrides, trials and legacy prices are never counted. `update()` refuses such a save with 409 `PAYG_PRICING_IMPACT_CONFIRMATION_REQUIRED` plus `error.details.impact`, unless `confirmed_affected_restaurants` equals exactly the current `affected_restaurants`, so a stale or blind confirmation fails. New `POST …/setup/payg-pricing/impact` previews without saving. The confirmed impact is stored in the PAYG audit row. Finance › Setup shows the impact and a "Confirm and save for N restaurant(s)" button. Rate or minimum changes on the same basis and cap keep today's behaviour. | `test_switching_the_new_terms_on_does_not_change_saved_terms_or_their_restaurants` (saved 4% / PKR 90 / items + delivery read unchanged; same version id; no new version). `test_a_global_change_moving_restaurants_…`: 2 global restaurants (one still in trial) + 1 override → impact 2/2/2, nothing saved; preview = 2; confirm 1 → 409; confirm 2 → 200; the restaurant moves at its next order; the override is untouched; impact audited. Removing a cap with the switch off needs confirmation; a rate-only change does not; no restaurants → no confirmation. Frontend: impact panel and exact-number resend. |
| 5 | Verification | — | §9.3 | §9.3 |

### 9.2 A test defect found and fixed in my earlier Phase 3 commit

`PostgresCommissionConcurrencyTest::test_parallel_uncapped_orders_…` asserted `available < 3,000` ("every order that could still fit was granted"). That is wrong whenever all four PKR 600 orders win: 4 × 3,000 + 10,000 = 22,000 held leaves exactly 3,000 with no small order left to use it, a legitimate outcome. It failed 4 of 5 runs in this round (it had passed 3/3 before by chance). **The money was always correct**; the invariant now asserted is "every refused order's exact fee exceeds what is still available". It then passed **10 consecutive runs**.

**A second finding in this round, on the PostgreSQL suites:** the first full `PostgresConcurrency` run after the fixes had 1 error and 1 failure, in the *older* `PostgresWalletConcurrencyTest` (`…refresh_a_stale_restaurant…`, `…payg_terms_never_share_a_version_number`). Cause: these suites share one database without refreshing it, and run alphabetically. My `PostgresCommissionConcurrencyTest` ran first and left 6 restaurants on items-only *global* prices; the older test then saved launch-basis global terms, and the new activation safeguard **correctly** refused that save as "would move 6 restaurants to a different basis". The fix is in my test, not the safeguard and not the older test: its restaurants now get an explicit `payg_override` at exactly the Phase 3 terms (5%, no cap, items only). Overrides never follow the global terms, and the fee engine is identical. Afterwards: 73/73 on two consecutive fresh databases. The P0 negative control above was run before this change; the race logic it exercises is unchanged.

### 9.3 Evidence (this round, on the pushed code)

| Command | Result |
|---|---|
| `php artisan test tests/Feature/Phase3` | **23 passed** (186 assertions) |
| Full backend `BAILEYS_GATEWAY_URL=http://localhost:3001 APP_URL=http://localhost php artisan test` | **2593 passed, 1 skipped, 0 failed** (16,138 assertions). The skip is T15 (Phase 7). |
| `PostgresCommissionConcurrencyTest` | 10 consecutive runs OK (4 tests) after the §9.2 fix |
| `PostgresConcurrency` suite after `migrate:fresh` on a new throw-away `pgvector/pgvector:pg16` | **OK (73 tests)** on two consecutive fresh databases (69 baseline + 4 Phase 3). First attempt: 1 error + 1 failure, explained in §9.2. |
| `PostgresFinancialCycle` | 2 errors, 4 failures, 1 skipped: **pre-existing**, identical to Phase 0–3 (stale legacy AI-budget suite, not in CI) |
| Phase 1–3 + `PrepaidAccessPolicyTest` + `WalletOrderIntegrationTest` against PostgreSQL | **106 passed, 1 skipped** (T15) |
| Migration `2026_11_14_000002` on PostgreSQL 16: migrate → rollback → migrate; `pg_indexes` shows the partial index | OK |
| Frontend full `vitest` (cwd `D:\…`) | **118 files / 1054 tests passed** (1053 + 1 new) |
| `tsc --noEmit -p .` | **0 errors** |
| `pint --test` on changed PHP | pass (except `routes/api.php`, which already failed on the base and was not reformatted) |

### 9.4 Exact files changed in this round

**Backend**
- `app/Domain/CommercialBilling/Wallet/CommissionRefundService.php`: business-row serialization; unique-violation mapping; `refundLocked()`
- new `database/migrations/2026_11_14_000002_add_commission_refund_idempotency_index.php`
- `app/Domain/CommercialBilling/Access/BusinessAccessPolicy.php`: floor = smallest fee
- `app/Domain/CommercialBilling/CommercialReadService.php`: derived `commission_refund`, `net_fee`
- `app/Domain/CommercialBilling/Payg/PaygPricingSettingsService.php`: `impactOf()`, `previewImpact()`, confirmation in `update()`, impact in audit
- new `app/Domain/CommercialBilling/Payg/PaygPricingImpactException.php`
- `app/Http/Controllers/Api/V1/CommercialBillingAdminController.php`: `confirmed_affected_restaurants`, 409 with impact, `previewPaygPricingImpact()`
- `routes/api.php`: `POST setup/payg-pricing/impact`

**Backend tests**
- `tests/Feature/Phase3/CommissionAdmissionRefundTest.php`: +8 tests; floor cases
- `tests/PostgresConcurrency/PostgresCommissionConcurrencyTest.php`: +1 race (P0), corrected invariant (§9.2), restaurants priced by an override at the Phase 3 terms so no global price leaks into later suites (§9.2)
- `tests/Feature/PrepaidAccessPolicyTest.php`
- `tests/Feature/Phase1/BillingBaselineCharacterizationTest.php`
- `tests/Feature/Phase1/BillingContractTargetSpecTest.php`

**Frontend**
- `src/features/superadmin/api/commercialBillingAdminApi.ts`: `PaygPricingImpact`, `confirmed_affected_restaurants`
- `src/features/superadmin/finance/PaygPricingSection.tsx`: impact panel, confirmation
- `src/__tests__/paygUncappedTerms.test.tsx`: +1 test

**Docs**
- `docs/billing/BILLING_POLICY_CONTRACT_V1.md`: R-4, R-5, C-6, new C-11
- this report

### 9.5 Residual risks (updated)

1. **Activation (unchanged decision):** Phase 3 terms remain inactive (`COMMERCIAL_PAYG_COMMISSION_V2=false`). Activation needs sign-off.
2. **The confirmation guards basis and cap only.** A rate-only global change still moves every restaurant on the global terms at its next order without confirmation (the existing, documented behaviour). If rate changes should also require confirmation, that is a one-condition change in `impactOf()`.
3. **The confirmation is count-based.** It proves the SuperAdmin saw the current number, not which restaurants. A per-restaurant list in the preview is a Phase 9 UX item.
4. The bot's gate is now 1 paisa for prices without a minimum (capped or not). A customer can chat with a near-empty wallet and be refused at order creation (customer-safe message).
5. Refund serialization takes the restaurant's row lock, which order creation also takes. Refunds are rare SuperAdmin actions, so contention is negligible, but a refund briefly queues new orders of that restaurant.
6. The partial unique index is plain SQL supported by PostgreSQL and SQLite. Any other engine would need its own equivalent (none is used).
7. Carried over: no refund UI; no maximum-order-value guard; refund-period vs completion-period reporting difference; no automated Postgres gate in CI; stale `PostgresFinancialCycle`; local `.env` overrides needed for 4 tests.
