# PHASE 8 — Restaurant billing UI and customer-facing recovery experience (report)

**Plan:** Master Plan V1.1 Phase 8 (§9.1 billing hub, §9.2 route/access rules) · **Contract:** §2, §3 (T-2, T-4), §5a, §6, §11, §11a (L-6, L-10)
**Date:** 2026-11-13 · **Status:** STOPPED — AWAITING REVIEW. Phase 9 not started.

```text
BRANCH:       feat/phase-8-restaurant-billing-ui (new, isolated)
BASE HEAD:    f58f923 (feat/phase-7-commercial-access-lifecycle, Draft PR #108 — passed review, unchanged, unmerged)
PR:           Draft #109 https://github.com/OrderPilotpk/orderpilot-v2/pull/109 (base feat/phase-7-commercial-access-lifecycle)
COMMIT:       c0c9cfe (+ this docs commit)
STAGING/PROD: NONE. No deployment, no shared database, no env change.
FLAGS:        untouched — COMMERCIAL_ACCESS_LIFECYCLE_MODE=off, no grace length, COMMERCIAL_ADDON_PURCHASES_ENABLED=false,
              COMMERCIAL_PAYG_COMMISSION_V2=false, META_BILLING_CAPTURE_ENABLED=false
```

## 1. What I found before building

| Area | Finding |
|---|---|
| Billing tab | `BillingModeSwitch` → PAYG gets `WalletBillingSettings` (balance / held / available, top-up claim, history); weekly keeps `BillingUsageSettings`. No trial date, AI-order status, commercial access or entitlement view for PAYG. |
| Trial | Only `/auth/me` `access.trial_state` (no date) and `/subscription` `trial_ends_at`. Nothing said that trial-time top-ups are used only after the trial (contract §11 "used after <date>"). |
| Shell banner | Told every unfunded PAYG owner "QR/Web ordering remain available" — false once Phase 7 enforcement pauses a channel. |
| Entitlements | `/billing/entitlements` existed; the dashboard used them only for feature locks. Tenants could not see their purchased add-on periods. |
| Storefront (`webui`) | Phase 7 added `restaurant.onlineOrdering` to the menu, but the storefront ignored it, and an `ONLINE_ORDERING_PAUSED` refusal fell into a generic "Order placement failed" alert. |
| Notifications | No customer/owner billing notification channel exists; none added (no channel is approved). |

Collecting these answers from four endpoints on the client would show an inconsistent snapshot, and countdowns would run on the device clock. So one read-only endpoint was added.

## 2. What was built

### Backend (read-only, no financial logic)
- `GET /api/v1/billing/summary` (`BillingSummaryController`; owner/manager; tenant-scoped by the existing workspace middleware). It is one snapshot of decisions made elsewhere: `server_time`, timezone, trial `{state, started_at, ends_at}` (end-exclusive), wallet (balance / reserved / available / pending), AI admission (`new_orders_permitted`, `reason_code`), Phase 7 `commercial_access`, Phase 6 entitlements with names, `addon_purchases_enabled`, the restaurant's own add-on periods. It writes nothing and invents no value.

### Dashboard (`frontend`)
- **`PaygBillingOverview`**, shown above the wallet:
  - **Trial:** state, exact end date/time in the restaurant's time zone, and time left.
  - **New WhatsApp AI orders:** on, paused because of the wallet (with an "Add funds" action), or paused for another reason (pricing unreadable → contact support; AI switched off → no top-up pressure).
  - **Online ordering:** grace with the **server** deadline and a countdown, or paused with per-channel status. Shown only when `enforced: true`.
  - **Features:** every entitlement state, including "Paid until … — top up your wallet to resume order-taking" (paid but paused), and add-ons purchased (or "purchases are not open yet, so nothing is charged").
  - "Status as of …" with a refresh.
- **Wallet:** "Available after your trial" during the trial, plus a note that money added now is used only for commissions on orders placed after the trial ends. Also notes for a negative balance (after a reversed top-up; nothing is charged automatically), held funds and pending claims. A zero or negative available amount is no longer styled as green "good" money.
- **"Add funds"** opens the existing owner-only top-up form. Managers see "Only the restaurant owner can add funds".
- **Shell banner:**
  - When the server enforces grace or a pause, it states what is paused and the server deadline. It never claims QR/web stay open, and it says the dashboard, existing orders and billing stay available.
  - Otherwise the existing wallet banner is unchanged.
  - A newer summary updates the banner's state, but only for the restaurant still open.
- **Library:** `lib/billingDisplay.ts` holds all display decisions as pure, tested functions. Countdowns use `server_time` plus the elapsed time since receipt, so a wrong device clock never lengthens or shortens a trial or grace period. A passed deadline triggers one re-read.

### Storefront (`webui`)
- `lib/onlineOrdering.ts` decides per visitor channel (dine-in → `tableQr`, otherwise `web`).
- A paused channel keeps the menu readable. It shows the **server's** customer-safe message (no billing words) and disables adding and checkout, also for dine-in when table QR is paused.
- A stale menu refused with `ONLINE_ORDERING_PAUSED` re-reads the menu, shows the pause and keeps the cart.
- A missing or malformed `onlineOrdering` is treated as open, because the server enforces anyway.

### Not done (on purpose)
Purchase UI (purchases are disabled; no SKU or price is approved), any notification, enabling any flag, SuperAdmin screens (Phase 9), changes to the weekly billing screen.

## 3. Files

