# PHASE 6 — Canonical feature entitlements and paid add-on foundation (report)

**Plan:** Master Plan V1.1, Phase 6 · **Contract:** `docs/billing/BILLING_POLICY_CONTRACT_V1.md` §2, S-5, new §5a (E-1 … E-10), §12, §13.10, §15.4, §16
**Date:** 2026-11-13 · **Status:** STOPPED — AWAITING RE-REVIEW (review round 1 applied, §9). Phase 7 (grace) not started. Draft PR #107.

## 1. Branch, base, PR

| | |
|---|---|
| Branch | `feat/phase-6-entitlements` (new, isolated) |
| Base | `65a945e` = `develop` after PR #106 (Phases 1–5 integrated, staging deployed) |
| PR | Draft, **base `develop`** |
| Untouched | PR #56 and every old phase branch; production; shared databases; settings. `COMMERCIAL_PAYG_COMMISSION_V2=false`, `META_BILLING_CAPTURE_ENABLED=false`, new `COMMERCIAL_ADDON_PURCHASES_ENABLED=false`. |

## 2. Diagnosis (read before any change)

| Area | Finding |
|---|---|
| `Business::hasFeature()` | Override → **active subscription's plan** → hard-coded tier lists (`Starter`/`Pro`/`Business`) → no plan = fail closed for `ai_bot`, `analytics`, … ~50 call sites (API controllers, AI tools, capabilities, `SendWhatsAppMessage`, `GatewayEventProcessor`, `ProcessConversationMessage`, `/auth/me`, `/workspace`, SuperAdmin feature table). |
| PAYG approval | `BusinessApprovalService::writeCompatibilitySubscription` writes a 0-amount `trialing` row on the **requested** plan (default Business). A PAYG restaurant approved with `plan_id=starter` had **no `ai_bot`** (Starter plan has it off) — S-5 violated. The `trialing` row never changes, so PAYG features silently depended on the requested tier forever. |
| `isAiEnabled()` | A `latestSubscription` with `status=expired` paused the bot for PAYG too (only funded *expired-trial* PAYG escaped) — a running PAYG trial with an expired compatibility record had no bot (S-5 violated). |
| `BusinessAccessPolicy` | Interim Phase 2/3 rule: only `analytics` and `knowledge_faqs` core for PAYG; everything else through `hasFeature()` (plans). `premiumPaused` (wallet) applied to non-core plan features. |
| `RequirePremiumFeature` | Only on `knowledge` and `analytics` routes; delegates to `premiumFeatureDenial`. |
| `SubscriptionController` | **Fabricated:** no row → an invented `active` "Pro" at PKR 12,999 with a +30-day period; with a row → `amount` = the plan's **list price** (PKR 24,999 for a PAYG 0-amount row). `/subscription/plans` listed paid plans to PAYG restaurants. |
| Workspace | `plan` empty for PAYG → Settings badge "Plan not configured"; an unfunded PAYG after the trial was labelled `ADMIN_OVERRIDE_DISABLED`. |
| Features | Implemented: ordering, catalog, inbox, Baileys, Meta Cloud, AI bot, analytics, knowledge, menu flyers, **table QR ordering**, **voice-note ordering**. **Broadcast: not implemented** (flag and enum only, no routes). `RequireCapability` is vertical config, not entitlement (unchanged). |
| Frontend | Feature locks read `currentWorkspace.features` (booleans from `/auth/me`, `/workspace`); `baileys_gateway`/`meta_cloud_api` default to **true** if missing; `/subscription` `status` drives the weekly grace/expired banner; no tenant plan page. |
| Contract | §2 already names the six states and their precedence; S-5 requires removing the plan dependency of PAYG AI before any subscription change. |

Product decision taken during the phase (asked, answered 2026-11-13): **implemented non-core features stay core until an add-on SKU covering them is approved and sales are enabled** — no restaurant loses a working feature it cannot buy.

## 3. What was built

