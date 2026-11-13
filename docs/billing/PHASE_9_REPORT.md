# PHASE 9 — SuperAdmin billing controls (report)

**Plan:** Master Plan V1.1 — Phase 9 section and §10 (SuperAdmin requirements), read in full before coding; §3, §6.4, §9 for shared wording · **Contract:** `BILLING_POLICY_CONTRACT_V1.md` (read in full; §2, T-2/T-4, W-1/W-5, §7, R-4, §10 M-2…M-10, §11, §15.4)
**Date:** 2026-11-14 · **Status:** STOPPED — AWAITING REVIEW. Phase 10 not started.

```text
BRANCH:       feat/phase-9-superadmin-billing-controls (created from feat/phase-8-restaurant-billing-ui at exactly ffba501)
PR:           Draft, base feat/phase-8-restaurant-billing-ui (PR #109 itself unchanged, unmerged)
STAGING/PROD: NONE. No deployment, no shared database, no migration, no env change.
MIGRATIONS:   NONE added. Every figure is read from existing tables.
FLAGS:        all OFF and untouched — COMMERCIAL_PREPAID_BILLING_ENABLED, COMMERCIAL_PAYG_COMMISSION_V2, COMMERCIAL_ADDON_PURCHASES_ENABLED,
              COMMERCIAL_ACCESS_LIFECYCLE_MODE=off (no grace length), META_BILLING_CAPTURE_ENABLED=false
```

## 1. What was built (extension, not a second system)

Existing screens, routes, services and middleware were inspected first (Finance page with six tabs, `RestaurantBillingDetailSheet`, Wallet Top-ups queue, Setup, `commercialBillingAdminApi`, `CommercialAccessAdminController`, `EntitlementAdminController`, WhatsApp/contribution admin controllers, `WalletService`, `CommercialFinanceIncidentService`, the commercial audit log). Phase 9 **adds one tab and one sheet panel** and reuses everything else:

| Piece | Where |
|---|---|
| Finance → **PAYG** tab (Health · Restaurants · Incidents · Pricing & Features); the six existing tabs are untouched | `finance/payg/PaygControl.tsx`, wired in `FinancePage.tsx` |
| **PAYG** tab inside the *existing* restaurant billing sheet (prepaid restaurants only): Ledger · Access · Features · WhatsApp · Contribution · History | `PrepaidRestaurantPanel.tsx`, `RestaurantBillingDetailSheet.tsx` |
| Four read-only endpoints (`prepaid/overview`, `prepaid/restaurants`, `prepaid/config`, `businesses/{b}/prepaid-detail`) under the existing SuperAdmin commercial-billing group | `PrepaidAdminController`, `Admin/PrepaidAdminReadService`, `Admin/BillingConfigReport` |
| Catalog endpoint now also returns every version (newest first) | `EntitlementAdminController::catalog` |
| Commission-terms formatter shared with Phase 8 (no second copy) | `Payg/CommissionTermsPresenter` |
| Typed client for endpoints that existed (Phase 5/6/7) but had no screen | `prepaidAdminApi.ts` |

Mutations: **only** the two existing, audited, idempotent finance-incident endpoints (acknowledge / resolve), now with a UI. Top-up approve/reject/reverse keep their Phase 3/7 screen; pricing keeps Finance → Setup. No new money-moving endpoint exists.

## 2. Plan traceability

| Requirement | Status | Evidence |
|---|---|---|
| Unified billing overview: cohorts, trial status, wallet health, access states, incidents | **Done** | `PaygHealth`; `prepaid/overview`; every number links to the list it counts. |
| Per-restaurant detail: verified balance, available funds, holds, commissions, top-ups, refunds, wallet history | **Done** | Ledger panel (breakdown from ledger rows, holds, top-up claim counts, commission terms now / after trial). Wallet transaction history reuses the existing Wallet tab; commission refunds shown as ledger reversals. |
| Top-up approve/reject/reverse with accurate audited status | **Existing, unchanged** | Linked from Health and the Ledger panel; History panel shows the audit trail. |
| Negative-wallet incidents: outstanding / acknowledged / cleared / resolved, audited | **Done** | `PaygIncidents` (filters, URL state, confirm dialog, reason 3–500, double-submit lock, friendly 409/403/404 messages); the server (Phase 7) already enforces SuperAdmin-only, idempotent replay and "resolve only when cleared". |
| Read-only PAYG pricing versions, commission rules, entitlement/add-on catalog versions | **Done** | `PaygPricingFeatures` (no input, switch, checkbox or button on that page — asserted). |
| WhatsApp usage + Meta billing owner, estimates separated from invoices | **Done** | WhatsApp panel: "Estimate only … not verified against any Meta invoice", "Invoice: not verified", unknown-owner alert, incomplete-evidence wording. |
| Filtering, pagination, dates, empty/error/loading, tenant-safe drill-down | **Done** | URL-synced filters; per-section loading/empty/error with retry; detail keyed by id and tested to never contain another restaurant's rows. |
| Feature-flag and configuration visibility without enabling policies | **Done** | `BillingConfigReport` uses an explicit whitelist (the services config holds secrets); unset grace length is "Not configured". |
| **SKU price editor / grace-period editor** | **Deliberately not built** | The brief says read-only for pricing/catalog; no SKU price, grace length, auto-renewal or Meta pass-through is approved (contract §15.4, M-3). Shown as "not implemented / not configured". |
| Anomalies at list level | **Partly** | Negative balance, ledger mismatch, missing pricing, suspended-but-funded, outstanding incident, expired add-ons. Unresolved FX and missing Meta ownership are reported **per restaurant** (WhatsApp panel), not as list filters. |

