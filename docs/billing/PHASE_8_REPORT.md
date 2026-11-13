# PHASE 8 — Restaurant billing hub and customer-facing recovery experience (report)

**Plan:** Master Plan V1.1 — Phase 8 section and §9 (§9.1 billing hub, copy guidance, modal spec, accessibility; §9.2 route/access rules), read in full for this round; §3, §4.2, §6.4 · **Contract:** `BILLING_POLICY_CONTRACT_V1.md` §2, T-2/T-4, §5a, W-1/W-5, §7 (C-2, C-10), R-4, §10 (M-2…M-10), §11, §11a
**Date:** 2026-11-13 · **Status:** STOPPED — AWAITING RE-REVIEW (review round 1 applied, §2). Phase 9 not started.

```text
BRANCH:       feat/phase-8-restaurant-billing-ui (same branch)
BASE HEAD:    f58f923 (feat/phase-7-commercial-access-lifecycle, Draft PR #108 — passed review, unchanged, unmerged)
PR:           Draft #109 https://github.com/OrderPilotpk/orderpilot-v2/pull/109 (base feat/phase-7-commercial-access-lifecycle)
COMMITS:      c0c9cfe, d31d909 (round 0) + review round 1 (this report)
STAGING/PROD: NONE. No deployment, no shared database, no env change.
FLAGS:        all OFF and untouched — COMMERCIAL_ACCESS_LIFECYCLE_MODE=off (no grace length), COMMERCIAL_ADDON_PURCHASES_ENABLED=false,
              COMMERCIAL_PAYG_COMMISSION_V2=false, META_BILLING_CAPTURE_ENABLED=false
```

## 1. Requirements → implementation checklist

### 1.1 Master Plan V1.1 — Phase 8 tasks