### 3.1 One canonical resolver (E-1, E-2)
- `EntitlementResolver` is the only decision; **`Business::hasFeature()` delegates to it**, so all ~50 existing guards (API, bot and its tools, workers, dashboard flags) changed consistently without touching each one. `BusinessAccessPolicy::featureEnabled()` / `premiumFeatureDenial()` delegate too.
- PAYG precedence: not operational → `administratively_denied` · unknown/unimplemented → `unavailable` · explicit SuperAdmin switch-off → `administratively_denied` · add-on candidate → `trial` (a sellable SKU covers it, trial active) / `paid_addon` (an active period whose *purchased catalog version* covers it — §9) / `not_purchased` (a sellable SKU covers it) · otherwise `core`. Plans, subscription tiers and expiry are never inputs; the wallet is not an entitlement input.
- Legacy weekly: unchanged plan semantics via `Business::legacyPlanHasFeature()` (the old body, verbatim), reported as `core`/`not_purchased` (source `legacy_plan`) or `administratively_denied`. Only change: unimplemented `broadcast` is `unavailable` for everyone.
- `Entitlement` value: `feature, state, allowed, source, reason_code, addon_sku, ends_at`.

### 3.2 Feature catalog (E-3)
`FeatureCatalog`: core = order placement, catalog, WhatsApp inbox, Baileys, Meta Cloud, WhatsApp AI, analytics, knowledge, menu flyers; add-on candidates = table QR ordering, voice-note ordering (core until a sellable SKU exists); unavailable = broadcast.

### 3.3 PAYG AI and wallet admission (requirements 4, 5)
- `ai_bot` is core for PAYG; `isAiEnabled()` no longer reads the subscription record or its expiry for PAYG. After the trial, only the existing admission floor (`expiredPrepaidMayTakeAiOrders`) pauses **new** paid AI orders; the exact per-order reservation (`WalletOrderLifecycle::reserveForOrder`) is unchanged and authoritative.
- Workspace `ai_disabled_reason` = `PREPAID_TOP_UP_REQUIRED` in that case (was `ADMIN_OVERRIDE_DISABLED`).

### 3.4 Add-on foundation, disabled (E-5 … E-8)
- `addon_catalog_versions` (append-only, immutable model): SKU, version, covered features (add-on candidates only), integer-paisa price, renewal days, draft/approved/retired, effective time, product approval reference; an approved version needs all of them. **Empty — nothing seeded or invented.** No HTTP write route.
- `AddonCatalogService::sellable` = `COMMERCIAL_ADDON_PURCHASES_ENABLED` **and** latest version approved, in effect, priced, with a period. Only a sellable SKU moves features from core to add-on.
- `AddonPurchaseService` (refused with `ADDON_PURCHASES_DISABLED` while off): business row lock; `(business, idempotency_key)` unique, replay returns the original period; pinned catalog version; exact price held and settled on the wallet (`source_type = addon_purchase`) under the wallet row lock, refused below available funds (W-5b); a renewal starts at the current period's end (contiguous, unique per business/SKU/start); `business_addon_purchases` immutable and names its wallet transaction; PAYG approved restaurants only; no auto-renewal.
- No wallet effect for trial, core, Meta usage or a non-sellable add-on (§13.10).

### 3.5 Accurate billing responses (requirement 11, E-10)
- `GET /subscription`: PAYG → `billing_model: payg`, `status` trialing/active, `amount: 0`, real `trial_ends_at`, `plan: null`, `current_period_ends_at: null`, `payment_method: wallet`, plus `entitlements`; legacy row → its **stored** amount (plan list price stays only inside `plan`); no row → `status: none` (nothing invented). Shape and field names kept; `usage.staff_users.max`/`available` may be `null` (never enforced anywhere).
- `GET /subscription/plans`: `[]` for PAYG (+ `billing_model`).
- `/workspace`: `plan: 'payg'`, `billing_model`, `entitlements` map, `features.table_ordering`; boolean `features` kept (frontend compatibility).
- SuperAdmin Business 360 `feature_access[]`: + `entitlementState`, `entitlementSource` (existing camelCase keys unchanged).

### 3.6 Endpoints
Tenant (owner/manager): `GET billing/entitlements`, `GET billing/addons`, `POST billing/addons/{sku}/purchase` (owner, 10/min). SuperAdmin (read-only): `GET commercial-billing/businesses/{business}/entitlements`, `GET commercial-billing/addon-catalog`.

### 3.7 Frontend (display only)
`premiumLockFor` reads the reported entitlement (falls back to the flags): new locks `not_purchased`, `administratively_denied`; lock screen copy ("OrderPilot has turned this feature off", "add-on purchases are not open yet; nothing is charged"); no purchase button. Settings AI badge reads the reason (`aiStatusLabel`): PAYG paused → "Top up your wallet to resume new AI orders", never "Plan not configured". Types for `entitlements`, `billingModel`, nullable subscription fields.

