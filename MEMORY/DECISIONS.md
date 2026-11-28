# Architectural Decision Record (Temporal Memory)

> [!NOTE]
> This document tracks system decisions with temporal validity (`valid-from`, `valid-to`, `status`). It prevents the AI agent from applying obsolete patterns when system contracts evolve.

---

## 📜 DECISION RECORDS

### ADR-072: Verified Prepaid Wallet Top-ups Count as Paid in SuperAdmin Trial Reporting (Phase 6)
- **Status**: `ACTIVE`
- **Valid-From**: 2026-11-11
- **Scope**: `Business::hasPaidTopUp()` and `Business::scopeTrialExpiredUnpaid()`, which feed only `SuperAdminController` (overview trial-expired KPI and active KPI, trial alerts, recent businesses, list `status` filter and `is_trial_expired`, show `status`/`trial_expired`). No change to `isTrialExpired()`, `trial_ends_at`, `BusinessAccessPolicy`, wallet writes, top-up workflow, weekly billing or subscriptions.
- **Root cause**: SuperAdmin "paid" evidence was only a legacy AI budget top-up entry (ADR for PR #92). A prepaid restaurant whose wallet top-up was verified stayed "Trial Expired" in counts, alerts, filters and status.
- **Rule**: Paid = a legacy AI budget top-up entry OR at least one `wallet_topups` row whose status is still `verified`. Pending and rejected claims never reached the ledger; a reversed verification is money not received, so `reversed` does not count (another still-verified top-up keeps the restaurant paid). An exhausted wallet does not undo the payment: insufficiency is the separate `BusinessAccessPolicy` `wallet_state` (`insufficient`, reason `PREPAID_TOP_UP_REQUIRED`), which still pauses new AI orders and paid features. `wallet_topups` is queried directly (no tenant scope in the SuperAdmin context). Weekly restaurants cannot have wallet top-ups, so their behaviour is unchanged.
- **Verified unchanged**: the real trial date is still shown; access still treats the trial as ended; an empty wallet never blocks free Web/QR orders (they take no wallet hold); suspended restaurants are not resolved by the storefront; signup-created pending restaurants (`is_active=false`) are blocked the same way.
- **Storefront approval (fixed in a follow-up commit)**: `StorefrontTenantResolver` checked `is_active` but not `approval_status`, so a pending or rejected restaurant whose record was active had a public storefront. Every resolution path (localhost/test host slug, `*.base_domain` subdomain, verified custom domain) now refuses `pending` and `rejected`, answering `NOT_FOUND` like an inactive restaurant; every public menu, host-resolve, table and ordering endpoint uses this resolver. Approved restaurants, and a NULL approval treated as legacy approved (the column is NOT NULL today), are unchanged. Order tracking by order id does not use the resolver and was not changed. Validated by `StorefrontApprovalAccessTest` (5 tests).
- **Validation**: `TrialToPaidReconciliationTest` 4 tests / 149 assertions (2 fail on the previous model, 2 preservation tests pass on both); 15 related suites 174 tests passed.

### ADR-071: Finance Costs Coverage and Setup Billing-Type Grouping (Finance Phase 5)
- **Status**: `ACTIVE`
- **Valid-From**: 2026-11-11
- **Scope**: Wording and grouping only in `FinanceCosts`, `FinanceSetup`, `ReceivingAccountsSection`, `FinancePage`. No calculation, API, pricing control, version history, restriction, receiving-account or billing-rule change.
- **Costs coverage (verified)**: `/superadmin/ai/overview` sums priced (`cost_status = calculated`, finalized) `ai_provider_calls` by `provider_mode` (managed / business_api = BYOK / unclassified). Gemini calls are priced from the versioned Gemini catalog. Bedrock Converse calls (Nova, Claude) are recorded with the same metering and priced from `config('ai.bedrock.pricing.rates')` (AWS price list `aws-bedrock-price-list-2026-10-30`) only when `AI_BEDROCK_PRICING_ENABLED` is true (default false in config and both deploy workflows); otherwise they stay `unresolved`. Models or embedding calls without a configured rate (e.g. Titan embeddings) also stay unresolved. Unresolved calls are counted in "Cost Not Calculated", never as zero. The total card includes BYOK value, which is not an OrderPilot expense. WhatsApp transport, hosting and other operating expenses are not in this ledger.
- **Setup grouping**: "Legacy Weekly Billing" (fee template, bills and payment terms, reminders), "Prepaid PAYG Billing" (versioned PAYG pricing) and "Shared by Both Billing Types" (receiving accounts, account protection, policy history). Verified: the default template only prices restaurants not made prepaid on approval; receiving accounts also gate which wallet top-up methods are offered; PAYG pricing changes are written to the same policy audit; account exposure is weekly debt only (ADR-069).
- **Deferred**: The Costs page cannot show whether Bedrock pricing is currently enabled (the overview API does not expose the flag), so the wording is conditional. No legacy subscription/plan labels exist in the Finance components; `PlansBillingPage` (outside Finance, read-only, mock feature matrix) was not changed.

### ADR-070: Restaurant-Level Prepaid Wallet Period Totals (Finance Phase 4B)
- **Status**: `ACTIVE`
- **Valid-From**: 2026-11-11
- **Scope**: New read-only `GET /api/v1/superadmin/commercial-billing/businesses/{business}/wallet/summary?period_start&period_end` (same SuperAdmin group, same validation as `overview`), the Restaurant Wallet tab, and Business 360 wording. No wallet writes, checkout, settlement, payment verification, account limits, pricing, schema or routes outside this one GET.
- **One rule set**: `CommercialAdminReadService::walletLedgerNets(start, end, ?businessId)` is the single ledger aggregation used by both the platform `prepaid_wallet` summary (unscoped, results unchanged) and `restaurantWalletPeriodSummary` (scoped). Net top-ups = top-up credits − reversals of top-up credits; net commissions = order debits − reversals of order debits; UTC `[start,end)` by posting time; a reversal counts in the period it was posted and may make a period negative; pending/rejected claims never reach the ledger. The restaurant scope filters both the ledger rows and both sides of the reversal join by `business_id`. Default period: current UTC month.
- **Response**: `business_id`, `period {start,end,semantics}`, `currency`, `net_topups_received`, `net_commissions_collected` (money objects). Deliberately no live balance or weekly figures, so nothing is summed with them.
- **UI**: The Wallet tab's "Selected period" section uses the Restaurant Billing activity period (URL `period`/`start`/`end` via `getFinancePeriodRange`, passed by `RestaurantBillingDetailSheet`; current month when absent). Query key `['admin-restaurant-wallet-summary', businessId, period_start, period_end]`. Live position, top-up history and ledger are unchanged. Business 360 keeps its labels and adds hints: accrued fees are not necessarily unpaid, Amount Due/Overdue are weekly bills only and persist after a switch to prepaid, top-ups are restaurant funds and wallet commissions live in Finance → Restaurant Billing → Wallet.
- **Period picker**: Restaurant Billing has its own Current Month / Previous Month / Custom Range selector (same `getFinancePeriodRange` and validation as the Overview). It writes `period`/`start`/`end` while keeping every other param (`business_id`, `detail_tab`, filters), pushes a history entry per change (back/forward restore the period and custom inputs), and resets both list pages to 1. Switching Finance tabs still starts from the section alone (ADR-068, unchanged), so the period resets to the current month when moving between sections by tab. The detail sheet is modal, so in the UI the period is chosen with the sheet closed or arrives through the URL/history; an open restaurant stays open across any period change.
- **Validation**: `SuperAdminRestaurantWalletSummaryTest` 7 tests / 40 assertions; 10 related backend suites 116 tests passed; 14 affected frontend files 149 tests passed; `npm run build` passed.

### ADR-069: Prepaid Wallet-Path Orders Are Never Weekly Account Exposure (Finance Phase 4A)
- **Status**: `ACTIVE`
- **Valid-From**: 2026-11-11
- **Scope**: `CommercialAccountExposureService::calculateExposure` (read-only exposure used by account limits, restriction checks, the SuperAdmin Account Protection panel and the tenant overview) and Finance Overview labels. No change to checkout, holds, settlement, refunds, statements, payment verification, ledger writes, schema or routes.
- **Root cause**: Exposure counted every `charged` `OrderBillingEntry` without a statement item as unbilled weekly debt. Wallet-path orders never get a statement item (`CommercialStatementService::entriesForPeriod` excludes them), so each wallet-collected prepaid fee — and any adjustment on such an entry — accumulated as phantom debt, could push a prepaid restaurant to `limit_exceeded` and make it restrictable.
- **Rule**: An entry is excluded from unbilled fees, and its entry-linked adjustments from unbilled adjustments, when a `wallet_reservations` row exists for (`business_id`, `restaurant_order`, order id) — the same historical evidence as `entriesForPeriod` and `WalletService::orderIsOnWalletPath`, valid whether the hold was settled, released or refunded and independent of the restaurant's current billing mode. Weekly-era orders have no hold, so their unbilled fees and all finalized unpaid statements (including ones reopened after a switch to prepaid, e.g. by a reversed collection) remain exposure. Adjustments on open statements are unchanged.
- **Reporting**: `accrued_gross_fee`/`billable_orders` intentionally keep prepaid fees (fees earned, not cash). `prepaid_wallet.net_commissions_collected` is the cash already collected for that subset, so the Overview now states it is included in OrderPilot Fees and must never be added to it. Top-ups remain customer funds; weekly collections remain separate.
- **Deferred**: Tenant `CommercialReadService` `estimated_charges`/`current_week.estimated_fee` also include wallet-path fees (an accrual; only the weekly owner screen shows them, and prepaid owners see the wallet screen instead). The admin businesses list accrual columns likewise include prepaid fees. No per-restaurant period wallet summary exists. PostgreSQL-specific tests were not run for this read-only change; the SQL mirrors `entriesForPeriod`.
- **Validation**: `PrepaidWalletExposureTest` 6 tests / 45 assertions (4 fail on the previous service, 2 preservation tests pass on both); 15 related commercial/wallet suites 167 tests passed; affected frontend 9 files / 102 tests passed; `npm run build` passed.

### ADR-068: SuperAdmin Finance Phase 3 — Restaurant-Scoped Claim Queues and Reporting Boundaries
- **Status**: `ACTIVE`
- **Valid-From**: 2026-11-11
- **Scope**: Frontend navigation, filtering and labelling only (`FinanceWalletTopUps`, `FinancePayments`, `FinancePage`, `RestaurantWalletTab`). No backend, schema, wallet mutation, pricing, settlement, RBAC or tenant-access change.
- **Restaurant scope**: `/admin/finance?section=wallet-topups&business_id=<id>` passes `business_id` to the existing `GET superadmin/commercial-billing/wallet-topups` filter and opens on **all statuses** (full history). Without `business_id` the queue still defaults to `pending_verification`. The restaurant is part of the React Query key; changing it resets pagination; Clear filter removes only `business_id`.
- **Section switching**: Tab changes start from `?section=<to>` alone. `business_id` is carried only between the restaurant-scoped claim queues `payments` and `wallet-topups`; restaurant-sheet params (`detail_tab`), periods and other filters never leak into another section. Each switch is a history entry.
- **Labelling**: The `payments` section is "Weekly Payments" (legacy weekly statement payments); prepaid wallet top-ups are only in "Wallet Top-ups".
- **Reporting rule**: Verified top-up credits are advance customer funding, not OrderPilot revenue. `CommercialAdminReadService::prepaidWalletSummary` already reports net verified top-ups (ledger credits minus credit reversals dated by their own posting time; pending/rejected never reach the ledger) and net PAYG commissions (order debits minus debit reversals) for a `[start,end)` ledger-posting period, separate from weekly collections. It was reused unchanged.
- **Known limitation (deferred)**: There is no restaurant-specific period summary endpoint, so the restaurant-filtered Wallet Top-ups view shows claims only and deliberately no totals; totals are never derived from a paginated page. The restaurant's live balance/reserved/available is on its Wallet tab. Separately, the platform Overview's "OrderPilot Fees"/billable-order accrual and account-limit exposure count prepaid wallet-settled `OrderBillingEntry` rows as well — to be corrected in a later phase.
- **Validation**: `financePhase3RestaurantNavigation.test.tsx` 14 tests; 19 Finance-related frontend test files 213 tests passed; `npm run build` (tsc + Vite) passed.

### ADR-067: Restaurant-to-OrderPilot Commercial Payment Lifecycle
- **Status**: `ACTIVE`
- **Valid-From**: 2026-10-02
- **Scope**: Task 3A backend payment submission, verification, allocation, rejection, reversal, reads, APIs, and concurrency only. No proof upload, automated provider verification, receiving accounts, reminders, limits, enforcement, Finance UI, or Task 3B behavior.
- **Submission boundary**: Owner/Manager submission creates a tenant-scoped `commercial_payments` record in `pending_verification`. External references and notes are evidence only; submission creates no allocation and changes no statement balance.
- **Verification boundary**: A SuperAdmin verifies a pending payment with explicit positive allocations whose sum exactly equals the payment. Target statements must be finalized, same-business, same-currency, and have sufficient locked outstanding balance. No unallocated credit exists in V1.
- **Settlement rule**: Statement settled value equals the signed legacy `commercial_billing_collections` total plus allocation amounts whose parent payment is currently `verified`. Pending, rejected, and reversed payments contribute zero.
- **History and reversal**: Allocation rows are immutable and unique per payment/statement. Reversal preserves them, marks the payment `reversed`, and recalculates affected statements. Rejected payments cannot later be verified; a new submission is required.
- **Concurrency rule**: Verification locks the payment, then locks all target statements in deterministic UUID order inside one transaction. Concurrent verification of the same payment produces one allocation set; competing payments cannot over-consume the same statement balance.
- **Compatibility**: `commercial_billing_collections` and `CommercialCollectionService` remain supported as the legacy/manual receipt ledger. The new restaurant-submitted lifecycle uses `commercial_payments` and `commercial_payment_allocations`.

### ADR-066: Weekly Commercial Statements and Relational Finalized Membership
- **Status**: `ACTIVE`
- **Valid-From**: 2026-10-01
- **Scope**: Commercial statement lifecycle hardening only; no payment submission, verification, reminders, receiving accounts, limits, service restriction, or Finance aggregation.
- **Decision**: Commercial fees remain immutable per eligible completed order. Settlement statements cover the most recently completed business-local Monday-to-Monday week using `[start,end)` boundaries and are finalized idempotently by the weekly scheduler.
- **Ownership invariant**: `business_billing_statement_items.order_billing_entry_id` is database-unique. Membership rows are created only inside the statement finalization transaction, so one order billing entry can belong to at most one finalized payable statement even when statement periods overlap or finalization races.
- **Compatibility**: `entry_snapshot` remains a frozen audit/API compatibility snapshot. Open statements are refreshable candidate views that exclude relationally claimed entries; finalized statement reads use relational membership. Existing period/status/collection fields are unchanged.
- **Due dates**: Finalization sets `due_at` deterministically from the exclusive period end plus the configurable platform default `COMMERCIAL_BILLING_PAYMENT_TERMS_DAYS` (default 7). Open statements keep `due_at = null`.
- **Migration rule**: The additive migration preflights and backfills existing finalized snapshots. It aborts rather than guessing if historical finalized snapshots duplicate, omit, or cross-reference an order billing entry.
- **Validation**: Commercial focused tests passed 45 / 331; PostgreSQL commercial concurrency passed 5 / 65; full backend passed 955 / 4,778; frontend passed 39 files / 263 and production build passed.

### ADR-059: Business 360 Commercial Billing Hook Order Fix
- **Status**: `FIXED_LOCALLY_PENDING_BROWSER_RETEST`
- **Valid-From**: 2026-09-30
- **Root cause**: `BusinessCommercialBillingPanel` declared `collectMutation` and `adjustmentMutation` below loading/error early returns, so loaded renders executed more React hooks than loading/error renders.
- **Resolution**: Moved those two existing mutation hooks above all conditional returns. No billing calculations, API contracts, authorization, or commercial data behavior changed.
- **Validation**: Phase 6 frontend test passed `4 tests`; dashboard production build passed. No browser window was available for live acceptance in this environment.
- **Remaining**: Human/operator must retest Restaurant Billing & Usage, SuperAdmin Commercial Billing, and Business 360 Commercial Billing in the real local browser.

### ADR-058: Live Local Commercial Billing Acceptance Blocker
- **Status**: `RESOLVED_LOCALLY`
- **Valid-From**: 2026-09-30
- **Root cause**: The actual localhost developer SQLite database had commercial migrations 006, 007, and 008 pending. All six commercial tables were absent and `businesses.commercial_billing_status` was absent, causing authenticated restaurant, SuperAdmin, and Business 360 commercial requests to fail with database missing-table/column errors rather than legitimate empty states.
- **Resolution**: Created a non-destructive backup, applied only normal pending additive migrations 006–008, and verified all required tables/column. Existing counts were unchanged: users 9, businesses 25, customers 41, restaurant orders 55.
- **UI cleanup**: Renamed the active Business 360 `Usage & API` tab to `AI & Platform Costs`; labeled historical billing/spend-limit values as historical/internal without deleting historical records or changing runtime behavior.
- **Validation**: Commercial backend focused tests passed 23 tests / 142 assertions; frontend billing surface tests passed 3 files / 8 tests; dashboard build passed. Live browser tooling was unavailable in this environment, so final click-through must be confirmed by the operator.

### ADR-057: Billing / AI / Commercial Refactor — Final Local Regression Gate
- **Status**: `READY_FOR_FINAL_CODE_REVIEW`
- **Valid-From**: 2026-09-30
- **Scope**: Verification of completed Phase 1–6 work on local `develop`; no commit, push, deployment, AWS, staging, production, or destructive developer-database action.
- **Proven state**: Full backend regression passed `891 tests / 4,391 assertions`; isolated PostgreSQL commercial concurrency passed `4 tests / 54 assertions`; dashboard Vitest passed `36 files / 237 tests`; dashboard and WebUI production builds passed; commercial focused acceptance passed `23 tests / 142 assertions`.
- **Migration result**: Disposable SQLite apply and rollback of migrations 008/007/006 passed. Migration 008 drops its generated index before its column for SQLite compatibility. Historical AI, plan, subscription, provider-metering data and pricing history remain preserved; no default commercial percentage or historical backfill exists.
- **UI/security result**: Restaurant Billing & Usage remains read-only and tenant-scoped; SuperAdmin commercial APIs are explicit-business and protected; internal AI cost remains separate. No local browser tab was available for live click-through; source/API tests and builds pass.
- **Next**: final human code review and explicit local commit decision. No push or deployment performed.

### ADR-062: Gemini discovery is metadata-only and fail-safe

Google Models API discovery persists provider metadata and explicit approval/runtime/business-selectability classification without modifying the checked-in pricing catalog or historical provider pricing snapshots. Unknown models remain disabled until approved; incompatible models cannot become global defaults; provider failures preserve local state.

### ADR-061: Commercial Billing and SuperAdmin BYOK Completion
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-30
- **Supersedes where inconsistent**: Earlier Task 1-12 preview/billing decisions and the temporary SuperAdmin BYOK disablement.
- **Decision**: Commercial Billing is the only current customer-billing system. AI & Platform Costs remains internal provider-cost observability. Owner AI provider/model/BYOK writes are disabled; SuperAdmin provider mode, BYOK credential and global managed-model controls are live, audited and affect runtime. Managed credentials remain AWS Secrets Manager runtime inputs. A separate ECS scheduler task runs exactly one Laravel scheduler and does not schedule legacy AI statement generation.
- **Safety**: Commercial figures are persisted/snapshotted and server-filtered; malformed source totals are not charged. Secrets are neither serialized nor written to audit records. Historical AI financial records remain read-only archival data.
- **Validation**: Focused commercial, AI/security/runtime, frontend, CI/task-definition validation and broad project validation are recorded with the implementation completion report.

### ADR-060: Billing / AI / Commercial Refactor - Final Manual Acceptance
- **Status**: `READY_FOR_LOCAL_COMMIT`
- **Valid-From**: 2026-09-30
- **Scope**: Final local acceptance of the completed Phase 1-6 Billing / AI / Commercial Refactor on `develop`; no push, deployment, AWS, staging, production, or developer DB mutation.
- **Proven state**: Manual browser verification passed for Restaurant Billing & Usage, SuperAdmin Commercial Billing, Business 360 six-tab commercial UI, AI & Platform Costs, and commercial order detail. The SuperAdmin commercial order-detail API gap is closed and pricing resources expose `created_at`.
- **Preserved**: Historical AI credentials, provider metering/costing, plans, subscriptions, pricing history, tenant scoping, and separation of commercial billing from internal AI/platform costs.
- **Next**: Remote develop synchronization/push review after this local milestone commit; push remains explicitly unauthorized in this step.

### ADR-059: SuperAdmin Commercial Order Detail Read Contract
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-30
- **Scope**: Read-only closure of the Business 360 commercial order-detail API gap; no commercial calculation, eligibility, accounting, migration, RBAC, or pricing semantics change.
- **Decision**: Reuse `CommercialReadService::order()` through `GET /api/v1/superadmin/commercial-billing/businesses/{business}/orders/{entry}` rather than creating duplicate detail architecture. The service scopes the billing entry by the explicit business and serializes stored operational/order-item snapshots and immutable Phase 3 commercial snapshots.
- **Privacy**: Only reconciliation-safe customer fields are returned: name, phone and email. Secrets, credentials, tokens and unrelated metadata remain excluded.
- **Historical truth**: Order totals, item prices, variants, add-ons, deals and delivery/table context come from stored order/order-item data or the persisted commercial entry snapshot. Current menu/catalog data is never queried for historical reconstruction, and the frontend does not recalculate fees.
- **Pricing metadata**: Pricing-version reads expose persisted `created_at` alongside the existing safe `created_by` reference. Pricing versions remain immutable/versioned.
- **Validation**: SuperAdmin detail/cross-business/pricing metadata tests pass; frontend focused and full suites/build pass. Live browser acceptance remains pending due unavailable authenticated browser state.

### ADR-058: Billing Refactor — Final UI Acceptance Gate
- **Status**: `READY_FOR_HUMAN_BROWSER_ACCEPTANCE`
- **Valid-From**: 2026-09-30
- **Scope**: Final local verification only; no new features, backend commercial changes, migrations, commit, push, deployment, AWS, staging, production, or developer DB mutation.
- **Information architecture verified in source**: Business 360 Commercial Billing exposes Overview, Pricing, Orders, Statements, Accounting, and Audit. Restaurant Billing & Usage remains read-only. SuperAdmin global Commercial Billing remains separate from AI & Platform Costs.
- **Validation**: Focused billing surface tests passed `2 files / 7 tests`; full dashboard Vitest passed `36 files / 238 tests`; dashboard production build passed; `git diff --check` passed.
- **Browser status**: Live authenticated tab, browser console, network, and responsive click-through were not available in this environment and remain unverified.
- **API contract blocker**: SuperAdmin order listing does not provide operational customer/order/item snapshots and has no order-detail route; pricing reads omit `created_at`. UI uses truthful unavailable placeholders and does not fabricate values.
- **Next**: Human browser acceptance in a running authenticated local environment, then final local commit decision if the API-detail limitation is accepted or separately resolved.

### ADR-001: Backend Framework Selection
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-12
- **Valid-To**: Indefinite
- **Decision**: OrderPilot v2 backend is built using **Laravel** (PHP 8.2+), serving as the single source of truth for business logic, order calculation, database state, and RBAC authentication.
- **Context**: Replaces direct database access from chatbots or frontend mocks.

---

### ADR-002: WhatsApp Transport Adapter (Baileys)
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-12
- **Valid-To**: Indefinite (replaceable by `MetaCloudGateway`)
- **Decision**: Baileys Node.js library acts as an isolated WebSocket transport gateway.
- **Constraint**: Gateway contains ZERO business logic or AI logic. It receives messages, emits webhooks to Laravel backend, and dispatches outbound messages from Laravel Redis queue.

---

### ADR-003: n8n AI Chatbot Orchestration
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-12
- **Valid-To**: Indefinite (replaceable by `NativeChatbotEngine`)
- **Decision**: n8n orchestrates RAG lookups (via pgvector) and conversational tools.
- **Constraint**: n8n invokes backend via structured REST API (`/api/v1/ai/tools/*`). n8n NEVER connects directly to PostgreSQL or mutates order state without backend authorization.

---

### ADR-004: Anti-Loop Memory Protocol
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-12
- **Valid-To**: Indefinite
- **Decision**: All coding agents must check `MEMORY/DEBUG_LOG.md` and `MEMORY/INDEX.md` before attempting non-trivial fixes. Maximum 2 failure retries allowed before silent log extraction & user reporting.

---

### ADR-005: Unified Design System & Typography Tokens
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-17
- **Valid-To**: Indefinite
- **Decision**: Settings page layout & token language is the authoritative design-system reference for all authenticated workspace pages across all verticals (Restaurant, Salon, Clinic, Ecommerce, Agency, Other, SuperAdmin), modals, and detail drawers.
- **Rules**:
  - Accent Color: Strictly `#16A34A` (primary green), `hover:bg-[#15803D]`, `bg-emerald-50`, `border-emerald-200/60-80`.
  - Page Headers: `text-2xl sm:text-3xl font-bold tracking-tight text-slate-900`, Subtitle: `text-sm text-slate-500 mt-1`.
  - Content Containers & Cards: `rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)]`.
  - Buttons: `rounded-xl text-sm font-semibold`, primary `#16A34A`, outline `border-slate-200 text-slate-700 hover:bg-slate-50`.
  - Inputs & Search: `h-11 rounded-xl border border-slate-200 text-slate-900 focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs`.
  - Labels: `text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5`.
  - Table Headers: `bg-slate-50/70 border-b border-slate-200/80 text-[11px] font-bold uppercase tracking-wider text-slate-400`.
  - Segmented Tabs: `bg-slate-100/90 p-1 rounded-xl` with white active pill.
  - Multi-Vertical Coverage: Applied uniformly to all 6 business verticals + SuperAdmin suite + all modals/drawers.
  - Orders Kanban: Tall `rounded-2xl border border-slate-200/80 bg-slate-50/70` columns with airy spacing, status dots, count badges, `rounded-2xl` white order cards with emerald `#16A34A` Order ID, soft gray item summary box, clean payment chips, and dashed centered empty state.

---

### ADR-006: Canonical Business Operating Hours Single Source of Truth
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-18
- **Valid-To**: Indefinite
- **Decision**: The `business_hours` database table is the single canonical source of truth for business operating hours and open/closed evaluation. Old metadata fields (`opening_time`, `closing_time`) are backward-compatibility fallback only when NO usable `business_hours` schedule exists and must never outrank `business_hours`.
- **Rules**:
  - `BusinessOperatingHoursService` is the unified resolver used across `NativeChatbotEngine` and `BusinessInfoTool` (timezone-aware, closed-day handling, overnight schedule support).
  - Settings / Business Profile (`/settings?tab=profile`) is the ONLY editor where operating hours are configured and mutated.
  - Knowledge → Business Ground Truth is a READ-ONLY mirror of operating hours with a direct pencil navigation link to Settings.
  - LLM Grounding: Structured `Business_Info` operating hours are authoritative; unstructured RAG, website knowledge, or FAQs must NEVER override structured operating hours.

---

### ADR-007: External API Error & Log Sanitization Boundary
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-18
- **Valid-To**: Indefinite
- **Decision**: All external API exceptions, raw HTTP errors, and diagnostic messages must pass through `SensitiveDataRedactor` before being persisted in the database (`ai_runs.error_message`, `Message.metadata.raw_error`), dispatched as System Alerts, or logged in application log files.
- **Rules**:
  - Central Sanitizer: `SensitiveDataRedactor` redacts query parameters (`key`, `api_key`, `token`, `access_token`, `auth`, `authorization`, `secret`, `password`), Authorization headers (`Bearer <token>`, `Basic <token>`), Google API keys (`AIza...`), and credential fields.
  - Secret Isolation: Secrets and raw API keys must NEVER be persisted or exposed in customer/store-owner interfaces.
  - Customer Fallbacks: Customer-facing fallback messages remain clean, neutral, and generic without exposing raw technical exception strings or provider URLs.

---

### ADR-008: Canonical Domain Architecture & Single Source of Truth
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-18
- **Valid-To**: Indefinite
- **Decision**: All application surfaces (Frontend, WhatsApp AI, Storefront, SuperAdmin) must read from canonical domain services and never compute local business logic, invent mock identity, or bypass backend pricing.
- **Canonical Services**:
  - `BusinessProfileService`: Canonical business identity, location, contacts, and metadata resolver.
  - `BusinessPaymentMethodService`: Canonical payment configuration resolver and order validation.
  - `BusinessOperatingHoursService`: Sole operating-hours evaluator with absolute interval semantics for overnight schedules.
  - `RestaurantOrderService`: Canonical pricing engine, minimum order enforcer, atomic order number generator, and manual order consolidator.
  - `RestaurantCartService`: Atomic single active cart with DB locking, addon merge/replace/remove semantics, and ambiguous parent protection.
  - `EffectiveCapabilitiesResolver`: Deterministic capability and tool access filter based on vertical, subscription entitlement, and admin overrides.
  - `ConversationStateSnapshotService`: Authoritative real-time database state snapshot injected before every LLM turn.

---

### ADR-009: Zero Fabricated Data Rule & Absolute Empty State Contracts
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-18
- **Valid-To**: Indefinite
- **Decision**: The runtime must NEVER invent fake business names, addresses, emails, phones, ratings, operating hours, delivery fees, bank accounts, or synthetic analytics.
- **Rule**: If data is missing or unconfigured, APIs return `null`, `[]`, or `not_configured`, and frontend renders dedicated empty states. API failures must surface genuine errors rather than returning fallback mock fixtures.

---

### ADR-010: Customer Delivery Address Model Invariant
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-18
- **Valid-To**: Indefinite
- **Decision**: Customer delivery address and area are stored in dedicated schema columns (`delivery_address`, `delivery_area`). Customer `notes` is reserved strictly for operator notes. Address candidates are only accepted during explicit conversational address states and never inferred via keyword/city regex matches.

---

### ADR-011: Generational Knowledge Indexing & Embedding Space Isolation
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-18
- **Valid-To**: Indefinite
- **Decision**: Knowledge indexing uses atomic generation IDs (`current_generation_id`). Search queries only active, ready generations. Vectors store provider and model metadata (`embedding_provider`, `embedding_model`); vectors from disparate embedding spaces are never compared via cosine similarity.

---

### ADR-012: Zero-Fabrication Hardening, Canonical Delivery Contract & Security Invariants
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-18
- **Valid-To**: Indefinite
- **Decision**: Strict hardening across all 21 verified architectural invariants (`P0-1` through `P1-21`):
  1. **Canonical Delivery Quote**: `DeliveryZoneService` produces structured quote `{ status: not_configured|configured|free|zone_match|no_zone_match, fee: ?float, min_order: ?float, matched_zone_id: ?string }`. Unconfigured delivery has `fee = null`, never numeric 0 or fake "Free Delivery".
  2. **Zone Minimum Order**: `RestaurantOrderService` strictly enforces zone-specific `min_order` throwing `ZONE_MINIMUM_ORDER_NOT_MET`.
  3. **Order Calculation Integrity**: `createManualOrder` server-resolves delivery fees from canonical service and ignores client-supplied `delivery_fee` and unprivileged `discount`.
  4. **Operating Hours Security**: `override_operating_hours` is strictly privileged for authenticated operators; AI tools and callers can NEVER override operating hours.
  5. **Address Isolation**: Customer `notes` is byte-for-byte immutable during cart/order address updates; writes route exclusively to `delivery_address` and `delivery_area`.
  6. **Generational Staging & Ingestion Isolation**: `NativeKnowledgeIndexer` atomically persists `pending_generation_id` during staging, keeping Generation A active. New chunks persist generator-stamped `embedding_provider` and `embedding_model` via `generateEmbeddingResult()`. Previous generation chunks are retired only after new generation completes. Cross-space vector cosine comparisons are completely prohibited.
  7. **SSRF Protection**: `SafeExternalUrlValidator` validates all outbound HTTP requests, blocking localhost, RFC1918 private IPs, loopback, cloud metadata (`169.254.169.254`), with strict redirect and size bounds.
  8. **Predictable Secrets Purged**: Deleted all shared default fallback secrets. System fails closed on missing integration credentials.
  9. **Cross-Vertical Tool Access**: n8n and Native AI share the authoritative tool allowlist via `AiProfileResolver ∩ EffectiveCapabilitiesResolver`. Internal endpoints defensively reject cross-vertical tool executions (HTTP 403).
  10. **Stable Create_Order Idempotency**: Idempotency key derived from `(business_id, conversation_id, incoming_message_id)` and checked before active cart verification, ensuring deterministic retry responses without duplicate order creation.
  11. **Multi-Vertical Production Integrity**: Agency, Clinic, and Other production APIs have zero mock stores, zero synthetic IDs (`Date.now()`), and return explicit unavailable/empty states when backend is unconfigured.
  12. **SuperAdmin & Storefront Truth**: SuperAdmin renders null/empty states for unconfigured tenants without fallback to 'Pro', Pakistan, or fake users. Storefront uses canonical `min_order_amount`, pricing service, and `imageUrl: null`.

---

### ADR-013: Residual Production Hardening (Inbox Mutation Truth, Canonical Delivery Fee, Manual Authorization, RAG Cleanup, Meta Webhook Security)
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-18
- **Valid-To**: Indefinite
- **Decision**: Strict hardening across five verified residual areas:
  1. **Inbox Mutation Truth**: `frontend/src/api/conversations.api.ts` completely purged of local mock catch fallbacks (`sendMessage`, `takeover`, `returnToAi`, `pauseAi`, `resumeAi`, `markAsRead`). On backend failure, mutations reject, preserving committed state without fabricating messages or handling modes. UI presents actionable toast notifications.
  2. **Canonical Delivery Fee Semantics**: `App\Services\DeliveryZoneService` is the single canonical resolver (`null` = unconfigured, `0` = free, `>0` = paid). `RestaurantCartService` delegates strictly to `DeliveryZoneService`. `QuickOrderModal` displays "Delivery fee not configured" and prevents submission when fee is null. `RestaurantOrderService` rejects delivery orders when delivery is unconfigured (`DELIVERY_NOT_CONFIGURED`).
  3. **Real Server-Side Authorization for Manual Overrides**: Privileges (`override_operating_hours`, `apply_manual_discount`) are derived server-side in `OrderAuthorizationContext::forUser(User, Business)`. Client-supplied `operator_id` and `actor_id` are never trusted. AI tools cannot override hours or apply discounts. Full audit log persisted in order notes.
  4. **RAG Forward Migration & Generation Cleanup**: Forward idempotent migration `2026_09_19_030000_ensure_pending_generation_id_on_knowledge_sources_table.php` guarantees `pending_generation_id` column on existing databases. Indexing success callback atomically updates `status = ready`, `current_generation_id = generationId`, and `pending_generation_id = null`. Failed generations preserve previous generation and clear pending generation deterministically.
  5. **Meta Webhook Security**: Hardcoded verify token fallback removed. `META_WEBHOOK_VERIFY_TOKEN` is mandatory (fails closed if missing). POST payloads are cryptographically authenticated via `X-Hub-Signature-256` HMAC-SHA256 over raw request body using `META_APP_SECRET` and `hash_equals`. Full request payloads and secrets are never logged.

---

### ADR-014: Customer Choice Grounding, Greeting State, and Hard Capability Enforcement
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-19
- **Valid-To**: Indefinite
- **Decision**: Server-side anti-hallucination and capability gating across NativeChatbotEngine using the configured Gemini model:
  1. **Customer Choice Grounding**: `CustomerChoiceGrounder` verifies whether customer input or active conversation state contains grounded evidence for variant choices, add-ons, fulfillment mode (delivery vs pickup), and payment methods. AI model arguments are never accepted as proof of customer choice.
  2. **Pending Clarification Lifecycle & TTL**: When an item has multiple selectable variants and no grounded choice exists, cart mutation is halted, requested quantity and available variant options are preserved in `conversation.metadata.pending_clarification`, and `VARIANT_SELECTION_REQUIRED` is returned with exact backend prices. Clarification has a deterministic 15-minute TTL, is invalidated upon human takeover or catalog item/variant unavailability/deletion, and is cleared upon successful cart mutation or order creation.
  3. **No Implicit Default Variant**: Implicit variant selection (`first()`, `variants[0]`) is prohibited in transactional paths. Single-variant items without explicit customer selection are added with base item pricing without forced price override.
  4. **Add-on & Payment Grounding**: Add-ons not explicitly requested in customer text are filtered out. When multiple payment methods are enabled, AI cannot silently choose COD or any method; customer choice is strictly enforced.
  5. **Fulfillment Mode Grounding (Delivery vs Pickup)**: When both delivery and pickup are supported, AI cannot unilaterally pick delivery. Server-side validation halts order creation with `FULFILLMENT_SELECTION_REQUIRED` until customer explicitly selects delivery or pickup, or an authoritative choice exists. Pickup orders bypass address requirements and apply 0.00 delivery fee.
  6. **Conversation-Lifecycle Greeting State (`greeted_at`)**: `already_greeted` is tracked via server-derived `greeted_at` timestamp in `conversation.metadata`. The first genuine AI turn records the timestamp; subsequent conversational acknowledgments in the active dialogue do not repeat full welcome or introductory banners. Ordinary system, operator, or order update messages do not falsely mark greeting complete.
  7. **Hard Capability Filtering & Complete Mutation Tool Mapping**: `EffectiveCapabilitiesResolver` maintains canonical `CAPABILITY_TOOL_MAPPING` governing all mutating tools (`Add_To_Cart`, `Add_Deal_To_Cart`, `Update_Quantity`, `Update_Cart_Addons`, `Remove_From_Cart`, `Create_Order`). Disabled capabilities physically strip tool declarations from Gemini function schemas. Every write tool defensively halts direct execution if its governing capability is disabled (`ORDER_PLACEMENT_DISABLED`).
  8. **Multi-Purpose AI Prompt Architecture & Authority Hierarchy**:
     - `NativeChatbotEngine` & `SystemPromptComposer`: Universal, vertical-neutral, and tenant-neutral orchestration and safety. Universal core prompt contains zero hardcoded vertical phrases ("tikka pizza", "Small, Medium, Large", "extra cheese", "taking orders", "Batao kya mangwana hai"). Universal personas define TONE only.
     - `AiProfileResolver` / `AiProfile`: Owns vertical/domain operational workflow rules (e.g. `RestaurantAiProfile` owns menu, deals, sizes/variants, add-ons, cart, delivery/pickup, payment flow).
     - `Custom AI Instructions` (`ai_instructions`): Business-specific conversational behavior (brand voice, greeting style, preferred addressing such as 'bhai' vs 'sir', conversational etiquette).
     - `Structured backend/tools/DB`: Factual and transactional truth (prices, availability, operating hours, delivery fees, order totals).
      - `RAG / Knowledge Base`: Long-form informational business knowledge retrieved when relevant.
      - `Conversation State`: Current customer interaction snapshot.
      - **Non-Negotiable Invariant**: Business Custom AI Instructions never override canonical backend truth, security, capabilities, or server-side transactional validation. Unsafe 'HIGHEST PRIORITY OVERRIDE' language purged.
      - **Authority Hierarchy**:
        `SYSTEM SAFETY / TENANT BOUNDARY > CANONICAL STRUCTURED BACKEND + TOOL STATE > SERVER-SIDE DOMAIN / CAPABILITY VALIDATION > VERTICAL PROFILE > BUSINESS CUSTOM AI INSTRUCTIONS > STYLE / LENGTH / LANGUAGE PREFERENCES > RAG / CONVERSATION WORDING`.

---

### ADR-015: Restaurant Transaction Truth Pass (Variant Distribution, Add-on Routing, Order Detail Grounding, Zone Persistence, and Residual Integrity Closure)
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-19
- **Valid-To**: Indefinite
- **Decision**: Comprehensive transactional truth, server-side conservation, and diagnostic safety across restaurant domain operations:
  1. **Purged Inventory Examples in Prompts & Tool Schemas**: Completely purged all concrete inventory names (`extra cheese`, `cold drinks`, `dips`, `sauces`, `fries`, `raita`, `dessert`, `Special Zinger`, `Chicken Malai Boti`, `Naan`, `Dip Sauce`, `Single/Double`) from `RestaurantAiProfile` and tool schemas (`AddToCartTool`, `UpdateCartAddonsTool`, `SearchCatalogTool`, `BrowseCatalogTool`, `AddDealToCartTool`). Replaced with neutral placeholders (`<menu item>`, `<variant>`, `<configured add-on>`, `<available deal>`) and mandatory directive: "Use only canonical name/ID returned by Search_Catalog/Get_Cart." Add-on upsells are strictly restricted to canonical `available_add_ons` queried dynamically from DB.
  2. **Multi-Variant Quantity Distribution Allocation**: `CustomerChoiceGrounder::resolveVariantDistribution` extracts compound variant requests (e.g. `"1 l or 1 j"`, `"1 large aur 1 jumbo"`). Resolves safe, unambiguous single-character aliases (`s`, `m`, `l`, `j`) only when strictly unique among configured sibling variants. Validates `sum(allocations) == requested_quantity`.
  3. **Target Ambiguity Bypass Prevention & Schema Target**: In `RestaurantCartService::updateItemAddOns`, a target hint is authoritative only if it matches EXACTLY ONE compatible cart row. Broad targets matching multiple lines (e.g. parent `menu_item_id` or item name) halt with `AMBIGUOUS_ADDON_TARGET` with 0 mutations. `UpdateCartAddonsTool` schema exposes `target_cart_item_id` and `target` per add-on.
  4. **Authoritative Add-On Requested Quantity & Normalized Pending Structure (Pass 1.2)**: In `AddToCartTool`, pending add-on allocation replaces legacy `count($resolvedAddOnIds)` (which erroneously counted types rather than units) with a normalized authoritative `requested_add_ons` structure tracking `id`, `name`, `requested_quantity`, and `allocated_quantity`. For structured `add_ons`, explicit grounded quantities are used. For legacy `add_on_ids`, requested quantity is derived deterministically from grounded customer text; if indeterminate, clarification is required (`ADDON_QUANTITY_REQUIRED`) rather than silently collapsing to 1.
  5. **Server-Side Allocation Conservation (Pass 1.2)**: In `UpdateCartAddonsTool`, before applying mutations to cart lines, the server enforces strict allocation conservation: `sum(target allocations) == requested_quantity`. If allocations exceed or fail to match requested quantity (e.g. 2 requested, tool allocates 2+2=4), execution halts with `ADDON_ALLOCATION_QUANTITY_MISMATCH`, zero cart mutations occur, and pending clarification remains active.
  6. **Multi-Addon Independent Pending State & Safe Precedence (Pass 1.2)**: Every unresolved add-on is preserved independently in `requested_add_ons`. Allocating one add-on (e.g. Dip Sauce) retains unresolved sibling add-ons (e.g. Raita); pending clarification is cleared only when ALL requested add-ons are fully allocated. Pending name matching employs strict null guards and explicit Boolean grouping: `$pendingAddonName !== null && $rawName !== '' && (mb_stripos(...) !== false || mb_stripos(...) !== false)`.
  7. **Deterministic Cart Line Merge**: `RestaurantCartService::addItem` merges existing lines only when complete configuration (menu_item_id, variant_id, normalized add-on IDs, normalized add-on quantities, and special instructions) is equivalent. On merge, recalculates add-on quantities and line totals from the merged canonical snapshot.
  8. **Exact Order Detail Grounding & Zero-Fabrication**: `GetCurrentOrderTool` eager-loads `restaurant_order_items` and exposes canonical item snapshots. Missing `fulfillment_type` remains `null` without synthesizing fake delivery.
  9. **Active Cart vs Latest Placed Order Context**: `ConversationStateSnapshotService` strictly isolates `active_cart` and `latest_placed_order`, removing the ambiguous historical `current_order` alias. Unconfigured delivery fee is exposed as `null` (never fake `0.0`).
  10. **Factual Order Cancellation**: AI factually states that automated cancellation is unsupported and requires contacting restaurant staff. Never invents impossibility statements when dashboard/operator cancellation is possible.
  11. **Canonical Delivery Zone Persistence & Address Precedence**: `RestaurantOrderService::createFromCart` and `createManualOrder` prioritize actual fresh delivery address (`deliveryAddress ?: deliveryArea`) over stale saved area, and persist `DeliveryZoneService`'s `matched_zone_name` directly into `restaurant_orders.area` and `customers.delivery_area`.
  12. **Diagnostic Command Safety (TestAiCommand Invariant - Pass 1.2)**: In `TestAiCommand`, isolated diagnostic runs (`!$isPersist`) track message ownership explicitly (`$diagnosticMessageCreated`). Real customer inbound messages are NEVER deleted or mutated; isolated runs create dedicated diagnostic copies and delete only rows created within that diagnostic command invocation.
  13. **Customer-Grounded Numeric Arguments (Pass 1.3 Core Invariant)**: LLM numeric arguments are untrusted intent. No transactional mutation may use a quantity supplied by Gemini unless grounded in (A) current raw customer message, (B) authoritative active pending clarification created from grounded customer input, or (C) explicitly trusted programmatic/operator context (`CUSTOMER-GROUNDED QUANTITY → SERVER VALIDATION → MUTATION`, never `GEMINI QUANTITY → MUTATION`). Server-side conservation operates on customer-grounded requested quantities, not raw LLM quantities. Applied across `AddToCartTool` (items and add-ons), `UpdateQuantityTool`, `AddDealToCartTool`, and `UpdateCartAddonsTool`. Default 1 is permitted only for a new add where singular intent is unambiguous; never accept Gemini quantity > 1 without evidence.
  14. **Strict Add-on Mutation Identity (Pass 1.3)**: Final add-on mutation matching permits only canonical add-on UUID or exact normalized canonical name. Broad/fuzzy matching is used only for discovery/search; if a fuzzy match is ambiguous across multiple add-ons, execution halts with `ADDON_IDENTITY_AMBIGUOUS` with zero mutation.
  15. **True TestAi Diagnostic Domain Isolation (Pass 1.3)**: Isolated diagnostics are domain-read-only; AI audit may persist. When `diagnostic_read_only = true` (`!$isPersist`), all mutating tools (`Add_To_Cart`, `Add_Deal_To_Cart`, `Update_Quantity`, `Update_Cart_Addons`, `Remove_From_Cart`, `Create_Order`) are stripped from runtime declarations and defensively reject execution (`MUTATION_DISABLED_IN_DIAGNOSTIC_MODE`). Greeting timestamps (`greeted_at`) are not recorded, pending clarification is not altered, customer/cart/order data remains byte-for-byte untouched, and outbound WhatsApp sends are strictly suppressed. `AiRun` and `AiToolCall` diagnostic audit records remain for inspection.
  16. **Customer-Choice Identity Grounding (Pass 1.4 Core Invariant)**: A valid canonical entity identity supplied by an LLM is not evidence of customer selection. Transactional identity, option, and quantity must be grounded server-side against explicit customer text or authoritative active pending state. If customer intent is generic or ambiguous across multiple items (e.g. "pizza" when multiple pizzas exist), cart mutation halts with `ITEM_SELECTION_REQUIRED`, stores pending clarification with the grounded quantity, and performs zero mutations.
  17. **Unique Sibling Token Discrimination (Pass 1.4)**: Shared category tokens ("pizza", "burger", "deal", "dip", "sauce", "mayo") cannot serve as distinguishing identifiers or quantity anchors for a specific item, deal, or add-on. Entity resolution and quantity extraction extract unique non-shared tokens against configured siblings (`getUniqueTokensForEntity`). Ambiguous add-ons (e.g. "mayo dip" when "Garlic Mayo Dip" and "Spicy Mayo Dip" exist) halt with `ADDON_IDENTITY_AMBIGUOUS` with zero mutations.
  18. **Deal Identity & Deal Option Grounding (Pass 1.4)**: Deals are grounded against customer text using canonical deal names (never raw UUIDs). When a deal contains bundled items with configurable variants/options, AI cannot hallucinate option selections. Ungrounded options halt execution with `DEAL_OPTION_SELECTION_REQUIRED`, preserving the deal, quantity, and specific item in `pending_clarification`. Subsequent customer responses resolve the pending option.
  19. **Authoritative Pending Quantity Precedence & Retention (Pass 1.4)**: Quantity resolution strictly enforces authority precedence: `current explicit customer correction > active grounded pending quantity > safe singular default`. When a customer provides a follow-up option without repeating quantity (e.g. Turn 1: 3 pizzas -> Turn 2: "medium"), the active pending quantity (3) is retained. When a customer provides an explicit quantity correction (e.g. "medium 2 krdo"), the current explicit customer quantity (2) overrides the pending quantity.
  20. **Side-Effect-Free Diagnostic Peeking (`peekPendingClarification`) (Pass 1.4)**: Diagnostic snapshot construction (`diagnostic_read_only = true`) uses pure non-mutating inspection (`peekPendingClarification`). It evaluates and returns clarification validity without writing to the database, clearing expired state, or mutating metadata. Lifecycle cleanup of expired clarifications occurs strictly on live customer turns.
  21. **ChatbotEngine Contract Alignment (Pass 1.4)**: `ChatbotEngine::respond` accepts `array $options = []` across interface definitions and all test doubles, cleanly propagating diagnostic and execution flags through the orchestration pipeline without signature mismatch.
22. **Model-Candidate Decoupling & Independent Entity Resolution (Pass 1.5 Core Invariant)**: LLM tool arguments (`item_id`, `deal_id`, `variant_id`, `add_on_id`, `selection`, `quantity`) are strictly hints, never customer evidence. The server independently resolves the actual entity against the tenant's catalog and configured aliases (`MenuItem::$aliases`, `MenuDeal::$ai_aliases`) from customer text. If customer text is ambiguous across multiple entities (e.g. "large pizza" when two pizzas exist), execution halts with `ITEM_SELECTION_REQUIRED` or `DEAL_SELECTION_REQUIRED` with 0 mutations, regardless of candidate ID. Candidate IDs are used solely to verify variants/addons when customer text references descriptors without repeating item names.
23. **Generic Vocabulary-Independent Quantity Grounding (Pass 1.5)**: `extractGenericRequestQuantityFromText` operates purely on numeric grammar and anchor tokens across any catalog vocabulary (wraps, platters, bowls, drinks, biryani, deals, etc.), strictly decoupling quantity extraction from hardcoded product category names.
24. **Multi-Turn Bundled Deal Option Selection State (Pass 1.5)**: Deals with multiple configurable bundled items maintain cumulative selection state in `pending_clarification` (`resolved_selections`, `pending_menu_item_id`, `remaining_menu_item_ids`). Resolves one item per conversational turn, preventing option collision or loss across multi-turn interactions.
25. **Strict Transaction Completeness & Add-on Grounding (Pass 1.5)**: When a customer explicitly requests an add-on, the server validates customer text against configured catalog add-ons. If customer text requests an unconfigured add-on, execution halts with `ADDON_SELECTION_MISMATCH` with 0 mutations, preventing silent drops or hallucinated upsells.
26. **Trusted Programmatic Context Gating (Pass 1.5)**: Mutating tools require customer text evidence. If `incoming_text` is missing in `AddToCartTool` or `AddDealToCartTool`, execution is rejected with `CUSTOMER_GROUNDING_CONTEXT_REQUIRED` unless `trusted_programmatic_context` is explicitly true.

---

### ADR-016: Native RAG & Knowledge Authority Hardening (Atomic Generation Lifecycle, Outer Failure Semantics, Error Sanitization, Strict Multi-Tenant SQL Isolation, and Structured Operational Truth Precedence)
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-20
- **Valid-To**: Indefinite
- **Decision**: End-to-end hardening of OrderPilot native RAG indexing, search isolation, error sanitization, generation lifecycle, and structured truth precedence:
  1. **NativeKnowledgeIndexer Remains Sole Indexer**: No n8n, no callback-based indexing, no shadow alternative indexer. Knowledge pipeline is strictly: `KnowledgeSource -> NativeKnowledgeIndexer -> generation -> chunks -> embeddings -> current_generation_id -> SearchKnowledgeTool -> NativeChatbotEngine`.
  2. **Atomic Generation Switching & Zero Down-Time**: While Generation N+1 is being chunked and embedded in the background, Generation N remains active and fully searchable (`pending_generation_id` tracks in-flight generation). Activation occurs atomically inside a database transaction: `current_generation_id` updates to N+1, `pending_generation_id` is set to null, and obsolete generation chunks (`where('generation_id', '!=', N+1)`) are purged. If N+1 fails, partial chunks are cleaned and Generation N remains active and searchable.
  3. **Outer Job Failure Semantics**: In `IndexKnowledgeSource`, unexpected outer exceptions inspect `$source->current_generation_id`. If a valid generation exists, `status` remains `'ready'`, partial pending chunks are deleted, `pending_generation_id` is cleared, and a redacted failure message is stored in `config['last_error']`. If no active generation exists, `status` becomes `'failed'`.
  4. **Boundary Redaction of Indexing Secrets**: `SensitiveDataRedactor` redacts Gemini API keys (`\bAIza[0-9A-Za-z-_]{35}\b`), DB connection strings (`postgres://`, `mysql://`), signed URL query parameters (`Signature=`, `X-Amz-Signature=`, `X-Goog-Signature=`, `sig=`), bearer tokens, and credentials before logging or writing to `knowledge_sources.config['last_error']`.
  5. **Strict Multi-Tenant Database-Level Isolation**: `VectorSearchService` enforces tenant isolation directly via SQL join: `INNER JOIN knowledge_sources ON knowledge_chunks.source_id = knowledge_sources.id WHERE knowledge_chunks.business_id = :tenant AND knowledge_sources.business_id = :tenant AND knowledge_sources.status = 'ready' AND knowledge_sources.current_generation_id IS NOT NULL AND knowledge_chunks.generation_id = knowledge_sources.current_generation_id`. Adversarial generation ID spoofing on another business's source returns zero results.
  6. **Structured Operational Truth Absolute Precedence**: RAG is informational knowledge, NEVER operational truth. `SearchKnowledgeTool` evaluates live structured business state (`BusinessPaymentMethodService`, `BusinessOperatingHoursService`, `MenuItem` catalog DB, `DeliveryZoneService`) during chunk retrieval:
     - Injects `precedence_directive` stating live structured backend configuration ALWAYS overrides contradictory statements in knowledge documents.
     - Detects conflicts between static RAG text and disabled payment methods, annotating chunks with `[CANONICAL PAYMENT OVERRIDE: '<method>' is currently DISABLED in store settings. You MUST state that <method> is NOT accepted]`.
     - Detects conflicts with operating hours, annotating chunks with `[CANONICAL OPERATING HOURS OVERRIDE: Current status is <status>. Today's Hours: <hours>. Live status overrides any document text.]`.
     - Detects static pricing references, annotating chunks with `[CANONICAL PRICING OVERRIDE: Product prices must come ONLY from live catalog tools. Never quote prices from knowledge documents.]`.
  7. **Website Ingestion Security & Content Quality**: `SafeExternalUrlValidator` enforces SSRF defense (blocking localhost, RFC1918, link-local, cloud metadata, non-HTTP/S, invalid DNS), captures HTTP status and `content_type` (rejecting non-text/HTML/JSON with `UNSUPPORTED_CONTENT_TYPE`). `NativeKnowledgeIndexer` strips markup and rejects soft-404, empty, or boilerplate pages under 30 characters with `BOILERPLATE_CONTENT` or `EMPTY_CONTENT`.
  8. **Document Ingestion Validation**: Document uploads validate MIME types (`pdf, txt, md, json, csv`). Scanned image-only PDFs without extractable text reject with `EMPTY_CONTENT` rather than creating empty ready sources.
  9. **Frontend Knowledge API Hardening**: `frontend/src/api/knowledge.api.ts` routes all requests (including FormData uploads) through the canonical `apiClient` with shared token (`orderpilot_token`) and tenant header (`orderpilot_business_id`), purging legacy un-namespaced `localStorage.getItem('token')`.
  10. **Safe Legacy Source Repair**: `RepairKnowledgeCommand` (`php artisan orderpilot:repair-knowledge {--dry-run} {--tenant=}`) provides dry-runnable, tenant-scoped migration of legacy completed/null-generation sources through the native indexer without manual SQL hacks.
  11. **SSRF DNS Rebinding Elimination via DNS Pinning**: `SafeExternalUrlValidator::validateAndResolve` resolves DNS hostnames once, strictly checks IP ranges, and injects `CURLOPT_RESOLVE => ["{$host}:{$port}:{$pinnedIp}"]` into the request cURL handle. This binds the socket directly to the validated IP, eliminating Time-of-Check to Time-of-Use (TOCTOU) DNS rebinding while preserving full TLS SNI certificate validation (`CURLOPT_SSL_VERIFYPEER => true`, `CURLOPT_SSL_VERIFYHOST => 2`). Redirects re-enter the validation and pinning pipeline independently.
  12. **Complete IP Range Coverage**: Validation blocks IPv4 `0.0.0.0/8`, `10.0.0.0/8`, `100.64.0.0/10` (CGNAT), `127.0.0.0/8`, `169.254.0.0/16`, `172.16.0.0/12`, `192.168.0.0/16`, `192.0.2.0/24`, `198.51.100.0/24`, `203.0.113.0/24`, `224.0.0.0/4` (Multicast), `240.0.0.0/4` (Reserved), and IPv6 `::1`, `::`, `fe80::/10`, `fc00::/7`, and IPv4-mapped IPv6 formats (`::ffff:...`).
  13. **Deterministic Operational Query Routing & Canonical Single-Ownership**: RAG is never used for operational questions ("price kya hai?", "COD available hai?", "bank transfer?", "delivery charges?", "aaj kab band hoga?"). The operational truth hierarchy routes enquiries to read-only structured tools: `SearchCatalogTool` for prices/availability, `BusinessInfoTool` for operating hours, payment methods, and area delivery fees. `BusinessInfoTool` accepts an optional `area` parameter and invokes canonical `DeliveryZoneService::quote($business, $area)` without creating fake draft carts.
  14. **Scanned PDF Error Semantics**: Document extraction maps empty text stream PDFs to `EMPTY_OR_SCANNED_PDF`, which `KnowledgeController` exposes as `SCANNED_PDF_UNSUPPORTED` with explicit message `"No extractable text was found. Scanned/image-only PDFs are not currently supported."`.
  15. **Repair Command Concurrency Safety**: `RepairKnowledgeCommand` checks `source->updated_at` before resetting stale `pending_generation_id` values, skipping any source modified in the last 10 minutes to protect active queue workers from being corrupted by manual repairs.

---

### ADR-017: Semantic Integration of Dev 2 SaaS Capabilities (Subscriptions, Trials, SuperAdmin, AWS) with Native Hardened AI & RAG Architecture
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-20
- **Valid-To**: Indefinite
- **Decision**: Full semantic merge and reconciliation between Dev 2's SaaS platform capabilities and the hardened native AI & RAG core:
  1. **Dev 2 SaaS Ownership Preserved**: Database subscription plans (`plans`, `subscriptions`), 3-day trial approval workflows (`RegistrationPendingException`, `RegistrationRejectedException`, `TrialExpiredException`), SuperAdmin 360 inspection and store management, soft-deleting business archives, and AWS production ECS/Docker infrastructure configs were integrated cleanly without regressions.
  2. **AI & RAG Architecture Preserved**: Native Gemini orchestration, `CustomerChoiceGrounder`, `SystemPromptComposer`, server-side transactional quantity and identity conservation, atomic RAG generation management, DNS-pinned SSRF protection, and structured operational truth precedence remain authoritative.
  3. **Verification**: 100% test pass rate across 343 backend tests (1799 assertions) and 18 frontend test suites (125 tests), with clean frontend production build.

---

### ADR-018: Conversation Session Expiry, Inactivity Timeout Boundary, and Server-Side Deterministic Reset Commands
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-21
- **Valid-To**: Indefinite
- **Decision**: Comprehensive conversation session boundary isolation and server-side reset command execution:
  1. **Canonical Server-Owned Session Markers**: Every conversation tracks its active AI session via `conversation.metadata['ai_session_started_at']` and `conversation.metadata['ai_context_reset_at']`.
  2. **Configurable Inactivity Timeout**: Idle timeout is configured canonically via `config('ai.conversation_idle_hours')` (defaulting to 24h via env `AI_CONVERSATION_IDLE_HOURS`). Evaluated strictly on customer activity (time delta between current inbound customer message and previous customer activity). Delayed outbound messages, system broadcasts, queue events, and status callbacks do not artificially keep a customer session alive.
  3. **History Window Bounding**: `NativeChatbotEngine` filters prompt history to messages created at or after `ai_session_started_at` (`where('created_at', '>=', $sessionStart)`), preventing stale dialogues from yesterday from leaking into fresh sessions.
  4. **Active Cart Abandonment Lifecycle**: On session rollover, stale unfinished carts are transitioned to canonical `status = 'abandoned'`. A fresh cart is initialized for the new session without merging stale items. Placed orders, confirmed orders, and payments awaiting receipt are never altered or deleted.
  5. **Ephemeral AI State Purging**: On session rollover or reset, ephemeral conversational state in `conversation.metadata` (`pending_clarification`, `greeted_at`, `fulfillment_type`, `delivery_address`) is cleared.
  6. **Historical Order Isolation**: `ConversationStateSnapshotService` exposes `latest_placed_order` only if created within the active session; unprompted fresh-session snapshots return `latest_placed_order = null` so past orders (e.g. OP-0050) are never hallucinated or modified as active orders. Order history remains permanently in the database for explicit status lookups and future "same as last order" queries.
  7. **Greeting State Resets**: Old greetings do not suppress greetings forever. `CustomerChoiceGrounder::isAlreadyGreeted()` checks whether `greeted_at` or outbound greeting messages occurred within the current active session.
  8. **Server-Side Deterministic Reset Commands**: Exact whole-message commands (`/reset`, `/reset-chat`, `/clear`, `reset`, `clear chat`, `start over`, `new order`, `fresh order`, and exact normalized `clear`) are intercepted server-side before Gemini. They execute session rollover, abandon stale carts, clear ephemeral state, and return a short deterministic acknowledgement (`"Done. Aap ka current order session clear ho gaya hai. Naya order start kar sakte hain."`). Substring queries (e.g. `"clear soup add krdo"`) are strictly ignored and continue normal AI execution.
  9. **Human Takeover Invariant**: If `conversation.handling_mode = 'human'`, reset commands execute session state cleanup but strictly preserve `handling_mode = 'human'`, never bypassing human takeover authority.
  10. **Zero Order Cancellation**: Reset commands and session rollovers never delete, cancel, or modify placed orders (`pending_confirmation`, `confirmed`, `completed`, etc.).
  11. **Idempotency & Concurrency**: Inbound session checks and reset handling execute inside database transactions with row-level locks (`Conversation::lockForUpdate()`), ensuring duplicate webhooks or concurrent retries do not spawn duplicate rollovers or conflicting session timestamps.
  12. **Diagnostic Read-Only Safety**: Diagnostic executions (`diagnostic_read_only = true`) never trigger session rollovers or write timestamps to conversation metadata.

---

### ADR-019: Customer Simulation Isolation & Impersonation Prevention on Real Conversations (OP-RST-006)
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-21
- **Valid-To**: Indefinite
- **Decision**: Customer simulation (`as_customer=true` or `sender='customer'`) is strictly restricted to canonically recognized test/sandbox conversations (`$conversation->isTest()`). Real customer conversations reject all customer impersonation attempts server-side.
- **Rules**:
  1. **Strict Server-Side Gating**: In `ConversationController::sendMessage`, if `$conversation->isTest()` is false, any request with `as_customer: true` or `sender: 'customer'` is rejected immediately with HTTP 403 `CUSTOMER_IMPERSONATION_PROHIBITED`.
  2. **Zero Mutation on Rejection**: Impersonation attempts create no messages in the database, dispatch no queue jobs (`ProcessConversationMessage` / `SendWhatsAppMessage`), and alter zero state (handling mode, AI status, pending clarification, active cart, and session markers remain byte-for-byte untouched).
  3. **Preserved Operator Outbound Messaging**: Legitimate staff operator replies to real conversations (`sender: 'operator'`) remain fully functional, persist as outbound operator messages, and dispatch outbound sending via the configured transport gateway.
  4. **Test Conversation Dual-Mode Support**: Test conversations default to customer simulation (`direction = inbound`, `sender_type = customer`), dispatching `ProcessConversationMessage` for end-to-end sandbox verification, while also permitting operator messages when `sender === 'operator'` without dispatching real external WhatsApp sends.
  5. **Domain Boundary Defense in Depth**: `ConversationService::simulateCustomerMessage()` verifies `$conversation->isTest()` and throws `\DomainException` if ever invoked on a real conversation, preventing any internal service, job, command, or future controller endpoint from forging customer messages.
  6. **Audit Traceability**: All simulated customer messages are permanently stamped in metadata with `simulated => true`, `is_test => true`, `transport => 'test'`, and `simulated_at => timestamp`.

---

### ADR-020: Restaurant Workspace Role-Based Access Control (OP-RST-007)
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-21
- **Valid-To**: Indefinite
- **Decision**: Server-enforced role-based access control across Restaurant workspaces sitting strictly on top of tenant isolation (`EnsureBusinessMember`). Replaces naive "is active member" check with canonical role-based permissions (`owner`, `manager`, `operator`).
- **Rules**:
  1. **Canonical Roles Preserved**: Canonical roles defined in `App\Enums\BusinessMemberRole` (`owner`, `manager`, `operator`, plus platform administrative equivalents). Case-insensitive role normalization handled in `BusinessMember::role()` attribute.
  2. **Owner Scope**: Full restaurant workspace authority. Only role allowed to mutate WhatsApp connections (`connect`, `qr`, `reconnect`, `disconnect`, `meta-connect`, `switch-baileys`), modify business legal identity (`name`, `currency`, `timezone`), modify sensitive payment/bank settings (`payment_methods`, `payment_settings`), or toggle the AI master switch (`ai_active`).
  3. **Manager Scope**: Operational management. Permitted to mutate catalog (categories, items, deals, flyers, add-ons), manage knowledge base (FAQs, document/website sources), manage table ordering settings, view operational analytics, and update operational store settings (`hours`, `delivery_fee`, `min_order`, `delivery_zones`, `phone`, `email`, `description`, `address`, `city`, `area`, `ai_reply_style`, `ai_instructions`). Explicitly denied owner-only actions with HTTP 403 `FORBIDDEN_ACTION`.
  4. **Operator Scope**: Frontline support and operations. Permitted to view and reply in conversations, take over / return to AI, view and create manual orders, progress order statuses, perform manual payment verification/rejection, view/create/update customers, view read-only menu/catalog, view read-only knowledge base, view read-only table settings, and view WhatsApp connection status. Explicitly denied settings mutation (`PATCH workspace` -> 403), WhatsApp mutations, catalog mutations, knowledge mutations, table setting updates, and analytics.
  5. **Centralized Architecture**:
     - `App\Domain\Restaurant\Services\RestaurantRbacService`: Canonical authority mapping role permissions and field-level update restrictions (`OWNER_ONLY_WORKSPACE_FIELDS`).
     - `App\Http\Middleware\EnsureBusinessRole` (aliased as `business.role`): Enforces route permissions cleanly without scattering `if ($role !== 'owner')` in controllers.
     - `WorkspaceController::update`: Uses `RestaurantRbacService::validateWorkspaceUpdateFields()` to reject unauthorized field mutations from non-owner roles with 403 `FORBIDDEN_ACTION`.
  6. **Immutability on Rejection**: All unauthorized mutation attempts halt before persistence with zero database changes.
  7. **Tenant Isolation & Inactivity Precedence**: `EnsureBusinessMember` executes first. Inactive memberships (`is_active = false`) and non-members receive 403 `FORBIDDEN_WORKSPACE` regardless of role claim.

---

### ADR-021: Deterministic Restaurant Payment Selection Boundary (OP-RST-008)
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-21
- **Valid-To**: Indefinite
- **Decision**: The restaurant checkout job accepts a payment-method selection only when `conversation.metadata.pending_clarification.type` is `payment_selection`, which `CreateOrderTool` records whenever a multi-method checkout lacks grounded customer evidence.
- **Rules**:
  1. `ProcessConversationMessage` derives `$trimmedContent` once from the current inbound `Message::content` and passes it to `PaymentMethodResolver`.
  2. Before creating an order, the job resolves the canonical enabled-method configuration through `BusinessPaymentMethodService`; unsupported, disabled, or unconfigured choices retain the active cart and payment-selection clarification and receive a deterministic available-method reply.
  3. A valid selection creates an order through `RestaurantOrderService` only, then clears the pending clarification. The existing stable cart/method idempotency key remains in force.
  4. Payment selection is never payment verification: COD remains `payment_status = pending`; configured manual methods remain `payment_status = awaiting_receipt` when receipts are required, with verification reserved for an authorized staff action.
  5. Valid deterministic selections return before `ChatbotEngine::respond`; payment-like messages outside the pending selection state continue through the normal AI pipeline and cannot create an order through this interceptor.

---

### ADR-022: Canonical Restaurant Order Lifecycle and Payment Verification Guard (OP-RST-009)
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-21
- **Valid-To**: Indefinite
- **Decision**: Restaurant order status mutations use `RestaurantOrderStateMachine` as the single lifecycle authority. The existing dashboard behavior permits forward-stage jumps while preventing backward movement and terminal resurrection.
- **Transition matrix**:
  - `pending` (legacy) -> `new`, `confirmed`, `preparing`, `ready`, `completed`, or `cancelled`.
  - `new` -> `confirmed`, `preparing`, `ready`, `completed`, or `cancelled`.
  - `confirmed` -> `preparing`, `ready`, `completed`, or `cancelled`.
  - `preparing` -> `ready`, `completed`, or `cancelled`.
  - `ready` -> `completed` or `cancelled`.
  - `completed` and `cancelled` are terminal; no later status is legal.
  - Same-status requests are idempotent no-ops and do not rewrite timestamps or notify customers.
- **Rules**:
  1. Invalid status transitions return `INVALID_ORDER_STATUS_TRANSITION` before persistence, metrics mutation, or notification dispatch.
  2. `completed_at` is set once when entering `completed`; rejected transitions cannot alter it.
  3. Manual payment verification remains separate from fulfillment status. Non-terminal orders may be verified; `pending`/`new` move to `confirmed`, while later active stages retain their current status.
  4. Verification and rejection are rejected for terminal `completed`/`cancelled` orders, preventing payment actions from resurrecting fulfillment or creating notifications.
  5. Already-paid and already-rejected payment actions remain deterministic no-ops/errors; no refund or automatic payment integration is introduced.

---

### ADR-023: Server-Authoritative Restaurant Table Ordering Settings (OP-RST-010)
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-21
- **Valid-To**: Indefinite
- **Decision**: Public restaurant table-order creation reads current `businesses.metadata['table_ordering']` settings on the server; client payloads cannot disable configured customer requirements or table-ordering availability.
- **Rules**:
  1. `SetTenantContext` is the canonical tenant source and mirrors the resolved business onto the request; `EnsureBusinessMember` and `EnsureBusinessRole` remain the authorization boundary for settings APIs.
  2. Defaults are `enabled=false`, `tables=[]`, `require_customer_name=false`, `require_customer_phone=false`, and `auto_confirm=true`.
  3. Required customer fields reject null, empty, and whitespace-only values before any customer/order/item transaction starts.
  4. A non-empty configured table list is the active table registry; HMAC tokens must match both the current business and requested table. Empty lists retain the existing free-form behavior.
  5. Settings booleans and table identifiers are validated before metadata mutation. Manual payment remains unchanged.

---

### ADR-024: Restaurant Order Number and Idempotency Concurrency Boundary (OP-RST-011)
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-21
- **Valid-To**: Indefinite
- **Decision**: Restaurant order creation allocates business-scoped order numbers from a persistent sequence while holding the business row lock; idempotency checks occur inside the same transaction before customer/order-item side effects.
- **Rules**:
  1. `restaurant_order_sequences.business_id` is the tenant-scoped sequence key and `next_number` is incremented transactionally; existing numeric orders seed the sequence during migration.
  2. Customer-facing order numbers remain `OP-####`; cancelled/deleted orders do not cause reuse after sequence initialization, and gaps are acceptable.
  3. QR/storefront, AI/cart, and manual order paths use `RestaurantOrderService::generateOrderNumber()` rather than `COUNT(*) + 1` or `MAX(...) + 1`.
  4. QR and manual idempotency checks run after the business lock and before customer/order/item creation. The existing unique `(business_id, idempotency_key)` constraint remains the database backstop.
  5. A same-tenant retry returns the original order without mutating it; reusing a key with different payload safely returns the original canonical order. A different tenant may reuse the same key.
  6. SQLite `:memory:` tests cover deterministic transaction and uniqueness behavior but cannot reproduce true multi-process row-lock contention; production PostgreSQL/MySQL locking is required for final concurrency certification.

---

### ADR-025: Versioned Restaurant QR Table Token Lifecycle (requested OP-RST-012)
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-21
- **Valid-To**: Indefinite
- **Decision**: QR/table tokens are long-lived, versioned HMAC credentials bound to business, table, and server-owned per-table token version. Rotation and table removal revoke old credentials without rotating `APP_KEY`.
- **Rules**:
  1. Token payload is `business_id|table_{number}|version_{n}` and comparison remains timing-safe through `hash_equals`.
  2. Version state is persistent in `businesses.metadata.table_ordering.token_versions`; no process-memory revocation is used.
  3. Owner and manager may rotate one configured table through the authenticated mutation route; operators remain forbidden.
  4. A non-empty configured table list rejects removed tables before order creation. Removal increments retained version state so later re-addition cannot revive a previous token.
  5. No automatic expiry is used for printed/laminated QR usability. Hard cutover rejects pre-versioned deterministic tokens; no indefinite legacy bypass exists.
  6. Rotation affects only future table authorization and never mutates historical orders. QR token reuse by multiple customers remains valid; order idempotency remains separate.

---

### ADR-026: Per-Order Public Tracking Authorization (requested OP-RST-013; master item OP-RST-021)
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-21
- **Valid-To**: Indefinite
- **Decision**: Public QR order status requires both the order identifier and a random 256-bit tracking credential issued at order creation. Only the SHA-256 verifier is stored on the order; the plaintext credential is returned once in the creation response.
- **Rules**:
  1. The status endpoint accepts `X-Order-Tracking-Token` (with a query-token compatibility fallback) and returns the same generic `NOT_FOUND` response for missing, invalid, legacy, or unknown credentials.
  2. Tracking credentials are order-specific and separate from table QR HMAC credentials, order idempotency keys, and lifecycle state; table-token rotation does not invalidate existing tracking links.
  3. The public tracking DTO excludes internal order IDs, payment method/configuration, customer contact data, notes, receipt paths, and internal metadata while retaining order number, fulfillment/table context, items, totals, and timestamps.
  4. Credentials do not expire automatically so customers can track completed/cancelled orders; legacy rows without a hash remain inaccessible rather than receiving predictable backfilled tokens.
  5. QR/storefront orders are the only public tracking channel because the existing public endpoint is QR-scoped; AI and dashboard orders remain on their existing private/customer-channel contracts.

---

### ADR-027: Restaurant AI Transaction Truth Boundaries
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-21
- **Valid-To**: Indefinite
- **Decision**: The LLM may interpret conversational wording, but transaction continuation, cart reads, mutation eligibility, catalog availability, and committed-mutation acknowledgements are server-owned.
- **Rules**:
  1. `RestaurantCartService::assertMutationAllowed()` is the shared gate for cart mutations; closed restaurants reject cart changes unless `accept_orders_when_closed` is explicitly enabled. Menu and read tools remain available.
  2. `Get_Cart` is read-only. `Set_Delivery_Address` owns address persistence and delivery recalculation, and requires customer-provided address context through the tool orchestration contract.
  3. Search/browse and variant grounding expose only active options; an explicit `is_available=false` variant is rejected again by canonical cart pricing. Legacy `NULL` availability remains compatible with existing data and is treated as available.
  4. Obvious cart-display requests and unambiguous pending variant replies are intercepted before Gemini and formatted from canonical cart/tool receipts.
  5. After a successful transactional tool call, `AgentRuntime` replaces model prose with a deterministic acknowledgement derived from the mutation result. No deferred-processing promise is introduced.
  6. Durable multi-item transaction plans, burst coalescing/stale-response suppression, and live-tenant provenance reporting remain follow-up audit work; existing per-conversation serialization and tool grounding remain active meanwhile.

---

### ADR-028: Local Grouped Commit and Sync Boundary
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-24
- **Valid-To**: Indefinite
- **Decision**: Local feature work must be represented by logical commits before syncing with `origin/main`; database dumps and export helpers remain untracked unless explicitly approved.
- **Rules**:
  1. Preserve a local backup pointer before grouping work.
  2. Fetch and rebase are local-only operations; no push or remote branch mutation is implied.
  3. Verify migrations, tests, routes, ancestry, and untracked sensitive artifacts after sync.
  4. Current validated state is `main` eight commits ahead of `origin/main`, with no rebase conflicts.

---

### ADR-029: Owner Usage & API Task 1 Frontend Boundary
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-24
- **Valid-To**: Until Task 2 approval
- **Decision**: Owner Settings receives a dedicated `Usage & API` tab implemented as a modular frontend-only preview. Existing `AI Preferences` remains behavior-focused and unchanged.
- **Rules**:
  1. The new tab is placed after `AI Preferences` and before `Account`.
  2. Provider mode, model selection, API-key visibility, chart metric, activity expansion, and connection testing are local UI state only.
  3. No API key is sent to `workspaceApi`; managed mode never renders an OrderPilot credential field.
  4. All usage, cost, billing, activity, and statement values are clearly mock/static and must be replaced by approved backend contracts in later phases.
  5. No backend, migrations, routes, models, billing calculations, persistence, or budget enforcement are part of Task 1.

---

### ADR-030: Super Admin AI & Usage Task 2 Frontend Boundary
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-24
- **Valid-To**: Until Task 3 approval
- **Decision**: Keep one `/admin/ai-usage` sidebar destination and organize Super Admin AI functionality through internal URL-backed sections: `Overview`, `Businesses`, `Models & Pricing`, and `Billing & Statements`.
- **Rules**:
  1. Do not add separate sidebar entries for models, billing, statements, or API management.
  2. Task 2 uses centralized static mock data and local UI state only; no backend query, pricing calculation, key storage, billing enforcement, or statement generation is introduced.
  3. Business usage actions use a local preview panel so mock IDs cannot create broken Business 360 routes.
  4. Business 360 keeps its existing `AI & Knowledge` tab and receives only a lightweight `AI Overview / Knowledge / Usage & API` local sub-navigation; the business-specific configuration screen remains Task 3.
  5. Provider cost, Managed API Service Fee, and billable total are display-only mock values and are not evidence of production pricing.

---

### ADR-031: Task 2.1 AI & Usage UI Polish Boundary
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-24
- **Valid-To**: Until Task 3 approval
- **Decision**: Polish Task 2 presentation semantics and density without changing its information architecture or frontend-only boundary.
- **Rules**:
  1. Business usage tables keep Provider, Model, Billing, usage, cost, budget, status, last-used, and visible Actions columns within a horizontally scrollable table wrapper.
  2. Billing tables distinguish token usage from monetary current cost; business/admin billing amounts use static PKR `Rs` values.
  3. Statement previews expose static Provider Cost, Managed API Service Fee, and Billable Total fields; Business API mock rows carry `Rs 0` service fees, with no calculation or collection logic.
  4. Models & Pricing provider rates remain explicitly USD and carry a future-integration pricing notice.
  5. No backend, API, database, route, sidebar, Task 1, or Task 3 scope changes are part of this polish pass.

---

### ADR-032: Business 360 Task 3 Usage & API Frontend Boundary
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-24
- **Valid-To**: Until backend foundation approval
- **Decision**: Implement business-specific Super Admin AI configuration inside the existing Business 360 `AI & Knowledge → Usage & API` nested tab as a modular, frontend-only control panel.
- **Rules**:
  1. Preserve the single Super Admin `AI & Usage` sidebar architecture and the existing Business 360 tabs.
  2. Reuse the approved Task 2 model catalog; no arbitrary model text input or duplicate model/pricing definitions.
  3. Managed mode never renders a managed credential field; Business API mode renders only a fake masked display constant and local action feedback.
  4. Provider mode, model, prepaid/postpaid billing, budget modal, spend limit, threshold toggles, limit action, and fee override are local state only.
  5. Business billing is displayed in PKR `Rs`; provider pricing remains a separate USD preview concept. No billing calculations, payment gateway, persistence, enforcement, API requests, or audit records are implemented.

---

### ADR-033: Task 3.1 Business AI Financial Terminology
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-24
- **Valid-To**: Until backend financial contracts supersede the mock data
- **Decision**: Business 360 AI financial UI uses one centralized mock financial object and distinguishes provider attribution from OrderPilot billable amounts.
- **Rules**:
  1. For Managed by OrderPilot: Provider Cost + Managed API Service Fee = Billable AI Total. Prepaid Consumed equals the Billable AI Total; Remaining Balance and Budget Used reflect the same static scenario.
  2. For Monthly Postpaid managed mode: Current Accrued Charges equals the Billable AI Total, and a finite Spend Limit has a distinct Remaining Spend Limit.
  3. For Business API: estimated provider usage is monitoring-only, Managed API Service Fee is `Rs 0`, and OrderPilot AI Charge is `Rs 0`; the business pays Google directly.
  4. Business API must not show a managed prepaid balance, OrderPilot Gemini budget progress, or a provider charge as an OrderPilot receivable.
  5. These are display semantics only: no calculation, collection, FX conversion, or persistence exists in the frontend.

---

### ADR-034: Task 4 AI Provider and Billing Data Foundation
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-24
- **Valid-To**: Until Task 5 metering foundation approval
- **Decision**: Additive backend schema/models establish business AI configuration, approved model catalog/pricing history, encrypted Business API credentials, business billing settings, manual budget entries, and a global managed-fee setting without provider-call metering or billing calculations.
- **Rules**:
  1. `businesses.ai_enabled` remains the sole existing enablement state; `ai_runs` remains the run aggregate and is not a financial ledger.
  2. `business_ai_settings` represents exactly one provider configuration per business with portable strings: `managed` or `business_api`.
  3. `business_ai_credentials` stores only business-owned credentials using Laravel's `encrypted` cast and hidden serialization; managed platform credentials remain environment/platform secrets and never create business rows.
  4. Business money uses integer minor units (`*_minor`); percentage overrides use `decimal(7,3)`; provider pricing versions use JSON decimal strings in USD.
  5. `system_settings` is reused for `ai.managed_service_fee_percent`; the value is configuration only and no fee/cost/balance calculation exists yet.
  6. Task 4 does not create `ai_provider_calls`, endpoints, runtime changes, token capture, budget enforcement, statements, or frontend dependencies.

---

### ADR-035: Task 5 Request-Level Gemini Provider Call Metering
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-24
- **Valid-To**: Until provider pricing/cost calculation is approved
- **Decision**: Record one additive `ai_provider_calls` ledger row for every outbound Gemini `generateContent` HTTP attempt, including failed retries and model fallbacks, while preserving the existing AI customer-response path.
- **Rules**:
  1. `ai_provider_calls` is attempt-level telemetry; `ai_runs` remains the logical agent-run aggregate. Each row records business, optional conversation/run, requested model, optional actual model, status, HTTP status, bounded redacted error data, latency, timestamps, and provider usage metadata.
  2. Gemini usage maps `promptTokenCount`, `candidatesTokenCount`, `thoughtsTokenCount`, `cachedContentTokenCount`, `toolUsePromptTokenCount`, and `totalTokenCount` to the corresponding nullable ledger fields. Audio dimensions remain null until a safe, verified provider mapping exists.
  3. `raw_usage_metadata` contains usage only. `raw_response_metadata` contains safe response identifiers/version/finish reason only; prompt text, candidate content, headers, API keys, and raw provider bodies are never persisted.
  4. `requested_model` identifies the model targeted by that attempt; `actual_model` is populated only from a successful provider response. Attempt indexes are monotonic within one `generateContent` invocation; agent turn indexes identify logical runtime turns.
  5. Ledger persistence is best-effort and redacted failures are logged; metering database problems cannot replace or break a customer-safe AI response.
  6. Embedding calls remain deferred because the current vector-search embedding boundary does not carry clean business/conversation attribution. Pricing-version resolution, cost calculation, fees, budgets, limits, statements, APIs, and frontend integration remain future tasks.

---

### ADR-036: Task 6 Historical Gemini Provider Cost Calculation
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-24
- **Valid-To**: Until a later approved provider-pricing contract supersedes it
- **Decision**: Enrich each eligible `ai_provider_calls` row with an immutable high-precision USD provider-cost snapshot resolved against the model and pricing version valid when that attempt started.
- **Rules**:
  1. `provider_cost_usd` is `DECIMAL(24,12)` and is persisted/handled as a string. BCMath is used with string operands; no PHP float/double participates in financial arithmetic. The runtime must provide BCMath.
  2. Pricing chooses `actual_model` first and `requested_model` only when actual is absent. Only the harmless Gemini `models/` prefix is normalized; unknown or unsafe identifiers remain unresolved.
  3. Historical selection uses `started_at`, falling back to `created_at`, with the half-open interval `[effective_from, effective_until)`. Missing or overlapping intervals are unresolved rather than silently choosing current pricing.
  4. Text input, separately-priced cached input, audio input, output, thinking, and supported output-audio components are priced independently without double counting. Thinking uses an explicit thinking rate when present, otherwise the output rate. Tool-use prompt tokens and aggregate total tokens are audit context only, not extra cost lines.
  5. Cached pricing missing while cached usage exists is unresolved; an explicit null cached rate means cached tokens remain covered by normal input pricing. Audio is unresolved when modality separation/rates are insufficient.
  6. `cost_status` is `pending`, `calculated`, `unresolved`, or `no_usage`. Failed calls with usage may be priced; failed calls without usage are `no_usage`. Unresolved calls never receive a fake zero cost.
  7. A calculated call is idempotent and retains its original pricing version/cost even after newer catalog versions are added. No service fee, PKR conversion, budget deduction, statement, billing aggregation, BYOK switching, API, or frontend behavior is included.
  8. Pricing runs immediately after successful Task 5 ledger persistence, but all pricing failures are safely recorded/logged and cannot break the customer AI response.

---

### ADR-037: Local SQLite Recovery and Destructive Migration Safety
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-24
- **Decision**: Treat `backend/database/database.sqlite` as protected developer data. Recovery and migration validation must use a separate backup/temp SQLite file or PHPUnit's `:memory:` database.
- **Rules**:
  1. Never run `migrate:fresh`, `db:wipe`, or destructive rollback/reset commands against the normal local database.
  2. The incident was caused by the unsafe workflow `php artisan migrate:fresh --database=sqlite --env=testing --force` without a usable `.env.testing`; the local config special-cases `DB_DATABASE=orderpilot` to `database/database.sqlite`, so the command dropped the developer DB and rebuilt an empty schema.
  3. Recovery requires a timestamped pre-change copy, dump validation in a uniquely named temporary DB, normal additive migrations on that temporary DB, record/membership/schema verification, and only then replacement of the local DB.
  4. SQLite files, SQL dumps, and recovery backups are private and ignored by Git. The safe workflow is documented in `docs/LOCAL_DATABASE_SAFETY.md`.

### ADR-038: Task 6.1 Metering and Pricing Hardening
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-24
- **Decision**: Harden the existing Task 5/6 telemetry and provider-cost boundaries without introducing Task 7 financial billing.
- **Rules**:
  1. Gemini `promptTokensDetails` and `candidatesTokensDetails` are parsed only when they are arrays of `{modality, tokenCount}` entries. `promptTokenCount` remains the full input total; AUDIO is stored as a nullable subset, and raw usage metadata preserves the modality collections after redaction.
  2. Current runtime calls snapshot `managed` at request time. Future provider-mode changes must write a different value into the provider-call row rather than infer history from business settings.
  3. Gemini generate and embedding authentication uses `x-goog-api-key`; API keys are absent from URLs, persisted metadata, and redacted errors.
  4. Pricing resolves exact canonical IDs first, then exact aliases in `ai_models.metadata.provider_aliases`; unknown suffixes never fuzzy-match. Runtime fallback models are auditable with `ai:pricing-readiness`, and missing catalog/pricing remains unready.
  5. PHPUnit remains isolated on `DB_DATABASE=:memory:`; developer SQLite is never a destructive migration target.
- **Validation**: Task 6.1 focused tests passed 22 tests / 99 assertions including the DB safety regression; full backend suite passed 451 tests / 2,245 assertions. Developer DB counts and John Cena presence remained intact after testing.

### ADR-039: Task 6.2 Authoritative Gemini Pricing Catalog Bootstrap
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-24
- **Decision**: Maintain official Gemini Developer API Standard pricing as version-controlled catalog data synchronized only by the explicit `ai:sync-pricing-catalog` command.
- **Rules**:
  1. Catalog source URLs are stored on every pricing version: `https://ai.google.dev/gemini-api/docs/pricing` and model metadata references `https://ai.google.dev/gemini-api/docs/models`; snapshot metadata records `source_checked_at=2026-09-24`.
  2. Owner-selectable models are Gemini 3.8 Flash, Gemini 3.7 Flash, and Gemini 3.1 Flash-Lite; Gemini 3.1 Flash-Lite remains the single default. Gemini 3.6 Flash, Gemini 3.5 Flash, and Gemini 3.5 Flash-Lite are fallback-only and disabled for business selection.
  3. Gemini 3.8/3.7/3.6 use `standard-2026-09` through 2026-12-31 and `standard-2027-01` from the exact 2027-01-01 UTC boundary. Gemini 3.5 Flash, 3.5 Flash-Lite, and 3.1 Flash-Lite use a current open-ended Standard snapshot.
  4. Audio dimensions are recorded only where the official Standard table explicitly supplies them: 3.5 Flash-Lite uses 0.30 input audio; 3.1 Flash-Lite uses 0.50 input audio and separate cached text/audio rates of 0.025/0.05. Other models do not receive guessed audio rates.
  5. The existing JSON pricing interpreter supports 3.1 cached modality separation using preserved `cacheTokensDetails`; no pricing columns were added. Thinking continues to use the model's output rate.
  6. Sync upserts models and versions idempotently, never deletes history, and does not rewrite pricing versions referenced by provider calls. Moving runtime aliases are not fixed catalog models.
- **Validation**: Sync created 6 models and 9 versions, second sync reported 6/9 unchanged, readiness passed all fixed runtime models and documented the dynamic alias, focused catalog/regression tests passed 27 tests / 133 assertions, and full backend passed 457 tests / 2,283 assertions.

### ADR-040: Task 7 Per-Provider-Call Financialization
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-24
- **Decision**: Add an immutable per-provider-call financial layer from Task 6 USD provider cost through historical USD→PKR FX, managed fee, and PKR billable total.
- **Rules**:
  1. `fx_rate_snapshots` stores base/quote currencies, exact rate, half-open effective intervals, source, provenance, capture time, and metadata. Resolution uses `started_at`, falling back to `created_at`; overlaps and gaps fail closed.
  2. Task 7 adds additive financial fields to `ai_provider_calls`: FX reference, PKR provider cost, fee-mode/percent snapshots, fee amount, billable total, financial status/breakdown/error, and timestamp. Production uses DECIMAL(24,12); SQLite uses text storage for exact decimal strings because SQLite numeric affinity loses trailing precision.
  3. Current managed calls snapshot global/custom fee policy during Task 5 recording. Business API snapshots `not_applicable` and `0.000`; unknown/null historical provider mode is not inferred from current business settings.
  4. Managed total is provider cost PKR plus exact fee percentage; Business API may retain estimated provider cost PKR but always has zero managed fee and zero OrderPilot billable total.
  5. `calculated` and `not_billable` financial rows are immutable and idempotent. Missing FX becomes `unresolved_fx`; missing provider USD cost becomes `no_provider_cost`; missing/invalid managed fee becomes `unresolved_fee`.
  6. `fx:record-rate` is explicit and source-validated; `ai:financialize-provider-calls` retries only pending/unresolved FX/fee calls with calculated USD cost. No external FX fetching or Task 8 accounting is included.
- **Validation**: Focused Task 7 plus Task 4-6.1 tests passed 31 tests / 130 assertions; full backend passed 466 tests / 2,316 assertions. Developer DB preservation verified after tests.

### ADR-041: Task 8 Prepaid/Postpaid Usage Accounting and Spend Authorization
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-24
- **Decision**: Treat finalized `ai_provider_calls.billable_ai_total_pkr` as the sole managed consumption source; treat the signed sum of integer-minor-unit budget entries as prepaid allocation; scope postpaid accrual to a deterministic anchor-day monthly cycle.
- **Rules**: Account snapshots aggregate in a service; authorization locks billing settings briefly; Business API bypasses reservations; finite hard-stop accounts fail closed for missing FX/pricing/fee prerequisites and insufficient capacity; every real managed HTTP attempt is authorized before sending; reservations settle after Task 7 financialization and use durable threshold idempotency keys; a provider-call reservation foreign key is unique so one reservation cannot settle two attempts.
- **Known limitation**: Without an output-token bound, finite hard-stop authorization reserves all currently available capacity as an explicit serialization fallback rather than inventing a cost ceiling.
- **Validation**: Task 8.1 focused audit passed 21 tests / 49 assertions; Task 5–7 regression plus Task 8 passed 52 tests / 195 assertions; full backend passed 487 tests / 2,365 assertions; Pint and syntax checks passed. Developer database was not migrated and has no Task 8 table/migration.

### ADR-042: Task 9 AI Billing Statements and Manual Collection
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-24
- **Decision**: Add durable billing statements as historical snapshots over finalized immutable managed provider-call financials, while retaining Task 8 ledger/accounting as live source of truth.
- **Rules**:
  1. Postpaid statements align with `BillingCycleResolver` and use half-open periods. Prepaid records are explicit/monthly usage summaries and never create receivables.
  2. Drafts regenerate from eligible managed `financial_status=calculated` calls. Finalization re-aggregates, rounds the exact high-precision total once with non-negative HALF UP to two PKR minor units, stores final payable separately, and then becomes immutable.
  3. Finalization refuses unresolved potentially billable calls and active unexpired reservations linked to period activity. Late financialization is detected through reconciliation diagnostics and never silently mutates finalized history.
  4. `business_ai_statement_collections` is a separate append-only/reversible integer-minor-unit ledger. Overpayment is rejected; partial/full payment, reversal, explicit waiver, and reasoned void are service-controlled. Statements with active collections cannot be voided.
  5. Statement numbers use a locked monthly sequence (`AI-YYYYMM-######`); active period keys prevent duplicate non-void statements while voiding releases the key for explicit correction/reissue.
  6. No gateway, automatic charging, API, frontend, PDF, notification, accounting integration, BYOK switching, or Task 10 behavior is included.
- **Validation**: Task 9 focused passed 14 tests / 36 assertions; Task 5–9 regression passed 66 tests / 231 assertions; full backend passed 501 tests / 2,401 assertions; Pint and syntax checks passed. Developer SQLite has Task 8 migration applied but Task 9 migration pending.
### ADR-043: Task 10A AI Usage and Billing API Authorization
- **Status**: ACTIVE
- **Valid-From**: 2026-09-24
- **Decision**: Expose existing Task 8/9 services through real /api/v1 endpoints with explicit tenant and role boundaries; keep money and statement data sourced from durable backend services.
- **Rules**:
  1. Tenant routes use Sanctum, tenant, business.member, and business.role: owners/managers may read usage, provider state, approved models, provider calls, and statement history; only owners may change provider mode/model or save/remove business Gemini credentials.
  2. Super Admin routes use EnsureSuperAdmin under /api/v1/superadmin for overview, filtered business list, business 360 usage, configuration, budgets, manual statements, model/pricing, global fee, and FX reads.
  3. Credential responses expose only configured state, last four, verification state, and actor metadata. Raw or encrypted secrets are never serialized. Business API mode remains runtime-disabled/configuration-only.
  4. Controllers return mapped scalar contracts and service snapshots; money includes exact string amount, currency, and display minor units; timestamps are ISO 8601.
  5. Task 10A excludes payment gateways, auto-charge, PDFs, notifications, accounting integrations, frontend work, BYOK runtime switching, and deployment.
- **Validation**: Focused API suite 6 tests / 35 assertions; Task 8/9/API/configuration regression 56 tests / 175 assertions; full backend 507 tests / 2,436 assertions.
- **Developer DB**: Read-only migrate:status observed 000007 and 000008 as Ran; no migration or destructive database operation was run during Task 10A.

### ADR-044: Task 10B-1 Owner Usage and API Frontend Integration
- **Status**: ACTIVE
- **Valid-From**: 2026-09-24
- **Decision**: Replace only the owner Settings > Usage & API mock surface with typed React Query integration against Task 10A; preserve the existing visual structure and leave all admin AI surfaces unchanged.
- **Rules**:
  1. The owner page loads /api/v1/ai/usage and /api/v1/ai/models only when the Usage & API tab is active, with explicit loading, error, empty, and success states.
  2. Provider mode/model writes use PATCH /api/v1/ai/provider. Business API credentials use PUT/DELETE /api/v1/ai/credential; the input is password-like, never prefilled or persisted, cleared after save, and only backend last-four/status metadata is rendered.
  3. Billing is read-only on the owner surface because Task 10A exposes no owner billing mutation. Owners cannot add budget or collect/waive/void statements.
  4. Backend decimal strings remain strings. The UI formatter rounds only for display using string/BigInt handling; it never recalculates authoritative financial totals. No fake time-series chart is rendered because Task 10A has no time-series contract.
  5. Business API runtime_not_enabled is shown as a neutral not-active-yet notice; the UI never claims BYOK is actively executing.
  6. Task 10B-2 remains untouched: Super Admin AI & Usage, Business 360 AI & Knowledge, Models & Pricing, and Billing & Statements remain outside this task.
- **Validation**: Frontend tests passed 20 files / 133 tests; TypeScript and Vite production build passed. Task 10A backend API test passed 6 tests / 35 assertions.

### ADR-045: Task 10B-1.1 Local Live Smoke Verification
- **Status**: ACTIVE
- **Valid-From**: 2026-09-24
- **Decision**: Treat local HTTP/server checks as verified for the owner integration, while marking authenticated browser verification pending when no browser-control provider is available.
- **Findings**:
  1. Developer preflight remained intact: John Cena user count 1, John Cena business count 1, active membership count 1, total users 7, total businesses 23; migrations 000007 and 000008 are marked Ran.
  2. Normal Laravel server responded on http://127.0.0.1:8000. Existing Vite listener responded on http://127.0.0.1:5173; a smoke-test Vite fallback also started on 5174 because 5173 returned a local permission error during launch.
  3. Direct and Vite-proxied /api/v1/ai/usage, /ai/models, /ai/provider-calls, and /ai/statements returned expected 401 without an authenticated token, confirming route/proxy reachability without exposing credentials.
  4. Owner UsageApiSettings implementation contains no operational old mock values, fake activity rows, or fake chart data.
  5. No authenticated login, DOM/network-console inspection, hard refresh, or safe model mutation was performed because the available browser-control surface reported no browser provider and the known password/token must not be guessed or reset.
- **Scope**: No code changes, database mutation, credential handling, migration, reset, or Task 10B-2 work occurred during the smoke test.

### ADR-046: Task 10B-1.2 Frontend Polling and Auth Retry Hardening
- **Status**: ACTIVE
- **Valid-From**: 2026-09-25
- **Decision**: Make frontend refresh behavior explicit and route-scoped, with bounded transient retries and no automatic mutation retries.
- **Rules**:
  1. Customers fetch on mount/invalidation only; Inbox polls at 5 seconds only on the Inbox route; active order surfaces poll at 15 seconds; analytics polls at 30 seconds; subscription refreshes at 5 minutes.
  2. WhatsApp polls at 3 seconds only for connecting/QR/reconnecting states, at 60 seconds when connected, and not for disconnected, terminal, missing-data, or error states. Background polling is disabled globally.
  3. Query retries are disabled for 401/403/422 and limited to one bounded retry for transient failures; mutations, including login POST usage, are never automatically retried.
  4. `/auth/me` has one in-flight request shared by concurrent callers. The settings page uses the AuthGuard-established user state and no longer issues a duplicate session request. HTTP errors preserve status/code for correct auth handling.
  5. Dashboard does not fetch the full conversation dataset; the global sound-alert surface retains a one-time non-polling baseline for existing alerts. Existing mutation invalidations remain intact. Super Admin polling remains route-owned and inherits the global background/retry safeguards; Task 10B-2 UI work is not started.
- **Validation**: Frontend Vitest passed 21 files / 138 tests; TypeScript and Vite production build passed. Browser authenticated verification remained unavailable; no credentials were guessed or reset.
### ADR-047: Task 10B-2.1 Presentation-Only Super Admin AI UI Restoration
- **Status**: ACTIVE
- **Valid-From**: 2026-09-25
- **Decision**: Recreate the approved pre-integration Super Admin AI presentation around the existing live API integration rather than restoring mock modules or changing backend behavior.
- **Rules**: Keep API contracts, query keys, mutations, permissions, statement collection actions, budget actions, credential protections, and cache invalidation. Render only backend-provided values; use explicit unavailable/empty states where a list endpoint lacks row-level financial aggregates or a time-series endpoint is absent. Never render raw pricing JSON or platform-secret values.
- **Validation**: Frontend Vitest passed 21 files / 138 tests; frontend production build passed; backend `AiBillingApiTest` passed 6 tests / 35 assertions. Authenticated browser verification was unavailable.

### ADR-048: Task 11 Audit Gate Before BYOK Runtime
- **Status**: ACTIVE
- **Valid-From**: 2026-09-25
- **Decision**: Do not begin Task 12 BYOK runtime work until Task 11 follow-up resolves the mode/model runtime divergence, makes metering persistence failure-safe, decides the missing-billing-setting policy, and establishes command scheduling/PostgreSQL validation.
- **Evidence**: `NativeChatbotEngine` creates every runtime metering context as managed; `GeminiProviderCallRecorder` catches persistence failures after external attempts. Existing tests pass but do not exercise these negative paths or PostgreSQL concurrency.

### ADR-049: Task 11.1 Managed Runtime Selection and Business API Fail-Closed Gate
- **Status**: ACTIVE
- **Valid-From**: 2026-09-25
- **Decision**: Runtime resolves the saved business AI setting before a Gemini attempt. Managed businesses use only an active, enabled catalog-selected model; absent selection resolves the active catalog default, with normalized server configuration retained solely as a legacy catalog-pre-sync fallback.
- **Rules**:
  1. `business_api` always throws `business_api_runtime_not_enabled` before authorization, provider HTTP, provider-call rows, or managed billing mutations. It does not alter `businesses.ai_enabled`.
  2. Gemini defensively rejects any direct Business API metering context too. Task 11.1 does not decrypt, read, or transmit a `BusinessAiCredential`.
  3. The resolved managed model becomes the primary requested model for Gemini HTTP, metering, pricing, and result metadata. Existing fallback models remain internal candidates and cannot be saved as a normal business selection.
  4. Queue handling records the blocked capability as attention-required without sending a generic AI/fallback reply; it does not route to legacy bot behavior.
  5. No pricing, FX, fee, budget, statement, collection, API surface, schema, payment, or deployment behavior changed. Task 11.2 durable metering failure handling remains next.

### ADR-050: Task 11.2 Durable Provider-Attempt Ledger Before Gemini HTTP
- **Status**: ACTIVE
- **Valid-From**: 2026-09-25
- **Decision**: Gemini HTTP requires a prior durable `ai_provider_calls` row with `metering_state=prepared`; its existing UUID is the immutable attempt ID. The same row is finalized before pricing, financialization, and settlement.
- **Rules**: Prepare failure is fail-closed and releases an active reservation. Finalization retries once only for recognized transient database errors; otherwise it propagates `ai_provider_attempt_finalization_failed`, retains the attempt/reservation, blocks retry/fallback and customer delivery, and logs safely. Prepared/incomplete rows are excluded from pricing, accounting, statements, and stale expiry. Migration 000009 was applied normally to developer SQLite on 2026-09-25 after a timestamped backup, with existing calls retained as finalized. Task 11.3 and Task 12 remain out of scope.

### ADR-051: Task 11.3 Managed Billing Configuration Is an Explicit Runtime Prerequisite
- **Status**: ACTIVE (supersedes Task 8.1 legacy missing-configuration allow behavior)
- **Valid-From**: 2026-09-25
- **Decision**: A managed Gemini attempt is authorized only when `business_ai_billing_settings` exists and has a valid supported billing type (`prepaid` or `postpaid`) plus existing currency/fee/cycle constraints. Missing or invalid configuration returns stable `billing_configuration_required` with the safe message: "AI billing configuration is required before managed AI can run."
- **Rules**:
  1. The check is after Task 11.1 provider runtime resolution and before account snapshot, reservation, durable attempt preparation, or provider HTTP. No zero-cost call or accounting artifact records the denial.
  2. Configured prepaid with zero capacity retains `insufficient_available_budget`; configured finite postpaid retains its limit behavior; configured null-limit postpaid is intentionally unlimited and valid.
  3. `business_api` remains denied by `business_api_runtime_not_enabled` before managed billing logic. Billing policy remains Super Admin controlled; owner reads receive readiness state only.
  4. A deterministic configuration denial marks the conversation `needs_attention` without an AI/customer fallback or retry storm, and logs only safe business/mode/denial-code context.
  5. No billing configuration is bulk-created and no financial formula, credential, BYOK runtime, payment, schema, or deployment behavior changes. Task 11.4 is next; Task 12 remains out of scope.

### ADR-052: Task 11.4 Conservative AI Billing Scheduler
- **Status**: ACTIVE
- **Valid-From**: 2026-09-25
- **Decision**: Laravel 11 schedules only idempotent AI billing recovery work: `ai:financialize-provider-calls` and `ai:release-stale-reservations` every five minutes, plus `ai:generate-billing-statements` daily at 01:00 in `APP_TIMEZONE`, without `--finalize`.
- **Rules**:
  1. Every scheduled command uses `withoutOverlapping()` and `onOneServer()`. Production must provide shared Redis cache locks; local database cache is not a multi-instance production substitute.
  2. Financialization retains Task 11.2 finalized-only filtering, stale cleanup retains incomplete/prepared reservation protection, and statements remain draft-only with all Task 9 blockers intact.
  3. Pricing sync runs as an explicit deployment step. Pricing readiness, billing readiness, incomplete-attempt listing, and `fx:record-rate` remain manual; no scheduler creates configurations, invents FX, or reconciles provider usage.
  4. Scheduled commands log aggregate start/completion/failure metadata only. Production needs exactly one `schedule:work` process and its existing separate queue worker. Task 11.5 is next; Task 12 remains out of scope.

### ADR-053: Task 11.5A Isolated PostgreSQL Validation Environment
- **Status**: ACTIVE
- **Valid-From**: 2026-09-25
- **Decision**: PostgreSQL-dependent validation uses only the local `orderpilot_concurrency_test` database through the ignored `pgsql.testing` environment and dedicated `orderpilot_test` role. The active Laravel PHP CLI uses its bundled `pdo_pgsql` and `pgsql` extensions.
- **Rules**: Destructive PostgreSQL preparation is permitted only after confirming driver `pgsql` and the explicit disposable database name. Developer SQLite, cloud databases, and production/staging credentials are out of scope. Task 11.5 concurrency scenarios remain pending; this ADR records environment readiness only.

### ADR-054: Task 11.5B PostgreSQL Financial Concurrency Validation and Draft Race Resolution
- **Status**: ACTIVE
- **Valid-From**: 2026-09-25
- **Decision**: All financial accounting, reservation, settlement, statement numbering, draft generation, collection, and void/waiver invariants are authoritatively proven against real multi-process PostgreSQL 16 row locking.
- **Rules & Findings**:
  1. **Absent-Row Draft Creation Race**: PostgreSQL does not lock non-existent rows. `generateDraft` was confirmed to throw unhandled `UniqueConstraintViolationException` on `active_period_key` under concurrent execution. Fixed by acquiring `lockForUpdate()` on the business's `BusinessAiBillingSetting` in `resolvePeriod` inside the draft transaction, serializing creation and letting subsequent workers safely find and reuse the newly committed draft.
  2. **Row Locks Released Before Gemini HTTP**: Proved via direct PDO testing that the transaction in `AiSpendAuthorizationService::authorize()` commits and releases its row lock on `business_ai_billing_settings` before the outbound network request to Gemini begins, preventing database lock starvation during slow or retried LLM calls.
  3. **Collection & Settlement Invariants**: Strict `lockForUpdate()` prevents partial overpayment (rejecting excess collection), double full collection (only 1 succeeds), double settlement (exactly 1 settled amount), and simultaneous void/waiver vs collection races.
  4. **Validation**: 21 dedicated PostgreSQL concurrency tests with 152 assertions passed; 10/10 consecutive test runs confirmed 100% stable; full SQLite backend regression passed 533 tests / 2,559 assertions. Local developer SQLite remained untouched at users: 7, businesses: 23, John Cena: 1.

---

### ADR-055: Task 11.6 Non-Production Full AI Financial Cycle Verification (Final Task 11 Validation)
- **Status**: ACTIVE
- **Valid-From**: 2026-09-25
- **Decision**: The entire OrderPilot managed AI financial cycle was proven end-to-end against real PostgreSQL 16 (`orderpilot_concurrency_test`) with zero real Gemini spend using deterministic `Http::fake` at the network boundary.
- **Rules & Verifications**:
  1. **Complete Lifecycle Integration**: Proved authorization -> capacity reservation -> durable attempt preparation -> mocked HTTP -> token metering -> catalog model pricing -> historical FX resolution -> managed fee calculation -> billable AI total -> reservation settlement -> account balance update -> statement draft -> statement finalization -> collections -> Owner/SuperAdmin APIs.
  2. **Deterministic Financial Reconciliation**:
     - 10,000 prompt tokens ($0.0025) + 2,000 candidate tokens ($0.0030) = $0.005500000000 USD on `gemini-3.1-flash-lite`.
     - Deterministic FX: 280.000000000000 PKR/USD => Provider Cost PKR = 1.540000000000 PKR.
     - Managed Service Fee: 15.000% => 0.231000000000 PKR.
     - Billable AI Total: 1.771000000000 PKR.
     - Statement Final Payable: Exactly one HALF-UP rounding at statement finalization (1.771 * 100 = 177.1 => 177 minor units = Rs 1.77).
  3. **High-Precision Sub-Paisa Accumulation**: Multiple fractional calls (1.775 PKR * 2 = 3.550 PKR) sum high-precision values before final statement rounding, yielding 355 minor units rather than premature rounding drift (which would yield 178 + 178 = 356).
  4. **Negative Controls Verified**: Business API fail-closed (`business_api_runtime_not_enabled`), missing billing config fail-closed (`billing_configuration_required`), insufficient budget denial (`insufficient_available_budget`), and incomplete metering retention (reservation preserved, no financialization).
  5. **PostgreSQL Compatibility Fixes**:
     - Fixed `Business::latestSubscription()` and `Business::activeSubscription()` in `Business.php` to use `->latest('created_at')` instead of `->latestOfMany()`, resolving PostgreSQL `Undefined function: 7 ERROR: function max(uuid) does not exist`.
     - Fixed `GeminiLlmClient.php` testing check to use standard `app()->runningUnitTests() || app()->environment('testing', 'pgsql.testing')` without calling non-existent `Http::isFaking()`.
  6. **Stability**: 11 dedicated full-cycle tests with 121 assertions ran 5/5 consecutive times with 100% deterministic success; Task 11.5B PG suite remained 100% green (21 tests / 152 assertions); full SQLite backend suite passed 533 tests / 2,559 assertions. Developer SQLite verified untouched (users: 7, businesses: 23, John Cena: 1).
  7. **Task 11 Outcome**: PASS. Task 12 BYOK is fully unblocked and safe to begin.



---

### ADR-056: Task 12A Secure Business API / BYOK Gemini Runtime Routing
- **Status**: ACTIVE
- **Valid-From**: 2026-09-25
- **Decision**: Implemented real Business API / BYOK runtime execution, superseding the temporary fail-closed block (`business_api_runtime_not_enabled`) from Task 11.1.
- **Rules & Invariants**:
  1. **Dual-Mode Credential Routing**:
     - `provider_mode = managed`: Uses platform-managed Gemini secret from config/env; enforces spend authorization and spend reservation; incurs managed service fee; settles into account balance and billing statements.
     - `provider_mode = business_api`: Resolves business-owned encrypted secret from `business_ai_credentials` table via `BusinessAiCredentialResolver`; decrypts strictly at point of runtime use; sends via `x-goog-api-key` HTTP header (never in URL); bypasses managed spend authorization and spend reservation.
  2. **Fail-Closed on Missing/Invalid Credential**:
     - If `provider_mode = business_api` and credential is missing, unconfigured, revoked, or invalid, execution halts immediately with `BusinessApiCredentialRequiredException` (code: `business_api_credential_required`, message: "Business API credential is required before AI can run.").
     - HALT occurs BEFORE Gemini HTTP, before provider-call preparation, before spend reservation, and without platform-key fallback or legacy bot fallback. Inbound message handler marks conversation `needs_attention` without queue retry storms.
  3. **Non-Billable Financial Semantics**:
     - BYOK provider calls are durably metered in `ai_provider_calls` with `provider_mode = 'business_api'` and `spend_reservation_id = null`.
     - Provider cost in USD and PKR is calculated for visibility/analytics if catalog pricing exists.
     - Managed Service Fee is strictly `0.000000000000` (fee snapshot mode: `not_applicable`).
     - Billable AI Total is strictly `0.000000000000`.
     - Financial status is `not_billable` with `orderpilot_billable = false`.
     - Excluded from prepaid balance consumption, postpaid debt accrual, spend limit enforcement, threshold events, and billing statements final payable.
  4. **Security & Redaction**:
     - Credential encrypted at rest with Laravel native encryption; masked on serialization (`$hidden = ['encrypted_secret']`).
     - Tenant-scoped resolution: Business A cannot resolve Business B credential.
     - Secret is never logged, never returned via API, and redacted by `SensitiveDataRedactor` on exception traces.
  5. **Validation**:
     - 19 new focused tests in `BusinessApiRuntimeRoutingTest.php` with 89 assertions passed.
     - Task 11.5B PG Concurrency Suite: 21 tests / 154 assertions passed.
     - Task 11.6 PG Financial Cycle Suite: 11 tests / 121 assertions passed.
     - Full backend suite: 553 tests / 2,649 assertions passed.
     - Developer SQLite DB verified intact: users: 7, businesses: 23, John Cena: 1.

---

### ADR-057: Task 12B BYOK Metering + Financial Semantics Audit & Hardening
- **Status**: ACTIVE
- **Valid-From**: 2026-09-25
- **Decision**: Audited and hardened all financial accounting, statements, provider pricing, FX resolution, and administrative API endpoints to guarantee that Business API / BYOK usage never contaminates OrderPilot managed billing.
- **Rules & Invariants**:
  1. **Historical Snapshot Immutability**:
     - All billing calculations, statement aggregations, and account snapshot services derive billability strictly from `ai_provider_calls.provider_mode` snapshot at execution time, never from current `BusinessAiSetting->provider_mode`.
     - Switching between `managed` and `business_api` never mutates or reclassifies historical provider call records.
  2. **Zero Managed Charges Guarantee**:
     - `managed_service_fee_pkr` is strictly `0.000000000000`.
     - `billable_ai_total_pkr` is strictly `0.000000000000`.
     - `orderpilot_billable` is `false`.
     - Prepaid balance is NEVER decremented; postpaid debt is NEVER accrued.
     - BYOK calls NEVER trigger 50%, 80%, 90%, 95%, or 100% managed threshold events.
  3. **Resilience to Missing FX & Pricing**:
     - Missing FX or unpriced custom models on BYOK calls do not block draft generation or finalization of managed billing statements.
     - BYOK provider cost analytics may remain `unresolved_fx` or `no_provider_cost` for reporting without becoming managed debt.
  4. **Billing Configuration Independence**:
     - `business_api` mode with a valid credential executes cleanly without requiring `BusinessAiBillingSetting` (prepaid/postpaid config).
     - Global `ai_enabled = false` remains a universal master switch blocking all AI calls.
  5. **Admin Health Metric Filtering**:
     - Fixed `AiBillingController::adminOverview` and `adminBusinesses` to filter `where('provider_mode', 'managed')` when counting unresolved financial health calls, ensuring BYOK analytics gaps do not pollute platform-level managed financial health status.
  6. **Validation**:
     - 14 dedicated tests in `BusinessApiFinancialHardeningTest.php` (73 assertions) passed.
     - Full regression suites across Task 7, 8, 9, 10A, 11.5B (PG), 11.6 (PG), 12A, and full backend (567 tests, 2,722 assertions) passed 100%.

---

### ADR-058: Task 12C BYOK Failure, Rotation & Operational Hardening
- **Status**: ACTIVE
- **Valid-From**: 2026-09-25
- **Decision**: Implemented operational failure classification, bounded retries, auth rejection credential invalidation, in-flight rotation immutability, and queue failure handling for Business API / BYOK Gemini runtime.
- **Rules & Operational Invariants**:
  1. **Fail-Closed Before HTTP**:
     - Missing, unconfigured, or revoked credentials halt immediately with `BusinessApiCredentialRequiredException` (`business_api_credential_required`) before network calls or provider call preparations.
     - Queue worker intercepts this exception, marks conversation `needs_attention`, and terminates without queue retry storms.
  2. **Auth Rejection Immediate Termination & Invalidation**:
     - 401, 403, `API_KEY_INVALID`, or `API_KEY_SERVICE_BLOCKED` halts the provider request immediately (`break 2`), preventing redundant fallback attempts using the same invalid key.
     - Idempotently marks `BusinessAiCredential->status = 'invalid'` via `BusinessAiCredentialResolver::markInvalid()`.
     - 429, 503, timeouts, 404, or network connection failures NEVER mark credentials invalid.
  3. **Strict Bounded Attempt Limits**:
     - Single logical BYOK execution is bounded to at most `6 candidate models * 2 attempts = 12 HTTP attempts maximum`.
     - Model 404 falls back to approved candidate models using the SAME business credential.
     - Under NO condition does BYOK fall back to the platform Gemini key or managed billing path.
  4. **Credential Rotation & Concurrency**:
     - In-flight provider attempts complete using the decrypted key resolved at attempt start.
     - Subsequent attempts immediately pick up the rotated or new credential.
     - Credential deletion/revocation causes the next request to fail closed while keeping historical provider calls intact.
  5. **Operator Visibility & Diagnostics**:
     - `php artisan ai:billing-readiness --mode=business_api` provides real-time CLI diagnostic visibility into AI-enabled BYOK businesses missing or having invalid credentials.
     - Owner and Super Admin APIs expose `runtime_state = 'operational'|'credential_required'` and masked `key_last_four` with zero secret leakage.
  6. **Validation**:
     - 14 dedicated tests in `BusinessApiOperationalHardeningTest.php` (59 assertions) passed 100%.
     - Full regression suites across Task 12A, 12B, 11.5B (PG), 11.6 (PG), and full backend (581 tests, 2,781 assertions) passed 100%.

---

### ADR-059: Task 12C.1 BYOK Auth Failure Classification Hardening
- **Status**: ACTIVE
- **Valid-From**: 2026-09-25
- **Decision**: Hardened credential invalidation logic in `GeminiLlmClient` so generic HTTP 403 errors do not mark business credentials as `invalid`.
- **Rules & Invariants**:
  1. **Explicit Key Invalidation Only**: Credential is only transitioned to `status = 'invalid'` when the provider returns 401 or the response explicitly indicates the API key is unusable (`API_KEY_INVALID`, `API_KEY_SERVICE_BLOCKED`, `API_KEY_EXPIRED`, etc.).
  2. **Generic 403 Behavior**: Generic 403 (`PERMISSION_DENIED` / project configuration / disabled API) fails the active request safely, logs redacted error, but preserves the stored credential status as `valid`.
  3. **Transient/Model Errors**: 429, 5xx, timeout, and 404 model errors never invalidate credentials.
  4. **Security**: Zero platform-key fallback, zero secret leakage.

---

### ADR-060: Task 12D Real BYOK Smoke Verification & Task 12 Complete Sign-Off
- **Status**: ACTIVE
- **Valid-From**: 2026-09-26
- **Decision**: Real external Google Gemini BYOK smoke verification conducted against isolated PostgreSQL test database `orderpilot_concurrency_test`.
- **Rules & Invariants**:
  1. **Strict Credential Isolation**: Under no circumstances may OrderPilot platform keys, customer keys, or production keys be used for BYOK live smoke tests.
  2. **Real Live Provider Verification**: Executed 1 real HTTP attempt (HTTP 200 OK, `gemini-3.1-flash-lite`, 6 input tokens, 1 output token, 7 total tokens).
  3. **Financial Isolation (Non-Billable BYOK)**: Provider cost resolved (`$0.000003000000 USD`) with zero managed fees (`managed_service_fee_pkr = 0`, `billable_ai_total_pkr = 0`, `spend_reservation_id = null`).
  4. **Milestone Validation & Readiness**: Task 12 is signed off as PASS. Task 13 (Production & Security Readiness) is unblocked.

---

### ADR-061: Dashboard Hardening & Production Operational Truth Remediation
- **Status**: ACTIVE
- **Valid-From**: 2026-09-26
- **Valid-To**: Indefinite
- **Decision**: Implementation of all 14 confirmed dashboard audit findings across frontend and backend boundaries.
- **Canonical Domain Decisions**:
  1. **Revenue Today Definition**: Canonical OrderPilot domain defines "Revenue Today" as gross booked order value for active/realized non-cancelled orders (`status != 'cancelled'`), consistent with Pakistan COD and verified online F&B ordering semantics.
  2. **Canonical Pending Operational Orders**: Canonical active operational order status set is strictly `['pending', 'new', 'confirmed', 'preparing', 'ready']`. Status `'ready'` is explicitly active waiting for rider handover/customer pickup. Centralized in `RestaurantOrderStateMachine::activeStatuses()`.
  3. **Dashboard Date Filter Behavior**: Dashboard overview cards are fixed to "Today". `HeaderDateFilter` is hidden on `/` and `/dashboard` routes to avoid misleading discrepancies, and custom ranges strictly enforce `start <= end`.
  4. **Tenant Isolation & Zero Leakage**: Logout and account switching synchronously execute `purgeTenantState()`, purging React Query caches (`queryClient.clear()`), resetting notification stores (`localStorage.removeItem(tenantKey)`), and closing UI detail drawers.
  5. **Unsupported Verticals Truth**: Clinic, Salon, Ecommerce, Agency, Other operational backends are in preview mode. Dashboards render clean, honest preview states with 0 fake KPIs, 0 fake customers, 0 fake charts, 0 fake WhatsApp messages, and 0 fake pulses.
  6. **No-Data Truth**: `avgFulfillmentMinutes` is `null` when 0 completed orders exist. `aiHandledPercentage` is `null` when 0 conversations exist.
  7. **Exact Duration Previous-Period Math**: Previous period duration is calculated using exact equivalent duration in seconds (`subSeconds($duration - 1)`), guaranteeing a 1-day period compares strictly against the 1-day previous period.

---

### ADR-062: Orders Module Production Hardening & Operational Integrity
- **Status**: ACTIVE
- **Valid-From**: 2026-09-26
- **Valid-To**: Indefinite
- **Decision**: Implementation of all 23 confirmed Orders Module audit fixes across backend, frontend dashboard, and webui storefront.
- **Canonical Domain Decisions & Invariants**:
  1. **Canonical Order Lifecycle**:
     - Sequential transitions: `new` -> `confirmed` -> `preparing` -> `ready` -> `completed`.
     - Terminal states: `completed` (cannot be mutated/resurrected), `cancelled` (terminal from any non-completed state with explicit user confirmation).
     - Backward drag / illegal status jumps strictly rejected at both frontend (toast feedback) and backend (`RestaurantOrderStateMachine::canTransition()`).
  2. **Canonical Payment State Machine**:
     - Verification allowed only for manual online methods (`bank_transfer`, `jazzcash`, `easypaisa`) in `awaiting_receipt` or `verification_pending`.
     - COD orders do not use manual-online payment verification (`PAYMENT_METHOD_NOT_MANUAL_ONLINE`).
     - Payment rejection allowed only from `verification_pending` with receipt present (`PAYMENT_REJECTION_NOT_ALLOWED`).
     - `paid` / `verified` is terminal from rejection.
     - New receipt submission resets `payment_status = 'verification_pending'` and cleans stale rejection metadata (`payment_rejection_reason = null`, `payment_rejected_at = null`).
  3. **Payment Gate on Order Advancement**:
     - Payment-sensitive manual-online orders in `awaiting_receipt` or `verification_pending` cannot advance to fulfillment states (`confirmed`, `preparing`, `ready`, `completed`) until verified.
     - Enforced authoritatively at backend (`RestaurantOrderStateMachine::assertCanAdvanceStatus()`) and reflected in Kanban/Drawer UI.
  4. **Atomic Concurrency & Row Locking**:
     - All sensitive order state mutations (`updateStatus`, `verifyPayment`, `rejectPayment`, `cancel`) execute inside `DB::transaction()` with `RestaurantOrder::whereKey($id)->lockForUpdate()->firstOrFail()`.
     - Real isolated PostgreSQL concurrency verification passes: `verify` vs `reject`, `cancel` vs `verify`, and duplicate transitions are fully race-safe.
  5. **Private Payment Receipts & Secure Ingestion**:
     - Receipts stored privately under `storage/app/private/payment_receipts` with strict MIME inspection (`JPEG`, `PNG`, `WebP`, `PDF`), binary magic byte verification, and 10MB limit.
     - Zero direct public URL access. Streamed securely via authenticated, tenant-authorized endpoint `GET /api/v1/restaurant/orders/{id}/receipt`.
     - Frontend UI renders image receipts via authenticated blob preview and PDF receipts via file viewer/download.
  6. **Real Tracking Contract & Idempotent Replay Recoverability**:
     - Order tracking tokens are cryptographically secure random 64-character tokens hashed at rest (`sha256`).
     - Replaying order creation with identical `idempotency_key` returns the same real tracking token via reversible encrypted-at-rest token material (`encrypted_tracking_token`).
     - Status tracking endpoint `/api/v1/storefront/orders/{id}/status` requires real token and is throttled (`60 req/min`).
     - Fake frontend tracking (`/track/:trackingToken` -> OP-12345) removed completely.
  7. **Tenant Scoped Customer & Strict Fulfillment**:
     - Manual order creation validates `customer.business_id === current_business_id`. Foreign tenant customer IDs fail with `INVALID_CUSTOMER`.
     - Fulfillment type strictly validated against enum: `['delivery', 'pickup', 'dine_in']`.
  8. **Pakistan Phone Normalization**:
     - Canonical server normalizer `PhoneNormalizer::normalize()` standardizes Pakistani numbers (`0300...`, `3...`, `+923...`, `92 3...`, `+92 03...` -> `+923XXXXXXXXX`).
  9. **Customer Lifetime Metrics Consistency**:
     - `CustomerMetricsService::recalculate($customer)` provides single source of truth for customer metrics: `total_orders` (count of `status != 'cancelled'`), `total_spend` (sum of `total` for `status != 'cancelled'`), `last_active_at`.
  10. **Orders List Scalability & Data Truth**:
      - Orders page enforces bounded pagination/limits (`limit=100` max per request) and server-side filtering (`status`, `search`).
      - Inactive / empty list distinguished truthfully from API error states (with Retry button).
      - Drawer refetches authoritative order data on open.
      - Source badges reflect exact operational origin: `WhatsApp`, `QR Menu`, `Manual Order`, `Web Storefront`.
      - WhatsApp status messages are fulfillment-aware (delivery, pickup, dine-in) and outbound messages are marked `'queued'` rather than falsely marked `'sent'` before transport confirmation.
  11. **Deferred Menu Add-On Architecture Decision**:
      - **Explicit Recording**: Legacy standalone add-on/order `add_on_ids` hardening is deferred. Menu audit will replace add-ons with existing menu-item relationships.
      - Current QR and Manual order flows fix variants, deals, special instructions, and order identity, while legacy add-on selections are cleanly disabled/unavailable in UI without creating temporary legacy architectures.
  12. **Historical Payment Receipt Migration & Production Deployment Requirement**:
      - Migration command implemented in `php artisan receipts:migrate-private` (`PaymentReceiptStorageService::migrateHistoricalPublicReceipts()`).
      - Verified idempotent, byte-size verified before database update, legacy public files removed only after verified private preservation. Tested against test fixtures only.
      - **Production Deployment Checklist**: After deploying the private receipt code to production and before declaring historical receipt exposure closed in production, an authorized operator must run `php artisan receipts:migrate-private` and verify `migrated count` with `failed count = 0`.

---

### ADR-023: Menu Module Hardening & Real Menu-Item Add-On Architecture
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-26
- **Valid-To**: Indefinite
- **Decision**: Comprehensive hardening of the Menu catalog, deals subsystem, storefront presentation, tenant boundaries, and transition from fake standalone `localStorage` custom add-ons to real Menu-Item-based add-on relationships:
  1. **Add-On Architecture (Real Menu Items as Add-Ons)**:
     - Standalone custom add-on persistence in `localStorage` (`orderpilot_custom_addons`) completely purged.
     - Add-ons are existing, real menu items with real prices attached relationally.
     - "Manage Add-ons" UI repurposed into an attach/search manager for real catalog items and inspection of attached relationships.
  2. **Category Delete Safety**:
     - Categories containing menu items reject deletion with HTTP 422 (`Cannot delete category that contains items.`), preventing cascade deletion of items.
  3. **Multi-Tenant Integrity**:
     - Category assignments to menu items verify `category.business_id === item.business_id`.
     - Deal item assignments verify `bundled_item.business_id === deal.business_id`. Cross-tenant assignments reject with HTTP 422.
  4. **AI Structured Fields Ground Truth**:
     - Unknown / omitted AI structured fields (`dietary_type`, `spice_level`, `ingredients`, `serving_size`, `prep_time_minutes`) remain strictly `null`/empty. Synthetic defaults (`halal`, `mild`, `fresh ingredients`, `1 person`, `15 mins`) prohibited.
     - AI structured completeness badge checks real non-empty structured field presence rather than mere object existence.
  5. **CSV Import Truthfulness**:
     - Zero data fabrication on CSV import. Unprovided fields remain `null`/empty. Fake auto-generated add-on associations removed.
  6. **Deals Subsystem Hardening**:
     - Sold-out / unavailable menu items rejected in deal creation and update (HTTP 422).
     - Storefront excludes deals that contain sold-out/unavailable bundled items.
     - Deal items format display names truthfully via `$di->menuItem->name` and variant instructions (fixing `$di->item_name` null bug).
     - Deleting a menu item referenced by active deals is blocked (HTTP 422).
     - Un-namespaced `localStorage` custom deal groups purged to eliminate cross-tenant data leakage.
  7. **Availability Toggle Truthfulness**:
     - Switch explicitly passes desired boolean state (`onCheckedChange={(checked) => toggleAvailability(id, checked)}`).
     - Backend persists exact requested state without stale inversion.
  8. **API Failure vs Empty Data**:
     - Catalog queries rethrow on error rather than silently returning `[]`.
     - UI distinguishes loading, genuine empty catalog, and error states with Retry action.
  9. **Concurrent Edit / Stale Update Conflict Protection**:
     - Menu item updates check `updated_at` / `last_updated_at` timestamps against server state and reject stale writes with HTTP 422 `STALE_UPDATE_CONFLICT`.
  10. **Storefront Active/Availability Consistency**:
      - Storefront menu strictly filters out inactive categories and unavailable items.
  11. **Documents / Flyers Semantics**:
      - Menu flyers and knowledge documents accurately describe their public web accessibility for WhatsApp AI parsing without misrepresenting public storage as private vaults.

---

### ADR-043: Menu Add-On Relational Architecture & Legacy Migration Reconciliation
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-26
- **Valid-To**: Indefinite
- **Decision**:
  1. **Canonical Relational Contract**: Add-ons are strictly parent `MenuItem` $\rightarrow$ child `MenuItem` attachments governed by foreign key `addon_item_id` on `menu_item_add_ons` referencing `menu_items(id)` with cascade deletion and unique index `[item_id, addon_item_id]`.
  2. **Canonical Pricing**: Add-on prices are dynamically resolved from the canonical attached `MenuItem->price`. Client price overrides and fake freeform add-ons are completely prohibited.
  3. **Legacy Data Preservation & Non-Destructive Policy**: Historical legacy rows with `addon_item_id = NULL` are preserved in the database and must not be guessed or synthesized. They do not participate in storefront/cart/AI ordering.
  4. **Owner Relinking UX**: In the Owner Menu UI, items with unmapped legacy add-on rows display an amber warning ("Some legacy add-ons need to be linked to real Menu Items") showing affected legacy names so the owner can establish truthful relational mappings using the catalog selector.
  5. **CSV Import Idempotency**: Bulk menu CSV imports are made retry-safe across network blips via `menu_import_logs` keyed by unique `[business_id, idempotency_key]`.

---

### ADR-044: Customers Module Canonical Truth & Production Hardening
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-26
- **Valid-To**: Indefinite
- **Decision**:
  1. **Canonical Completed Orders Semantics**: Customer `total_orders` counts exclusively orders where `status === 'completed'` and `is_test === false`. Excludes `new`, `pending`, `confirmed`, `preparing`, `ready`, `cancelled`.
  2. **Canonical Paid LTV Semantics**: Customer `total_spend` counts settled revenue where `is_test === false` and either `payment_status === 'paid'` OR (`payment_method === 'cod'` AND `status === 'completed'`). Excludes uncollected money (`pending`, `awaiting_receipt`, `verification_pending`, `rejected`, `unpaid`, `cancelled`).
  3. **Notes $\rightarrow$ Delivery Address Corruption Repair**: Additive migration `2026_09_26_200000_repair_corrupted_customer_delivery_addresses.php` cleared `delivery_address` to `null` where `delivery_address === notes` and `notes` was non-empty. Exact count: 3 corrupted rows repaired, 6 legitimate addresses preserved.
  4. **Test Customer & Order Provenance Isolation**: Added `is_test` (boolean, default false) to `customers` and `restaurant_orders` with indexed queries `[business_id, is_test]`. Deterministic backfill applied to proven test customers (`phone = 'TEST-001'` / `whatsapp_jid = 'test_customer@test.local'`) and their orders. Directory queries and metrics filter `is_test = false` by default.
  5. **Newsletter / Non-Person Containment**: JIDs ending with `@newsletter` are excluded from operational directory listings and metric calculations. Root WhatsApp ingestion containment documented for upcoming Inbox hardening.
  6. **Phone Canonicalization**: Shared `App\Support\PhoneNormalizer` reused across all Customer creation, update, storefront, and gateway matching paths. Pakistan formats converge to standard E.164 (`+923...`). Nullable phone supported without search crash. 0 normalized collisions in developer DB.
  7. **Tenant Cache & Server Pagination**: React Query keys strictly business-scoped (`['customers', businessId, ...]`). Server-side pagination with clamped `per_page` (1..100) and backend total badge.
  8. **N+1 Query Elimination & Lazy Drawer**: Customers index eager-loads conversations with zero looped order queries. Globally mounted drawer fetches customer detail & timeline lazily only when open.
  9. **Unsupported Vertical Truthfulness**: Non-restaurant verticals (Clinic, Salon, Agency, Ecommerce, Other) display honest message ("Operational history is not available for this business type yet.") and do not call restaurant order endpoints to populate fake appointment history.

---

### ADR-045: WhatsApp & Inbox Production Hardening Architecture
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-26
- **Valid-To**: Indefinite
- **Decision**:
  1. **QR & Pairing Security**: Generic `GET /api/v1/whatsapp/connection` excludes `qr_code` and internal `session_id`. Dedicated `GET /api/v1/whatsapp/connection/qr` is strictly restricted to workspace owners (`business.role:owner`). Disconnect/reconnect truthfulness verified.
  2. **Tenant-Scoped React Query Keys**: Connection status (`['whatsapp-connection', businessId]`), QR (`['whatsapp-qr', businessId]`), and conversations (`['conversations', businessId, page, search]`) are scoped to active business to eliminate cross-tenant bleeding.
  3. **Monotonic Message State Machine**: Outbound messages transition forward-only: `queued -> sent -> delivered -> read` (and `failed`). Backward status transitions (e.g. `read -> delivered` or `sent -> queued`) are strictly dropped.
  4. **Provisional ID Reconciliation**: Inbound `message.sent` event from gateway with `client_message_id` matches provisional outbound messages (`out_*`) and reconciles them with real WhatsApp IDs (`BAE5...` or `wamid...`), transitioning status `queued -> sent`.
  5. **Durable File-Backed Outbox**: Baileys Node gateway persists failed/pending webhook dispatches in `sessions/.outbox/{eventId}.json`, retries with exponential backoff + jitter, and performs crash recovery on startup.
  6. **AI & Human Takeover Guard**: Staff manual messages on real customer conversations require `handling_mode === 'human'` (or auto-switches to human mode); simulated customer messages are strictly restricted to test conversations (`OP-RST-006`).
  7. **Feature Revocation Guard**: If WhatsApp transport features are disabled (`baileys_gateway` / `meta_cloud_api`), outbound message dispatch is blocked with HTTP 403 `FEATURE_DISABLED` and inbound webhooks are safely ignored without customer/order creation.
  8. **Private Media Isolation**: Inbound audio/images/documents are stored in private tenant storage (`storage/app/private/whatsapp_media/{business_id}/`) and served through authenticated streaming endpoint `/api/v1/conversations/{id}/messages/{msgId}/media` with `X-Content-Type-Options: nosniff`. Raw Base64 payloads and QR data URLs are stripped from persistent audit logs.
  9. **Direct Person JID Allowlist**: Gateway and Laravel ingestion drop non-person JIDs (`@newsletter`, `@g.us`, `status@broadcast`) at the network boundary, preventing fake broadcast customer record creation.
  10. **Session ID Traversal & Meta Multi-Tenant Asset Protection**: Session IDs validated against regex `^[a-zA-Z0-9_-]{1,64}$` to block path traversal. Meta `waba_id` and `phone_number_id` validated across all tenants (`withoutGlobalScopes()`) with HTTP 422 `META_ASSET_ALREADY_LINKED` error on collision.

---

### ADR-046: Inbox Conversation Management, Message Soft Deletes & Active Order Panel
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-27
- **Valid-To**: Indefinite
- **Decision**:
  1. **Schema Extensions**: Added `pinned_at`, `archived_at`, `blocked_at`, `blocked_by`, `manually_unread_at`, `cleared_at`, `cleared_by` to `conversations`. Added `deleted_at` (`SoftDeletes`) and `deleted_by` to `messages`.
  2. **Server-Side Filters & Ordering**: Server-side filter tabs (`all`, `unread`, `pinned`, `archived`, `blocked`). Pinned conversations sort first via `CASE WHEN pinned_at IS NOT NULL THEN 0 ELSE 1 END ASC, last_message_at DESC`.
  3. **Auto-Unarchive on Inbound**: Inbound messages from archived conversations automatically clear `archived_at => null`, bringing the conversation back to the active inbox.
  4. **Blocked Conversation Guarantees**: Fails closed. Queued AI jobs abort immediately on blocked conversations; operator send requests are rejected with 422 `CONVERSATION_BLOCKED`.
  5. **Clear Chat Boundary & Soft Delete**: Clear chat establishes a `cleared_at` timestamp boundary for OrderPilot without pretending to delete messages from the customer's remote WhatsApp device. Multi-message selection uses `SoftDeletes` with `deleted_by`.
  6. **Active Order Receipt Extraction**: Right customer context panel fetches active restaurant orders (`new`, `pending`, `confirmed`, `preparing`, `ready`) with items, variants, add-ons, pricing breakdown, and direct "View Order Details" CTA. Excludes completed and cancelled orders.
  7. **Truthful Presence & Profile Picture**: Gateway exposes `/profile-picture` (cached) and `/presence` (live WebSocket subscription map) with truthful neutral fallback on unsupported gateways.

---

### ADR-047: Restaurant Analytics Production Hardening & Truthful Metrics
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-27
- **Valid-To**: Indefinite
- **Decision**:
  1. **Unsupported Vertical Hard Stop**: `AnalyticsController::overview` gates on `business.type === 'restaurant'`. Non-restaurant verticals return HTTP 422 `VERTICAL_ANALYTICS_UNSUPPORTED` rather than generating mock zero datasets. Frontend vertical analytics components display clean unavailable state without fake KPI cards or charts and make no analytics API requests.
  2. **Strict Period Interval Semantics**: Queries evaluate half-open intervals `[current_start, current_end)` with timezone-aware boundaries (`business.timezone` or `Asia/Karachi`). Comparison intervals `[prev_start, prev_end)` match exact equal duration.
  3. **Settled Financial Revenue Rule & Earning Event Attribution**: Settled revenue uses explicit earning event timestamps: `payment_verified_at` ONLY for non-COD (no fallback to placed_at/created_at/completed_at) and `completed_at` for COD in interval `[current_start, current_end)`. Legacy paid records with `payment_verified_at = NULL` have unproven settlement dates and are excluded from date-attributed revenue analytics without date fabrication. Eligibility strictly requires `is_test === false`, `status !== 'cancelled'`, and (`payment_status === 'paid'` OR (`payment_method === 'cod'` AND `status === 'completed'`)). Orders count remains orders placed in the selected window. Settled orders count, AOV denominator, and Top Items follow the exact same earning event timestamps. Customer LTV remains lifetime revenue-eligible sum. Reconciled 100% with RestaurantDashboard.
  4. **Zero-Baseline Growth Contract**: When previous baseline is 0 and current value is > 0, `change_pct = null` with `state = 'new_activity'` (frontend displays "New activity" instead of fake "+100%").
  5. **Distinct Customer Activity**: Period active customers counts unique non-test customers with non-test placed orders OR inbound customer messages, excluding operator/AI-only turns and metadata touches.
  6. **Period-Aware Autonomy & Common Denominator**: AI automation rate calculated deterministically over conversations active with messages in the selected period. Mixed (AI + human) is classified as human takeover; inbound-only without responses is excluded from the handled denominator ($handled = human + ai$). Returns `null` when 0 handled conversations.
  7. **Single Denominator Channel Split & Other Catch-All**: Order sources mapped to `whatsapp`, `qr_menu`, `web`, `manual`, and `other` for unknown legitimate operational sources on a single common denominator totaling 100%.
  8. **Fulfillment Duration Scoping**: Kitchen duration computed on orders completed within the period (`completed_at` in interval) rejecting negative diffs and null timestamps. Returns `null` when 0 completions.
  9. **Pure Database-Side SQL Bucket Aggregation**: Time series executes a single SQL query using conditional `COUNT(CASE ...)` and `SUM(CASE ...)` across bounded discrete buckets ($\le 12$ buckets). Returns exactly 1 aggregate row from the database, eliminating order row hydration from memory. Total query count remains strictly bounded (< 20 queries).

---

### ADR-048: Permanent Removal of Document & PDF Knowledge Feature
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-27
- **Valid-To**: Indefinite
- **Decision**:
  1. **Locked Scope Decision**: OrderPilot permanently removes "Document & PDF Knowledge" from product scope. Supported Knowledge sources are now: FAQ, AI Instructions, Web Page Knowledge, Manual/internal Knowledge sources, and live structured business data.
  2. **Frontend UI Complete Removal**: Removed Document & PDF Knowledge card/section, upload buttons, file pickers, document upload modal dialog, upload hooks (`uploadDocument`, `isUploadingDocument`), API methods, and types (`KnowledgeFile` removed, `KnowledgeSourceItem.type` simplified to `'website' | 'manual'`).
  3. **Backend Route & Controller Cleanup**: Removed `POST /api/v1/knowledge/sources/document` route and `KnowledgeController::storeDocument()` action. Deleted `DocumentTextExtractor.php`, its test suite `DocumentTextExtractorTest.php`, and testing PDF fixtures in `tests/Fixtures/PDF/`.
  4. **Fail-Closed Indexer & Search Protection**: `NativeKnowledgeIndexer::index()` immediately fails closed with `UNSUPPORTED_SOURCE_TYPE` on `type === 'document'`. `VectorSearchService::search()` strictly excludes `type === 'document'` in both candidate SQL queries and defense-in-depth loop guards.
  5. **Shared RAG Infrastructure Preserved**: Website crawling (`SafeExternalUrlValidator`), Manual Knowledge, FAQs, VectorSearchService, generation activation, and structured truth precedence remain 100% intact.
  6. **Database Inspection**: Confirmed current developer database contains zero (`0`) `type=document` knowledge sources.

---

### ADR-049: Knowledge / RAG Hardening — Phase 1 (Cost, Indexing Integrity, Tenant Isolation, Model Reconciliation)
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-27
- **Valid-To**: Indefinite
- **Decision**:
  1. **Embedding Provider Architecture & Billing**: All embedding generation routes through `GeminiEmbeddingClient` using official supported model `gemini-embedding-001` (text RAG) with explicit `outputDimensionality = 768` and strict task types (`RETRIEVAL_DOCUMENT` for chunk indexing, `RETRIEVAL_QUERY` for user search). Managed accounts authorize spend pre-call via `AiSpendAuthorizationService::authorize` with scoped per-attempt upper bound reservation ($N \times 2,048$ tokens @ $0.15/1M + \text{FX} + \text{fee} + 10\%$ buffer) instead of whole-wallet locking; BYOK accounts resolve credentials via `BusinessAiCredentialResolver::resolve` without consuming managed budget. Production local semantic fallback eliminated; test-only vectors strictly opt-in under PHPUnit.
  2. **Authoritative Usage Metadata & Incomplete Metering Integrity**: Google Gemini Embeddings API returns `usageMetadata.promptTokenCount` on single (`embedContent`) and batch (`batchEmbedContents`) endpoints. Every successful embedding call records `input_tokens` in `ai_provider_calls` and financializes cost through `ProviderCallPricingService` ($0.15 / 1M tokens standard online inference), settling managed reservations accurately. Missing usage metadata is recorded truthfully as `metering_state = 'incomplete'`, `failure_stage = 'missing_usage'`, `cost_status = 'unresolved'`, `financial_status = 'pending'`, protecting active spend reservations from premature release or zero-cost settlement, and failing managed indexing transactions to prevent unmetered generation activation.
  3. **Vector Space Model Compatibility & Provenance**: `KnowledgeChunk` stores `embedding_provider` and `embedding_model`. `VectorSearchService` strictly compares query vectors only against chunks created by the matching provider/model, failing closed on cross-model similarity (preventing corrupt semantic retrieval across different embedding spaces).
  4. **Bounded Indexing & Pre-Spend Hard-Stop**: Ingestion strictly bounds content: `MAX_SOURCE_CHARS = 100_000`, `MAX_CHUNKS = 250`, `MAX_BATCH_REQUESTS = 15`. Sources exceeding bounds fail closed immediately with `KNOWLEDGE_INDEX_LIMIT_EXCEEDED` before invoking any AI embedding API.
  5. **Deterministic Batch Slicing**: Slices batch requests to application cap of $\le 20$ texts per call, validates response vector dimensions (exactly 768) and counts deterministically, and fails closed on partial returns.
  6. **Multi-Script Chunking**: Chunking uses `mb_*` string utilities to prevent character corruption across Urdu, Arabic, English, and Roman Urdu.
  7. **PostgreSQL Concurrency & CAS Activation**: Ingestion acquires atomic cache lock `knowledge_source_lock_{$source->id}` with 300s TTL (safely exceeding 120s worker timeout) and performs CAS atomic generation activation inside a DB transaction (`pending_generation_id === $newGenerationId` with `lockForUpdate()`), preventing stale job stomping. Verified against isolated PostgreSQL test database (`orderpilot_concurrency_test`).
  8. **Safe Stale Chunk Purging**: Stale chunks with `generation_id = NULL` or superseded generation IDs are safely deleted while active and pending generations remain protected.
  9. **Tenant Integrity & Query Isolation**: FAQs strictly validate `source_id` against tenant `business_id`. Frontend React Query keys partition caches by `['knowledge-faqs', businessId]` and `['knowledge-sources', businessId]`, reusing central `purgeTenantState()`.
  10. **Streaming SSRF Defense**: `SafeExternalUrlValidator` streams web downloads with `CURLOPT_PROGRESSFUNCTION` aborting any transfer exceeding 5MB during download.
  11. **Prompt Injection Boundary**: `SearchKnowledgeTool` marks all RAG outputs with `is_untrusted_reference_data = true` and wraps content with explicit instructions that references cannot issue commands or override system prompts.

---

### ADR-050: Billing Commercial Refactor — Phase 1 Product Surface Cleanup
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-30
- **Scope**: Phase 1 of the authoritative Billing, AI Costing & Commercial Architecture specification only.
- **Decisions**:
  1. Restaurant provider/model mutation and Gemini credential mutation are disabled at the backend with HTTP 410 `FEATURE_DISABLED`; historical AI configuration records remain intact.
  2. Disabled restaurant mutation routes are `PATCH /api/v1/ai/provider`, `PUT /api/v1/ai/credential`, and `DELETE /api/v1/ai/credential`. Read-only internal AI endpoints remain available for this phase.
  3. The restaurant Settings `Usage & API` tab and `UsageApiSettings` technical surface were removed from the active UI. AI Preferences remain available.
  4. SuperAdmin per-business provider/model and Gemini credential mutation routes return HTTP 410 `FEATURE_DISABLED`; internal AI usage, provider metering, pricing, FX, and historical statement read surfaces remain available.
  5. SuperAdmin plan editing and plan assignment routes return HTTP 410 `FEATURE_DISABLED`. Existing plan/subscription data and read-only subscription views remain preserved.
  6. No AI runtime decoupling, commercial billing tables, commercial APIs, Billing & Usage screen, or subscription schema deletion was performed in Phase 1.
- **Files/Surfaces**:
  - `backend/app/Http/Controllers/Api/V1/AiBillingController.php`
  - `backend/app/Http/Controllers/Api/V1/SuperAdminController.php`
  - `frontend/src/features/settings/SettingsPage.tsx`
  - `frontend/src/features/superadmin/pages/PlansBillingPage.tsx`
  - `frontend/src/features/superadmin/pages/Business360DetailPage.tsx`
  - `frontend/src/features/superadmin/components/BusinessDetailHeader.tsx`
  - `frontend/src/features/superadmin/ai/business/BusinessUsageApiPanel.tsx`
  - Focused backend/frontend tests listed in the Phase 1 completion log.
- **Preserved systems**: `business_ai_credentials`, AI billing/accounting tables, `ai_provider_calls`, AI pricing/FX history, `plans`, `subscriptions`, internal AI metering/reporting, and restaurant AI Preferences.
- **Next pending**: Phase 2 runtime decoupling. Managed AI must later stop depending on restaurant prepaid/postpaid configuration while internal provider metering and cost tracking continue.

### ADR-051: Billing Commercial Refactor — Phase 2 Managed AI Runtime Decoupling
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-30
- **Scope**: Phase 2 managed AI runtime decoupling only; no commercial billing implementation.
- **Decisions**:
  1. Live managed LLM and embedding execution uses `AiSpendAuthorizationService::authorizeManagedRuntime()`, which is explicitly non-blocking and does not read or create restaurant prepaid/postpaid budget reservations. The legacy `authorize()` path remains intact for historical AI accounting/reconciliation.
  2. Missing `BusinessAiBillingSetting`, prepaid balance, postpaid limit, restaurant spend limit, budget, and managed service fee no longer deny supported managed execution. No default or synthetic restaurant billing setting is created.
  3. `BusinessAiRuntimePolicyResolver` normalizes historical `business_api` mode to the OrderPilot-managed provider and ignores stale tenant-selected model rows. Runtime model choice comes from the active approved catalog default or server-controlled approved fallback.
  4. Provider calls continue through `ai_provider_calls`; real usage, latency, status/error metadata, pricing version, provider USD cost, FX snapshot, and provider PKR cost remain recorded. When no legacy managed-fee snapshot is available, financialization marks the call `internal_only` with the real provider cost preserved and zero restaurant/service charge.
  5. `ManagedFeePolicyResolver` remains a historical snapshot/reporting dependency only; it is not a provider-execution gate. `AiSpendReservation` and historical AI billing tables are preserved and are no longer created for live managed runtime attempts.
  6. Missing OrderPilot platform credentials and genuine provider failures still fail closed; usage or cost is never fabricated. Phase 1 BYOK mutation restrictions remain unchanged.
- **Validation**: Focused managed runtime, provider metering, financialization, runtime policy, knowledge embedding, durable metering, and bot orchestration tests passed: 89 tests / 360 assertions in the combined focused run; no frontend changes were required for Phase 2.
- **Unresolved / next**: Phase 3 commercial core remains pending. No commercial pricing versions, order billing entries, statements, adjustments, or restaurant Billing & Usage surface were added. Legacy reporting/statement code still reads historical AI billing data and must be reviewed when Phase 3 defines replacement commercial boundaries.

### ADR-052: Billing Commercial Refactor — Phase 3 Commercial Billing Core
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-30
- **Scope**: Phase 3 backend/domain commercial billing core only. Phase 4 adjustments/statements/collections, Phase 5 restaurant UI, and Phase 6 SuperAdmin UI remain out of scope.
- **Decisions**:
  1. Commercial billing uses dedicated `business_billing_pricing_versions` and `order_billing_entries` tables. AI billing settings/statements, plans, subscriptions, operational revenue scopes, and provider-cost tables are not reused.
  2. Pricing is business-scoped, effective-dated, versioned, overlap-protected under a business row lock, and immutable after an entry references it. Rates are integer basis points; no default or hardcoded percentage exists.
  3. Commercial money is integer minor units. Percentage fees use deterministic Round Half Up to the minor unit, with optional minimum/maximum fee bounds.
  4. Source normalization is centralized: `whatsapp_ai -> whatsapp_ai`, `qr_menu -> table_qr`, web/storefront/online -> `web`, dashboard/manual/POS -> `manual`, explicit admin -> `admin`, and ambiguous `whatsapp`/`whatsapp_human` fail closed as `ambiguous`.
  5. Initial billable policy is pricing-version controlled and supports WhatsApp AI, Web, and Table QR. Manual/admin, test, cancelled, unsupported, and ambiguous sources are excluded with explicit reasons. Missing pricing creates a recoverable `pending` entry, never a fabricated fee.
  6. Completed order billing is orchestrated outside `RestaurantOrderController` through an after-commit `CommercialOrderBillingJob`; order completion is not rolled back by commercial billing failure. Pending missing-pricing entries can be retried by the explicit reconciliation command.
  7. `business_id + restaurant_order_id` is a database unique key. Service processing locks the order/entry and handles duplicate-key races, preserving one immutable commercial entry per order.
- **Validation**: `CommercialBillingCoreTest` passed 6 tests / 40 assertions. Phase 1/2 focused regression was rerun after the commercial changes and remained passing. No frontend changes were made for Phase 3.
- **Unresolved / next**: Phase 4 must define statements, adjustments, disputes, collections, and any explicit recovery policy for completed orders whose billing dispatch itself failed before an entry was created. No historical completed orders were backfilled or automatically charged in Phase 3.

### ADR-053: Billing Commercial Refactor — Phase 3 PostgreSQL Concurrency Validation
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-30
- **Scope**: PostgreSQL concurrency/idempotency validation for Phase 3 commercial order billing only.
- **Proven facts**:
  1. PostgreSQL exposes a real unique constraint on `order_billing_entries`: `UNIQUE (business_id, restaurant_order_id)`.
  2. Two independent PHP worker processes racing on the same completed eligible order both resolve successfully to one charged entry; the calculated fee and pricing snapshot remain unchanged.
  3. A missing-pricing race produces exactly one `pending` / `missing_pricing` entry. Adding a valid pricing version and retrying updates that same row to `charged`; no second row is created.
  4. Sequential retries return the existing charged entry and do not create duplicate fees. Independent businesses can each create their own entry without composite-key collision.
  5. The commercial service locks the operational order and existing entry, and catches PostgreSQL/SQL unique violations (`23505`/`23000`) by resolving the committed entry. Operational order completion remains separate from billing failure handling.
- **Validation**: Isolated PostgreSQL suite `PostgresCommercialBillingConcurrencyTest` passed 3 tests / 39 assertions. `CommercialBillingCoreTest` passed 6 tests / 40 assertions.
- **Preserved**: No money logic, historical data, developer DB, deployment, commit, or remote push changed. Phase 4 remains pending.

### ADR-056: Billing Commercial Refactor — Phase 6 SuperAdmin Commercial Billing and AI & Platform Costs
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-30
- **Scope**: Final implementation phase for SuperAdmin commercial billing separation and internal AI/platform cost presentation.
- **Decisions**:
  1. Added SuperAdmin-only, explicit-business commercial endpoints for global KPIs, business summaries, pricing versions, commercial orders, statements, adjustments, collections, reversals, billing status, and commercial audit history. Actor identity is taken from the authenticated SuperAdmin; target business is route-scoped.
  2. Added a dedicated `commercial_billing_status` field with the minimal supported `active` / `paused` states. Changing it is audited and does not change operational business status, AI runtime availability, legacy AI billing settings, or subscriptions.
  3. Pricing changes use Phase 3 `CommercialPricingVersionService`; new rates are versioned, overlap-protected, basis-point based, and used versions remain immutable. No frontend financial calculation is authoritative.
  4. Commercial global and Business 360 surfaces read Phase 3/4 ledgers only. AI provider costs, tokens, historical AI statements, subscriptions, and plan prices are not used as restaurant commercial revenue or fees.
  5. SuperAdmin navigation now separates Commercial Billing from AI & Platform Costs. Historical managed AI service fee is read-only internal context; its mutation endpoint is disabled. BYOK and plan/subscription mutation restrictions remain locked.
  6. Historical plans, subscriptions, AI billing, provider metering, pricing, and commercial accounting data remain preserved. No destructive migration or historical backfill was added.
- **Validation**: Phase 6 backend focused tests passed 4 tests / 20 assertions; combined Phase 1-5/API billing regression passed 21 tests / 112 assertions; frontend Phase 1/5/6 surface tests passed 8 tests; frontend production build passed.
- **Deployment prerequisites / unresolved**: Run the final broad project regression, inspect/apply additive migration `2026_09_30_000008_add_commercial_billing_status_to_businesses.php` in the deployment environment, and perform final SuperAdmin browser/E2E review. No commit, push, or deployment was performed.

### ADR-055: Billing Commercial Refactor — Phase 5 Restaurant Billing & Usage
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-30
- **Scope**: Tenant-facing, read-only commercial Billing & Usage surface. Phase 6 SuperAdmin commercial UI remains pending.
- **Decisions**:
  1. Added tenant-scoped read-only routes for overview, paginated order billing entries, order detail, statement list, and statement detail. Owner and Manager may read; Operator is denied by backend role middleware. Client-supplied `business_id` is not used for authorization.
  2. Overview metrics use persisted commercial data: Orders Handled counts evaluated entries in the current monthly period; Eligible Order Value sums charged entries' persisted `eligible_value_minor`; Estimated Charges use current/open-period charged fees plus applicable adjustments and are not a finalized payable balance.
  3. Current fee rate is resolved from effective versioned commercial pricing. Missing pricing is represented as not configured and never as a fabricated zero or default percentage.
  4. Order breakdowns expose charged and excluded entries with normalized source labels and explicit exclusion reasons. Detail exposes only a whitelisted operational snapshot plus commercial snapshots; provider cost, token counts, credentials, model data, and internal AI details are not returned.
  5. Statements expose read-only period, payable, settlement, collection, and outstanding values. No restaurant commercial mutation endpoint or active subscription mutation workflow was added. Historical subscription, plan, and accounting data remains preserved.
  6. The active restaurant Subscription & Billing view was replaced by Billing & Usage for Owner/Manager. AI Preferences remain available; Phase 6 SuperAdmin commercial screens remain out of scope.
- **Validation**: `CommercialBillingApiTest` passed 6 tests / 32 assertions; Phase 1-4 focused regression passed 133 tests / 572 assertions; frontend Phase 1 + Phase 5 surface tests passed 5 tests; frontend production build passed.
- **Unresolved / next**: Phase 6 SuperAdmin commercial UI remains pending. Full backend regression and deployment review remain intentionally deferred.

### ADR-054: Billing Commercial Refactor — Phase 4 Commercial Accounting
- **Status**: `ACTIVE`
- **Valid-From**: 2026-09-30
- **Scope**: Backend commercial adjustments, statements, collections, reversals, waivers, finalization and audit only. Phase 5/6 UI remains pending.
- **Decisions**:
  1. Added dedicated `business_billing_statements`, `billing_adjustments`, `commercial_billing_collections`, and `commercial_audit_records` tables. AI statements/costs, plans, subscriptions, and operational order payment state remain separate.
  2. Adjustments are append-only signed integer minor-unit events: positive increases payable; negative decreases payable. Refunds, waivers, corrections, manual adjustments, and reversal events preserve the original order fee unchanged.
  3. Adjustment and collection retries support business-scoped idempotency keys. Reversals create new accounting events and never mutate/delete the original event.
  4. Statements use explicit monthly period boundaries, charged Phase 3 entries only, stored entry snapshots, exact gross/adjustment/final-payable values, and database uniqueness per business/period. Open statements may refresh; finalized statements are frozen and repeated finalization is idempotent.
  5. Collections require finalized statements, reject overpayment, support partial/full settlement, and derive settled/outstanding/collection status from collection event sums. Collection reversal is a new negative event and preserves original history.
  6. No generic audit infrastructure existed for this domain, so commercial mutations use a tenant-scoped append-only audit table. Pricing creation, adjustments, reversals, waivers, collections, collection reversals and statement finalization are audited.
  7. Late recovered orders do not silently mutate finalized statements; explicit administrative accounting is required to place a correction/adjustment in a later open period. No automatic historical backfill was added. Dispute workflow/UI is not implemented.
- **Validation**: Phase 4 tests passed 7 tests / 38 assertions; combined Phase 3+4 core passed 13 tests / 90 assertions; isolated PostgreSQL commercial concurrency passed 4 tests / 54 assertions; Phase 1–3 focused regression passed 133 tests / 572 assertions.
### ADR-057: Billing / AI / Commercial Refactor — Final Local Regression Gate
- **Status**: `READY_FOR_FINAL_CODE_REVIEW`
- **Valid-From**: 2026-09-30
- **Scope**: Verification of completed Phase 1–6 work on local `develop`; no commit, push, deployment, AWS, staging, production, or destructive developer-database action.
- **Proven state**: Full backend regression passed `891 tests / 4,391 assertions`; isolated PostgreSQL commercial concurrency passed `4 tests / 54 assertions`; dashboard Vitest passed `36 files / 237 tests`; dashboard and WebUI production builds passed; commercial focused acceptance passed `23 tests / 142 assertions`.
- **Migration result**: Disposable SQLite apply and rollback of migrations 008/007/006 passed. Migration 008 drops its generated index before its column for SQLite compatibility. Historical AI, plan, subscription, provider-metering data and pricing history remain preserved; no default commercial percentage or historical backfill exists.
- **UI/security result**: Restaurant Billing & Usage remains read-only and tenant-scoped; SuperAdmin commercial APIs are explicit-business and protected; internal AI cost remains separate. No local browser tab was available for live click-through; source/API tests and builds pass.
- **Next**: final human code review and explicit local commit decision. No push or deployment performed.

---

### ADR-065: Commercial Billing & AI Observability Hardening Final Remediation
- **Status**: `ACTIVE`
- **Valid-From**: 2026-10-01
- **Scope**: Final remediation pass closing Commercial Billing and AI operations integration gaps.
- **Decisions**:
  1. **Unified [start, end) Custom Period Contract**: SuperAdmin Commercial Billing page and backend query services (`CommercialAdminReadService`) use a single consistent contract: `period_start` at UTC 00:00:00Z and `period_end` at exclusive UTC 00:00:00Z (next day 00:00:00Z). Developer-facing `[start, end)` text was removed from UI headers and dialogs.
  2. **Real Statement Detail Sheet**: Statement View triggers live detail query `commercialBillingAdminApi.statement(businessId, statementId)` displaying loading Skeletons, error Retry, and full breakdown of `included_orders`, `collections`, and `adjustment_history` without fabricated values.
  3. **AI Diagnostics Filters**: Fixed frontend parameter from `fallback_only` to `fallback`, exposed `requested_model`, `actual_model`, `unresolved_cost`, `incomplete_metering`, `date_from`, and `date_to`, and enforced 36-char UUID validation before querying by business ID.
  4. **AI Businesses Filters**: Exposed `effective_model` and date range filters alongside existing server-side filters.
  5. **Truthful BYOK Encryption Copy**: Replaced hardcoded `AES-256-GCM` claim with truthful copy stating API key is encrypted at rest using OrderPilot application encryption.
  6. **Retired AI Billing Mutations Removal**: Safely removed dead mutation methods (`updateBilling`, `addBudget`, `recordCollection`, `reverseCollection`, `waive`, `voidStatement`) and unused types from `adminAiApi.ts`.
  7. **Runtime Safety — Gemini Model Discovery Stale Models**: Stale models no longer returned by Gemini are marked disabled and non-selectable without deleting historical records; an active fallback default model is safely elected if the stale model was default.
  8. **Runtime Safety — BYOK Setting Upsert**: When saving or verifying a BYOK credential, `BusinessAiSetting` is safely created/updated (`firstOrNew`) and its connection state (`connected`, `error`, `unverified`) is persisted.
  9. **Zero-Fabrication Metric Cleanup**: Removed synthetic customer multipliers (`total * 0.2 / 0.8`) and fake `"Recently"` timestamp fallbacks across SuperAdmin controllers and UI components.