| Plan requirement | Status | Where / evidence |
|---|---|---|
| Single Billing hub: Overview, Transactions, WhatsApp Usage, Premium Features; mobile-first | **Done** | `WalletBillingSettings` hub with an accessible 4-section tablist (`?section=` in the URL, arrow keys, 2×2 on mobile); `PaygBillingOverview`, `BillingTransactions`, `BillingWhatsAppUsage`, `BillingPremiumFeatures`. Screenshots §5. |
| Real server-derived trial/wallet/fee/add-on badges; plain language; accurate PKR | **Done** | `GET /billing/summary` (one snapshot); `formatPkrMinor` (integer paisa); `formatRate` (integer basis points); no technical labels. |
| Locked premium navigation → price modal → debit confirmation or top-up → entitlement refresh | **Not built (blocked)** | No add-on SKU or price is approved and purchases are disabled (contract §15.4, E-6). Building the modal would mean inventing terms. The Premium section shows states and explanations, with **no purchase action**. |
| Per-number free service usage, pass-through charges, estimate/reconciled distinction, budget settings | **Partly done** | Per-number usage, allowance, billable, estimates labelled as estimates, who Meta bills, coverage: **done**. Pass-through charges: **none exist** (no policy signed, M-3), stated so, never invented. Reconciled (invoice) figures: not built in Phase 5 (estimates only), stated. Budget settings: no backend, **not shown** (plan §9.1: "don't display an action whose backend is unimplemented"). |
| UI handles trial-funded, grace, insufficient funds, paid-but-paused, suspended without blank/error loops | **Done / n.a.** | All states are rendered and tested. Suspended owners cannot log in (`BUSINESS_SUSPENDED`, Phase 2/7), so the hub never renders for them. `ACCOUNT_NOT_OPERATIONAL` has wording if ever reported. |
| Manager read-only; owner-only purchases/top-ups; accessible loading/errors/empty states | **Done** | Manager: no Add money/Add funds, "Only the restaurant owner can add funds". Server enforces (`business.role:owner` on top-up). Loading, error (`role=status`, retry) and empty states in every section. |
| Tests: RTL/Vitest, API mocks for every state, strict role separation, no optimistic false unlock, mobile checks | **Done** | `phase8BillingUi.test.tsx` (43), `prepaidWalletUi.test.tsx` (25), `onlineOrderingPaused.test.tsx` (8); Playwright screenshots at 390 px and 1280 px. |
| Browser end-to-end top-up → verify → purchase | **Not run** | Purchase is disabled. A real-backend browser E2E needs staging (Phase 11). Top-up submit → SuperAdmin verify → recovery is covered by backend API tests (Phase 7) and component tests (top-up form). |
| Gate: owner can answer "Why charged?", "How much left?", "How many WhatsApp messages?", "Why is feature locked?" in one minute | **Met for the implemented data** | Overview strip (available, rate, this month's net, WhatsApp X / 1,000 free, features); Transactions (each charge with its order number and refunds); Premium labels with an explanation glossary. |

### 1.2 Master Plan §9.1 / §9.2

| §9 item | Status | Where |
|---|---|---|
| Top summary: status · Available balance [Add money] · Commission on AI orders [How it works] · This month's commissions · WhatsApp service msgs · Premium features [Explore features] | **Done** | `billing-summary-strip`, `billing-headline` |
| Overview: status, balance/reserved/available, commission rate, next action, trial countdown, active add-ons | **Done** | Overview section |
| Transactions: top-ups, commissions, Meta pass-through if applicable, add-on purchases, credits/refunds; filter; simple receipts | **Done** (Meta pass-through: none exists) | Ledger kinds, filter, pagination; top-up history with authorized proof viewing. Commission-receipt documents do not exist in the backend; the row shows order number, amount and balance after. |
| WhatsApp Usage | **Done** (no budget controls) | §1.1 |
| Premium Features: catalog, Included/Active/Locked badges, monthly prices, buy/cancel/renewal | **Partly done** | States and badges done. Prices, buy, cancel and renewal are not approved and not built. |
| Copy guidance | **Done**, adapted to real data | Trial wallet: "used only for commissions on orders placed after your trial ends (date)". Commission: "You pay X% … on completed orders taken by your WhatsApp AI assistant. AI costs are included." Meta: estimates, invoice final, not charged to wallet. Insufficient funds: "Your wallet cannot cover a new order commission. Add money to resume new AI orders". Paid but paused: "Paid until … — top up your wallet to resume order-taking". Locked add-on with price: **not shown** (no approved price). |
| Modal spec | **Not built** | Depends on approved add-on terms |
| Accessibility/responsiveness: mobile-first, PKR formatting, keyboard, skeleton not false zeros, failure states, no deep nesting, server badges | **Done** | One section level only. Loading text, never Rs. 0, while data loads. `role=tab/tabpanel`, arrow keys. Status regions for errors. |
| §9.2 no login loop; Billing/Support/Orders/recovery available | **Done** (Phase 7 + tested) | A paused restaurant keeps login, billing, orders and top-ups (Phase 7 tests); the hub banner says so. |

### 1.3 Review round 1 requirements

| Review item | Status | Evidence |
|---|---|---|
| Overview: effective rate from the authoritative pricing version | **Done** | `PaygPricingResolver::previewFor` — the version a new order would pin (trial version during the trial; paid terms from `trial_ends_at`). Unreadable → `null`, no rate shown. |
| This month's net settled commissions; exact PKR; UTC/time-zone period; refunds; historical pricing | **Done** | Ledger debits (`restaurant_order`) minus reversals of debits posted in the restaurant-time-zone calendar month (R-4). Historical rates are inherent: each debit is the order's pinned fee. API test with a Karachi month boundary and a cross-month refund. |
| Transactions: reuse `/billing/wallet/transactions`, top-ups, protected proofs; labels, pagination, filter, loading/empty; proof only when available and authorized | **Done** | `kind` filter added server-side (validated); tenant-own references; `has_proof` now true only with a stored file; proof via the existing owner/manager endpoint (404 → "The proof file is not available"). |
| WhatsApp usage via `/billing/whatsapp-usage` | **Done** | §1.1 |
| Premium features without purchase modal or activation | **Done** | §1.1 |
| **P1** AI wallet message must use the effective AI state; top-up only when funds are the sole blocker | **Done** | New `AiOrderStatusResolver`, used by `/billing/summary` **and** `/workspace` (same latent defect there, see §2). Shell banner fixed too. API + UI tests for all six cases. |
| Storefront `cartPersistence` failures | **Fixed** (environment leak) | §2.3 |

## 2. Review round 1 — findings and fixes

### 2.1 P1 — incorrect AI wallet-recovery message (and two more places with the same defect)

- **Cause:** `BillingSummaryController` reported `BusinessAccessPolicy::status()['reason_code']`, which is the *account* state. A wallet-empty restaurant whose AI was switched off by the owner or by OrderPilot got `PREPAID_TOP_UP_REQUIRED`, so the UI promised a top-up would help.
- **Fix:** `AiOrderStatusResolver` explains the **effective** state the bot obeys (`Business::isAiEnabled()`), checking reasons in blocker order:
  1. entitlement denied (account not operational / OrderPilot switch-off / legacy plan) → its reason;
  2. owner switch off → `AI_REQUESTED_DISABLED`;
  3. PAYG after the trial with unreadable pricing → `PRICING_UNAVAILABLE`;
  4. PAYG after the trial below the admission floor → `PREPAID_TOP_UP_REQUIRED` with **`top_up_resolves: true`**, the only case;
  5. legacy otherwise → unchanged wording.
  The owner switch was extracted from `isAiEnabled()` (`Business::aiRequestedActive()`, behaviour-preserving).
- **Same defect found and fixed in `/workspace`.** Its `ai_disabled_reason` told a restaurant with unreadable pricing to top up. It now uses the resolver (only that one case changes, to `PRICING_UNAVAILABLE`). The Settings badge has a label for it, and `ai_requested_active` uses the bot's own switch rule.
- **Same defect found and fixed in the shell banner.** "WhatsApp AI is paused — wallet top-up required" appeared when AI was switched off by OrderPilot (only three reasons were excluded). Now any reported reason other than the wallet suppresses it.

### 2.2 The four-section hub (§1)

The section is kept in `?section=`. The top-up history moved to Transactions; two existing tests gained a single "open Transactions" click, with their assertions unchanged.

### 2.3 Storefront `cartPersistence` — root cause: environment leak into tests, not a cart defect

- On `localhost`, `getStoreSlug()` uses `VITE_STOREFRONT_SLUG`. Vitest loads the developer's git-ignored `.env`/`.env.local`, which set a real dev slug (`john-cenas-business-8UCSQ`). The app therefore skipped the mocked `/resolve`, and the cart was saved and restored under that slug, while the tests (correctly) assert the `burger-joint` key.
- Proven by instrumenting the failing test: the cart was persisted, under the wrong key, and the restore UI worked.
- The untouched base `f58f923` passes 12/12 when the local env files are moved aside.
- **Fix:** `webui/vite.config.ts` → `test.env.VITE_STOREFRONT_SLUG = ""`, so tests never depend on a developer's env file. No assertion changed.
- **Result:** 119/119 with the local env present, and 119/119 without it (as on CI). No release impact: production builds and runtime are unaffected.

## 3. Files

| File | Change |
|---|---|
| `backend/app/Domain/CommercialBilling/Access/AiOrderStatusResolver.php` | **new** — effective AI state and reason |
| `backend/app/Models/Business.php` | `aiRequestedActive()` extracted from `isAiEnabled()` (same behaviour) |
| `backend/app/Services/WorkspaceService.php` | `ai_disabled_reason` from the resolver; `ai_requested_active` = bot rule |
| `backend/app/Http/Controllers/Api/V1/BillingSummaryController.php` | effective AI state, `top_up_resolves`, `commission` block (terms now/after trial, month totals) |
| `backend/app/Domain/CommercialBilling/Wallet/WalletTopUpReadService.php`, `.../WalletController.php` | ledger `kind` filter, tenant-own references, honest `has_proof` |
| `backend/routes/api.php` | `GET /billing/summary` (round 0) |
| `backend/tests/Feature/Phase8/BillingSummaryApiTest.php` | 13 tests |
| `frontend/src/features/settings/components/{WalletBillingSettings,PaygBillingOverview,BillingTransactions,BillingWhatsAppUsage,BillingPremiumFeatures}.tsx` | hub and sections (3 new) |
| `frontend/src/features/settings/api/{billingSummaryApi,walletBillingApi,whatsappUsageApi}.ts` | types/clients (`whatsappUsageApi` new) |
| `frontend/src/lib/billingDisplay.ts` | display logic (AI view, rate, terms, month, headline, ledger labels, Meta estimates) |
| `frontend/src/components/layout/AppShell.tsx`, `frontend/src/features/settings/SettingsPage.tsx` | banner reason fix; `PRICING_UNAVAILABLE` badge |
| `frontend/src/api/workspace.api.ts`, `frontend/src/types/index.ts` | `commercialAccess` (round 0) |
| `frontend/src/__tests__/phase8BillingUi.test.tsx` (43), `prepaidWalletUi.test.tsx` (2 navigation steps added) | tests |
| `webui/src/{App.tsx,lib/onlineOrdering.ts,lib/api.ts,features/storefront/*}`, `webui/src/__tests__/onlineOrderingPaused.test.tsx` | storefront pause (round 0) |
| `webui/vite.config.ts` | test env isolation (§2.3) |
| `docs/billing/phase8/*.png` | 15 screenshots |

No migration. Rollback = revert the commits.

## 4. Test evidence (Windows 11, PHP 8.2.12, Node 24; throw-away `pgvector/pgvector:pg16` on 127.0.0.1:55432 — local PostgreSQL service untouched)

| Suite | Result |
|---|---|
| Backend `tests/Feature/Phase8` | **13 passed** |
| Full Laravel suite (SQLite) | **2,698 passed, 0 failed, 0 skipped** (17,202 assertions) |
| `PostgresConcurrency` on two **new** containers | **95 / 95** both runs |
| Financial-read feature tests on PostgreSQL (APP_ENV=testing, temporary uncommitted config; engine confirmed by PG insert counters) | Phase 8 13 · Phase 7 26 · Phase 6 18 · Phase 3 23 · `PrepaidWalletTest` 32 · `WalletTopUpTest` 14 · `PrepaidAccessPolicyTest` 15 — all passed |
| Dashboard full Vitest (`--root D:/…`) | **120 files, 1,105 tests passed** |
| Dashboard `tsc --noEmit` / production build | clean / built (pre-existing chunk-size warning) |
| Dashboard ESLint | **not available**: the package has no ESLint flat config or lint script (pre-existing). `tsc` strict is the static check. |
| Storefront full Vitest | **12 files, 119 tests passed**, with and without local `.env` files |
| Storefront `tsc -b` / build / ESLint (changed files) | clean / built / clean |
| Pint (changed PHP) | passed |

Covered:
- **AI matrix** (API, `/workspace` and UI): owner off + empty wallet; OrderPilot off + empty wallet; pricing unavailable; AI on + insufficient funds (the only `top_up_resolves: true`); AI on + funded; active trial.
- **Trial boundary:** end-exclusive to the second, including the commission terms switching at that second.
- **Month figures:** Karachi month boundary (a debit at 23:59:59 local time falls in the previous month; 00:00:00 in the current one); a refund of last month's charge counts this month; net = gross − refunds, exact paisa.
- **Ledger:** `kind` filter, invalid kind 422, pagination meta, order and top-up references.
- **Proofs:** `has_proof` false without a stored file; another tenant's proof is 404.
- **Access:** tenant isolation and roles (owner and manager allowed; operator, other tenant and anonymous refused).
- **UI:** URL sections, keyboard navigation, server-only rate/net/allowance, unreadable terms show no rate, negative balance, late-snapshot isolation, ledger labels and signs, server-side filtering and paging, proof open and failure, Meta estimate-vs-invoice wording, coverage incomplete, unpriced never zero, empty and error states, no purchase button anywhere, shell banner P1.

## 5. Visual verification

Real components in a temporary, uncommitted harness (prefilled query data, no backend), captured with Playwright / Chromium 1248. There were no page errors and no horizontal overflow at 1280 px and 390 px. Figures, SKUs and amounts in screenshots are **fixtures**, not product terms.

| Screenshot | Shows |
|---|---|
| `hub-overview-desktop.png` | summary strip (status, available + Add money, 5%, month net, 840 / 1,000 free, features), trial, AI, commission terms and month figures, wallet |
| `hub-transactions-desktop.png`, `hub-transactions-mobile.png` | ledger with filters, signed amounts, balance after, paging; top-up history with proofs (mobile shot taken before the final right-alignment tweak of amounts) |
| `hub-whatsapp-desktop.png`, `hub-whatsapp-mobile.png` | per-number allowance, billable, estimate labelled, who Meta bills, incomplete-month note |
| `hub-features-mobile.png` | 2×2 section tabs on mobile (fix found in review), states, add-ons, label glossary |
| earlier round-0 shots (`trial-*`, `unfunded-*`, `grace-*`, `paused-*`, `store-*`) | trial, grace, paused and storefront states |

Visual review found and fixed: section tabs clipped on mobile ("Pre…") → 2×2 grid; ledger amounts mis-aligned when wrapping on mobile → right-aligned.

## 6. Risks

1. **Ledger order within one second.** Rows have second-precision timestamps and UUID ids (no ledger sequence; also noted in Phase 7 §10.5), so same-second entries can list in either order. Amounts and balances are unaffected.
2. **`/workspace` reason change:** a PAYG restaurant with unreadable pricing now sees `PRICING_UNAVAILABLE` instead of `PREPAID_TOP_UP_REQUIRED` (the intended fix). Any external consumer matching the old code would see the new value.
3. **WhatsApp figures are estimates.** No Meta invoice reconciliation exists (Phase 5). The UI says so everywhere.
4. **Shell banner freshness** (from round 0): updates on workspace load and whenever the billing hub reads the summary.
5. **No full browser E2E** against a real backend (needs staging, Phase 11).
6. Copy is English-only (Urdu-ready structure).

## 7. Product decisions still open

1. Add-on SKUs, prices, periods, cancellation/renewal terms and enabling purchases, before the plan's price modal and "Unlock for PKR X" can exist.
2. WhatsApp spend budget and alerts (plan §6.4): no backend.
3. Meta pass-through policy (M-3): none today; the UI states that nothing is charged to the wallet.
4. Grace length and channel policy (Phase 7), owner notifications, storefront "Open" badge while paused (round 0).
5. Commission receipts as downloadable documents (not in the backend).

The master plan file was added untracked at `docs/ORDERPILOT_COMMISSION_PAYG_MASTER_IMPLEMENTATION_PLAN_V1_1.md` by the reviewer and was **not committed** by this round.