### 3.8 Deliberately not done
Grace period (Phase 7); Meta pass-through; any add-on price/SKU/term; enabling purchases; catalog write API or UI; purchase UI; add-on revenue reporting (no purchases can exist); cancellation/refund of add-ons; automatic renewal; migrating or backfilling any business or subscription.

## 4. Files

| File | Change |
|---|---|
| `app/Domain/CommercialBilling/Entitlements/{FeatureCatalog,Entitlement,EntitlementResolver,AddonCatalogService,AddonPurchaseService}.php` | new |
| `app/Models/{AddonCatalogVersion,BusinessAddonPurchase}.php` | new, immutable |
| `database/migrations/2026_11_17_000001_create_addon_catalog_and_purchase_tables.php` | new |
| `app/Models/Business.php` | `hasFeature()` → resolver; old body → `legacyPlanHasFeature()`; `isAiEnabled()` ignores subscription expiry for PAYG |
| `app/Domain/CommercialBilling/Access/BusinessAccessPolicy.php` | `featureEnabled`/`premiumFeatureDenial` → resolver |
| `app/Domain/CommercialBilling/Wallet/WalletService.php` | + `SOURCE_ADDON = 'addon_purchase'` |
| `app/Http/Controllers/Api/V1/SubscriptionController.php` | rewritten: accurate payloads |
| `app/Http/Controllers/Api/V1/{EntitlementController,EntitlementAdminController}.php` | new |
| `app/Http/Controllers/Api/V1/SuperAdminController.php` | `feature_access[]` + entitlement state/source |
| `app/Services/WorkspaceService.php` | `plan`/`billing_model`/`entitlements`, accurate `ai_disabled_reason` |
| `config/commercial_billing.php` | + `addon_purchases_enabled` (env `COMMERCIAL_ADDON_PURCHASES_ENABLED`, default false) |
| `routes/api.php` | + 3 tenant, + 2 SuperAdmin routes |
| `tests/Feature/Phase6/CanonicalEntitlementsTest.php`, `tests/PostgresConcurrency/PostgresAddonEntitlementConcurrencyTest.php` | new |
| `tests/PostgresConcurrency/wallet_worker.php` | + `purchase_addon` action |
| 5 existing test files | updated to the new rules (§6.2) |
| `frontend/src/{lib/premiumAccess.ts, components/shared/PremiumFeatureGuard.tsx, components/layout/Sidebar.tsx, api/workspace.api.ts, api/subscription.api.ts, types/index.ts, features/settings/SettingsPage.tsx}` | entitlement-aware display |
| `frontend/src/__tests__/phase6Entitlements.test.tsx` | new |
| `docs/billing/BILLING_POLICY_CONTRACT_V1.md` | §2 row, S-5 implemented, new §5a E-1..E-10, §12 codes, §13.10, §15.4, §16 |

## 5. Migration impact

- **Additive only:** two new empty tables. No column added to an existing table, no backfill, no existing row read-modified-written. Existing businesses, plans, subscriptions, pricing versions and wallet rows are untouched.
- Rollback drops both tables. Wallet rows written by a purchase (only possible with sales enabled) would remain as ordinary, reversible ledger entries. Verified on PostgreSQL 16: rollback with 3 purchase periods and their 6 wallet rows present dropped both tables and left the 6 ledger rows; re-migrate recreated them.
- **Behaviour impact at deploy (code, not data):** PAYG restaurants whose compatibility row names a plan without a feature (e.g. Starter) **gain** every implemented feature as core; a PAYG restaurant in its trial with an expired subscription record **regains** its bot; `broadcast` force-on overrides no longer report it as accessible (it has no backend; the dashboard already showed it as unavailable). Legacy weekly restaurants: unchanged except broadcast. Nothing is debited.
- **Not run on any shared or production database.**

## 6. Test evidence (Windows 11, PHP 8.2.12, Node; throw-away `pgvector/pgvector:pg16`)

### 6.1 Results (final code)