| File | Change |
|---|---|
| `backend/app/Http/Controllers/Api/V1/BillingSummaryController.php`, `backend/routes/api.php` | new read-only endpoint |
| `backend/tests/Feature/Phase8/BillingSummaryApiTest.php` | new, 6 tests |
| `frontend/src/features/settings/api/billingSummaryApi.ts`, `frontend/src/lib/billingDisplay.ts`, `frontend/src/features/settings/components/PaygBillingOverview.tsx` | new |
| `frontend/src/features/settings/components/WalletBillingSettings.tsx` | overview, trial/negative/held notes, available styling, shared refresh |
| `frontend/src/components/layout/AppShell.tsx` | commercial-access banner |
| `frontend/src/api/workspace.api.ts`, `frontend/src/types/index.ts` | `commercialAccess` mapping (validated), `mapWorkspace` exported for tests |
| `frontend/src/__tests__/phase8BillingUi.test.tsx` | new, 23 tests |
| `webui/src/lib/onlineOrdering.ts`, `webui/src/lib/api.ts` | channel decision, `onlineOrdering` type |
| `webui/src/App.tsx`, `webui/src/features/storefront/{customer-menu-page,customer-checkout-page,customer-deal-dialog,customer-product-customization-dialog}.tsx` | pause display, stale-menu refusal handling |
| `webui/src/__tests__/onlineOrderingPaused.test.tsx` | new, 8 tests |
| `docs/billing/phase8/*.png` | screenshots (§5) |

No migration. Rollback = revert the commit.

## 4. Test evidence (Windows 11, PHP 8.2.12, Node 24)

| Suite | Result |
|---|---|
| Backend `tests/Feature/Phase8` | **6 passed** |
| Full backend suite (SQLite) | **2,691 passed, 0 failed** (= 2,685 + 6) |
| Dashboard full Vitest (`--root D:/…`) | **120 files, 1,085 tests passed** (= 1,062 + 23) |
| Dashboard `tsc --noEmit` / `npm run build` | clean / built (pre-existing chunk-size warning) |
| Storefront full Vitest | **115 passed, 4 failed** = 8 new passing + the **pre-existing** `cartPersistence.test.tsx` failures (the same 4 fail on the untouched base `f58f923`; introduced by `3018449`, outside this phase) |
| Storefront `tsc -b` / `npm run build` / ESLint on changed files | clean / built / clean |
| Pint on new PHP | passed |
| PostgreSQL | **not run**: no financial logic, wallet path or migration changed (the only backend change is a read-only aggregate of existing services, covered on SQLite). |

The tests cover:
- **Trial:** end-exclusive to the second (API and UI), exact end in the restaurant's time zone, trial top-ups labelled "after your trial".
- **Money:** exact balance/held/available, including negative, and reserved funds reducing available.
- **Countdown:** correct with the device clock 5 hours fast. A passed deadline gives exactly one re-read and never a negative countdown.
- **Shown only when enforced:** off / observe / healthy / missing / malformed all show nothing.
- **Permissions:** owner gets "Add funds"; manager gets "owner only"; operator and other tenants get 403 on the API; operators see the banner without a link; the SuperAdmin support view hides the banner; weekly restaurants get no wallet.
- **Failure and staleness:** the summary failing to load hides only the overview (the wallet still works, nothing is granted); a late answer for another restaurant is ignored; workspace mapping drops malformed data.
- **Storefront:** per-channel pause, server message only, stale-menu refusal re-reads and keeps the cart, missing field means open.

Self-review findings fixed before pushing:
- Duplicate mount fetch (two query observers with `staleTime: 0`).
- The wallet note and figures came from different fetches.
- The shell banner went stale after recovery.
- `role="alert"` on a non-urgent load error.
- Awkward "table qr ordering … orders" copy.
- Negative "available" shown in green.

## 5. Visual verification

Rendered the real components in a temporary, uncommitted harness (prefilled query data, no backend) and captured with Playwright (Chromium 1248). There were no page errors and no horizontal overflow at 1280 px or 390 px. The add-on SKU and amount in the paused screenshots are **display fixtures only**, not product terms.

| Screenshot | Shows |
|---|---|
| `trial-desktop.png` | trial with exact end and time left; "Available after your trial"; trial top-up note; no add-ons, nothing charged |
| `unfunded-desktop.png` | AI orders paused with Add funds; lifecycle off → no grace/pause shown, original banner |
| `grace-desktop.png`, `grace-mobile-manager.png` | enforced grace: server deadline and countdown, channels open; manager told only the owner can add funds |
| `paused-desktop.png`, `paused-mobile.png` | enforced pause: banner, channels paused, paid add-on "top up to resume order-taking", negative balance in red with note |
| `store-menu-mobile.png`, `store-menu-desktop.png`, `store-checkout-mobile.png` | storefront: readable menu, customer-safe pause message, checkout blocked |

## 6. Risks

1. **Shell banner freshness:** it updates from `/workspace` (once per session) and from the billing summary when the billing tab is open. A pause starting while the owner stays on another page appears on the next workspace load or billing visit. The server enforces regardless.
2. **Storefront "Open" badge** still shows opening hours while online ordering is paused (accurate, but possibly confusing; see §7).
3. **Pre-existing storefront failures** (`cartPersistence`, 4 tests) are unrelated and still need their own fix.
4. Accessibility is semantic (status regions, labelled buttons, no colour-only meaning, no live region on the ticking countdown). No automated axe or screen-reader audit was run.
5. Copy is English-only (Urdu-ready structure, no translation yet).

## 7. Product decisions still open

1. Grace length and channel policy (from Phase 7). The UI shows whatever the server enforces and nothing while it is off.
2. Whether the storefront should hide the hours "Open" badge while online ordering is paused.
3. Owner notifications (in-app centre, e-mail) for trial end, grace start and pause: none exist or were built.
4. Add-on SKUs, prices and purchase UI (Phase 6 decisions). The UI states purchases are not open.
5. Wording for managers (today: "Only the restaurant owner can add funds").
6. Whether the commission rate in force should be shown on the billing screen (not shown; only server facts are displayed).
