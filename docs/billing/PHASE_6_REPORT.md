# PHASE 6 — Canonical feature entitlements and paid add-on foundation (report)

**Plan:** Master Plan V1.1, Phase 6 · **Contract:** `docs/billing/BILLING_POLICY_CONTRACT_V1.md` §2, S-5, new §5a (E-1 … E-10), §12, §13.10, §15.4, §16
**Date:** 2026-11-13 · **Status:** STOPPED — AWAITING REVIEW. Phase 7 (grace) not started.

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
- PAYG precedence: not operational → `administratively_denied` · unknown/unimplemented → `unavailable` · explicit SuperAdmin switch-off → `administratively_denied` · add-on candidate covered by a **sellable** SKU → `trial` (trial active) / `paid_addon` (paid period covers now) / `not_purchased` · otherwise `core`. Plans, subscription tiers and expiry are never inputs; the wallet is not an entitlement input.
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