| Suite | Result |
|---|---|
| `tests/Feature/Phase6` (SQLite / PostgreSQL) | **15 / 15 passed** (236 assertions) |
| Full backend suite (SQLite) | **2,655 passed, 1 skipped, 0 failed** (16,715 assertions) = 2,640 before + 15 new |
| `PostgresConcurrency`, fresh DB, run 1 / run 2 | **87 / 87 passed** (incl. 3 new) |
| `PostgresFinancialCycle`, fresh DB, run 1 / run 2 | 2 errors, 4 failures, 1 skipped — the **unchanged pre-existing baseline** |
| `PostgresAddonEntitlementConcurrencyTest` rerun on the same non-fresh DB | 3 passed (rerun-safe) |
| On PostgreSQL: `PrepaidAccessPolicyTest` / Phase 5 / Phase 4 / Meta capture | 15 / 24 / 14 / 9 passed |
| Frontend, full Vitest | **119 files, 1,062 tests passed** |
| Frontend `tsc --noEmit` | clean |
| Pint | changed files clean; `WorkspaceService.php` and `routes/api.php` were already non-compliant on `develop` and were not reformatted (only Phase 6 lines added) |

What the tests prove:
- A PAYG restaurant approved through the real endpoint with `plan_id=starter` (whose plan has no AI) gets every implemented feature as `core`, broadcast `unavailable`, no wallet row.
- PAYG AI ignores an expired Starter subscription during the trial; after the trial it is `core` but paused only by the wallet (`PREPAID_TOP_UP_REQUIRED`), and funding resumes it.
- Trial boundary (end-exclusive): with no sellable SKU the candidate is core on both sides; with one, `trial` until the last second and `not_purchased` from `trial_ends_at`; the trial date never changes; no debit.
- An admin switch-off denies the API (`FEATURE_NOT_ENTITLED` 403), the bot's ordering tools and the flags; a force-on never enables broadcast; a suspended PAYG restaurant is denied every feature.
- Legacy weekly: `hasFeature` equals `legacyPlanHasFeature` for every implemented feature; an expired legacy subscription still pauses the bot; no subscription row changes.
- **One decision everywhere:** for every catalog feature, PAYG and weekly, `resolver`, `hasFeature`, `featureEnabled`, `premiumFeatureDenial`, `/workspace` `entitlements` and `/workspace` flags agree.
- `/subscription` for PAYG shows payg, amount 0, no plan or period, never the PKR 24,999 list price; plans `[]`; legacy without a row → `none`; legacy row → stored 0, list price only inside the plan.
- Purchases disabled: 403 `ADDON_PURCHASES_DISABLED`, no addons listed, an approved SKU without sales leaves the feature core, no wallet rows, catalog empty.
- Catalog validation: SuperAdmin only; core (`ai_bot`) and unfinished (`broadcast`) features can never be sold; approval needs price, period, time and reference; append-only versions; immutable.
- With sales enabled and **test-only** terms: insufficient funds → 402 with nothing held; one exact 99,900-paisa debit; replay returns the same period; renewal starts exactly at the previous end; reused key for another SKU → 409; `paid_addon` until the period end, `not_purchased` exactly at it; purchase rows immutable; weekly restaurants not eligible.
- PostgreSQL: six parallel retries with one key → one period, one debit, five replays; six parallel distinct purchases with funds for two → exactly two (purchase + contiguous renewal), four `ADDON_INSUFFICIENT_FUNDS`, balance exact, nothing left held, ledger integrity ok; 50 core resolutions → no wallet row.
- Frontend: every state maps to the right lock (entitlement wins over a stale flag; broadcast always unavailable); a denied feature is never mounted; a core feature opens; the not-purchased lock offers no purchase and says nothing is charged; workspace maps `entitlements`/`billing_model` and still works without them; the AI badge says "top up" for PAYG, never "plan not configured".

**Negative controls** (reintroduced, then restored and re-verified):

| Defect reintroduced | Result |
|---|---|
| `hasFeature` back to plan tiers | 4 Phase 6 tests fail |
| PAYG AI following subscription expiry | the AI-independence test fails |
| An approved SKU locking a feature while sales are off | the purchases-disabled test fails |
| Purchase without the business row lock (PostgreSQL) | both race tests fail, **3 of 3 runs** |

### 6.2 Existing tests updated (behaviour changed on purpose)