## 3. Safety gates

1. **No invented terms** — nothing renders a default for price, grace, commission, renewal or pass-through; unreadable/unset values say so.
2. **No second ledger / balance math** — the read service sums only `wallet_transactions`, `wallet_reservations`, `business_wallets`, `wallet_topups`, incident tables. The list aggregate for "ledger mismatch" applies the same three invariants as `WalletService::verifyIntegrity`; a test tampers a wallet and asserts both agree. Every listed figure is asserted equal to `WalletService::summary`.
3. **Legacy weekly preserved** — weekly restaurants are excluded from PAYG counts (shown as a separate number) and the PAYG sheet tab is hidden for them; no weekly file was changed other than the Finance tab list.
4. **Reports verified against the ledger** — see tests below; PostgreSQL race tests assert zero inconsistent reads while the ledger churns.
5. **Tests**: unauthorized (anonymous, owner, manager), mutations refused for non-SuperAdmin, double-submit (UI lock + server idempotent replay), concurrent reads vs. ledger writes, tenant boundaries, audit history.
6. **Flags OFF**, 9. no merge/deploy/prod/shared migration/earlier-PR change/Phase 10.

## 4. Test evidence (Windows 11, PHP 8.2.12, Node 24; throw-away `pgvector/pgvector:pg16` on 127.0.0.1:55432)

| Suite | Result |
|---|---|
| Laravel full suite (SQLite) | **2713 passed** (17 426 assertions) |
| Phase 9 backend feature tests (14) + Phase 8 API tests (14) | 28 pass on SQLite **and** on PostgreSQL |
| PostgreSQL `PostgresConcurrency` suite (fresh DB) | **97 passed** (incl. 2 new Phase 9 read-vs-write races) |
| Dashboard Vitest | **1131 passed** (121 files) incl. 20 new Phase 9 tests; `tsc --noEmit` clean; `npm run build` OK; no `dist` tracked |
| Storefront (`webui`) Vitest / tsc | 119 passed / clean |
| Pint | passes on new files |

Accessibility is asserted in component tests (named controls, labelled tables with `caption`/`scope`, `aria-pressed` filters, `role=alert` on the mismatch and unknown-owner warnings, dialog with labelled textarea). **Visual screenshots (desktop / 390 px) were NOT produced this round** — a browser harness needs authenticated SuperAdmin fixtures that I did not build; this is a gap for the reviewer or Phase 11.

## 5. Findings during the work (disclosed)

- **PG-only SQL bug found and fixed:** `LIKE ? ESCAPE '\'` fails under PDO-pgsql (HY093) yet passes on SQLite; changed to `ESCAPE '!'`. Found only by the PostgreSQL race tests.
- **False "ledger mismatch" under concurrent writes:** multi-statement reads straddled a commit; reads now run in a `REPEATABLE READ` snapshot on PostgreSQL (negative control confirmed the failure without it).
- **Phase 8 defect fixed here:** `ledgerView()` matched `'adjustment'`, but the ledger type is `reservation_adjustment`, so held-amount changes showed as "Wallet entry". Fixed in `billingDisplay.ts` + type comment, regression test added to `phase8BillingUi.test.tsx`. This touches Phase 8 code and is called out for the reviewer.
- `financeWorkspaceSurface.test.ts` pins the Finance tab list; updated from six to seven sections (the one intended change to an existing test).
- **PostgresFinancialCycle suite: 6 failures, pre-existing.** Reproduced identically on `ffba501` in a clean worktree (AI spend-reservation code, no relation to Phase 9). Not part of the required gate; not fixed here.
- **Environment note:** `.env.pgsql.testing` points at port 5432 (the local PostgreSQL service). Before I exported `DB_PORT=55432`, two runs of `migrate:fresh` and the pgsql suite executed against the disposable database **`orderpilot_concurrency_test` on the local 5432 service**, wiping its tables. It is the named throw-away test database, but contrary to earlier reports' "local service untouched", this round touched it. Other databases were not affected.
- Pint reordered unrelated imports in `routes/api.php`; that churn was reverted so the route diff is 6 added lines.

## 6. Risks

| Risk | Mitigation / residual |
|---|---|
| List queries over many restaurants | Paginated (≤50/page); not load tested, no query-count assertion. |
| Snapshot read cost on PG | Read-only, short; only on the four GET endpoints. |
| Incident actions are the only writes | Server-side SuperAdmin check, reason required, idempotent; UI lock + confirmation. |
| Visual regressions untested | See §4; recommend a browser pass in Phase 11. |

## 7. Product decisions needed (none taken here)

1. SKU prices and the add-on sale switch (still unapproved).
2. Grace length (72 h remains a proposal only; unset shows "Not configured").
3. Whether unresolved-FX / missing-Meta-owner should become list-level filters.
4. Whether SuperAdmin should be able to edit commission from the PAYG tab or keep it only in Setup (current: Setup only).