| Test | Old expectation | New (and why) |
|---|---|---|
| `Phase1\…::test_invariant_the_wallet_ledger_has_no_ai_source_type` | sources = order, top-up | + `addon_purchase`, still an exact allow-list, plus an explicit "no ai/meta/whatsapp source" check |
| `Phase5\…::test_meta_usage_never_creates_a_wallet_transaction` | same set | + `addon_purchase` (no Meta source) |
| `PrepaidAccessPolicyTest::test_funded_expired_prepaid_still_respects_ai_entitlement_and_the_admin_switch` | PAYG without a plan → no AI | S-5: no plan → AI still core; "funds never create an entitlement" now proven with an admin switch-off |
| `PrepaidAccessPolicyTest::test_a_weekly_restaurant_with_an_expired_subscription_stays_paused…` | running PAYG trial + expired subscription → paused | S-5: bot on (weekly part unchanged: still paused) |
| `SuperAdminBusiness360ContractTest::test_plan_access_contract…`, `SuperAdminTest::test_superadmin_can_toggle_broadcast_feature_override` | broadcast force-on → accessible | override recorded, but broadcast stays unavailable (not implemented); an override still beats the plan for `voice_ordering` |

## 7. Remaining product decisions

1. Add-on SKUs: which features each covers (candidates today: table QR ordering, voice-note ordering), prices (§15.4 hypotheses PKR 2,000 / 500 / 999 were **not** used), renewal periods.
2. Whether and when to enable `COMMERCIAL_ADDON_PURCHASES_ENABLED`, and who records approved catalog terms (no write API exists yet).
3. Add-on cancellation, refund and proration rules; automatic renewal (none built); what happens to a paid add-on during a Phase 7 pause.
4. Whether a SuperAdmin may grant an add-on free of charge (no such state exists; force-on is ignored for sellable add-ons).
5. How add-on revenue is reported apart from commission and top-ups (§13.2) once sales exist.
6. Whether menu flyers and the WhatsApp gateways stay core long-term; whether broadcast is ever built.
7. Staff-user limits: shown from legacy plans only, never enforced; PAYG has none.

## 8. Risks

1. **Behaviour change for existing PAYG restaurants** (they gain core features and a trialing bot with an expired record) — intended by S-5, visible immediately on deploy.
2. **Query cost:** each `hasFeature()` call now runs a billing-mode lookup (and, for add-on candidates, a purchase lookup). Fine for current volumes; per-request memoization may be needed for large SuperAdmin lists.
3. The compatibility subscription row is still written on approval (S-2) and still read by legacy screens; it no longer affects PAYG entitlements.
4. Frontend pages other than the premium guard still show role-based text for any 403 (pre-existing).

## 9. Review round 1 (PR #107) — corrections

### 9.1 Findings → outcome

| # | Finding | Fix |
|---|---|---|
| 1 (P1) | `EntitlementResolver::payg()` resolved a feature from the SKU's **latest** sellable version and then matched any paid period **by SKU**. A new version that added a feature granted it to tenants whose purchase was pinned to an older version that never covered it. | The paid check is now **independent of the latest version**: an active period counts only if the catalog version it was **purchased under** (`business_addon_purchases.catalog_version_id → addon_catalog_versions.features`) covers the feature, for any SKU. The latest sellable version is used only to decide `trial` and `not_purchased`. Precedence: (a) a sellable SKU covers it and the trial is active → `trial`; (b) an active period whose purchased version covers it → `paid_addon`; (c) a sellable SKU covers it → `not_purchased`; (d) otherwise `core`. A period stays honoured until it ends when sales are switched off or the SKU is retired (unchanged guarantee). Deterministic: periods by latest end then SKU; the `not_purchased` hint is the first sellable SKU by name. |
| 2 (P1) | `AddonPurchaseService::purchase()` allowed an immediate paid purchase during the 14-day trial; no advance-purchase contract exists. | Refused with **`ADDON_TRIAL_ACTIVE` (409)** while the trial is active. Every feature of a sellable SKU is a trial entitlement during the trial, so this is exactly "while the trial covers the feature". The check runs inside the business row lock, after the idempotency replay and the sellability check, and **before any wallet call**: nothing is held or debited, trial dates are untouched. From `trial_ends_at` on (end-exclusive), the purchase is an ordinary post-trial purchase whose period starts after the trial. No post-trial "prepaid" semantics were invented. |

### 9.2 Files changed in this round

| File | Change |
|---|---|
| `app/Domain/CommercialBilling/Entitlements/EntitlementResolver.php` | paid coverage from the purchased version (`purchasedPeriodCovering`); removed the SKU-based `activePeriod` |
| `app/Domain/CommercialBilling/Entitlements/AddonPurchaseService.php` | `ADDON_TRIAL_ACTIVE` before any wallet effect |
| `app/Http/Controllers/Api/V1/EntitlementController.php` | `ADDON_TRIAL_ACTIVE` → 409 |
| `tests/Feature/Phase6/CanonicalEntitlementsTest.php` | + 3 tests |
| `tests/PostgresConcurrency/PostgresAddonEntitlementConcurrencyTest.php` | + 1 test |
| `docs/billing/BILLING_POLICY_CONTRACT_V1.md` | E-2 (purchased-version coverage), E-7 (no purchase during the trial), §12 code |

No schema change: the purchased version was already pinned on every period (`catalog_version_id`).

### 9.3 Results (final code of this round)

| Suite | Result |
|---|---|
| `tests/Feature/Phase6` (SQLite / PostgreSQL) | **18 / 18 passed** (270 assertions) |
| Full backend suite (SQLite) | **2,658 passed, 1 skipped, 0 failed** (16,749 assertions) = 2,655 + 3 new |
| `PostgresConcurrency`, fresh DB, run 1 / run 2 | **88 / 88 passed** (incl. 4 add-on tests) |
| `PostgresFinancialCycle`, fresh DB, run 1 / run 2 | 2 errors, 4 failures, 1 skipped — the **unchanged pre-existing baseline** |
| `PostgresAddonEntitlementConcurrencyTest` rerun on the same non-fresh DB | 4 passed (rerun-safe) |
| `PrepaidAccessPolicyTest` on PostgreSQL | 15 passed |
| Frontend, full Vitest / `tsc --noEmit` | **119 files, 1,062 tests passed** / clean (no frontend change in this round) |
| Pint (changed files) | passed |

New tests prove:
- **A → B version change:** v1 of a SKU covers table ordering (A); restaurant 1 buys it; v2 replaces A with voice ordering (B) at a new price.
  - Restaurant 1 keeps A (`paid_addon`) and is **not** granted B (`not_purchased`).
  - Restaurant 2 buys afterwards, pinned to v2 and its price: it gets B; A is core for it, since no SKU sells A any more.
  - With sales switched off, and after the SKU is retired, both periods keep exactly their own coverage. Restaurant 1's B becomes core once nothing sells it.
  - Exactly two debits (99,900 and 50,000 paisa), and both balances are exact.
- **Two sellable SKUs covering one feature:** the `not_purchased` hint is deterministic. A buyer of the second SKU gets the feature from the SKU it actually bought, plus that SKU's second feature. The other restaurant gets neither, with no wallet row; the buyer has one debit.
- **Trial (SQLite, API):** 409 `ADDON_TRIAL_ACTIVE` with funds available; no purchase row, no wallet row, balance and held funds unchanged, trial dates unchanged, entitlement still `trial`. The last trial second is still refused. At `trial_ends_at` the purchase succeeds, and its period starts at the trial end.
- **Trial (PostgreSQL):** six parallel purchase attempts with distinct keys during the trial are all `ADDON_TRIAL_ACTIVE`. No period, no wallet row, balance 500,000 and nothing held, trial dates unchanged.

**Negative controls** (each reintroduced, then restored and re-verified):

| Defect reintroduced | Result |
|---|---|
| The original resolver (`HEAD` before this round) | the version-change test and the two-SKU test fail |
| Trial check removed (SQLite) | the trial API test fails |
| Trial check removed (PostgreSQL) | the parallel trial test fails |

### 9.4 Remaining risks and decisions (updated)

1. **Advance purchase before the trial ends** is not possible. If product wants it, the contract must define when the paid period starts, what happens at the trial end, and refund rules.
2. **Buying two SKUs that cover the same feature** is allowed and both are charged (each a separate, exact, idempotent period). Whether to refuse overlapping coverage, or credit it, is a product decision.
3. **A feature dropped by a newer version** stays paid for existing periods until they end. A renewal is pinned to the then-latest version, so on renewal the tenant gets the new coverage and loses dropped features. This should be stated in the commercial terms.
4. Unchanged from §8: behaviour change for existing PAYG restaurants on deploy (intended by S-5); per-call lookup cost; the compatibility subscription row is still written; role-based 403 text on other pages.
