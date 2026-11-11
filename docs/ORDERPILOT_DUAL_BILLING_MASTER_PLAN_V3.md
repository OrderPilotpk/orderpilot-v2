# OrderPilot — Dual Billing Master Implementation Plan V3

**Financial architecture · SuperAdmin UX · Business 360 · Owner Billing · Finance · Notifications · Release gates**

| Document property | Value |
|---|---|
| Document status | **Approved scope for a specification; NOT approval to implement, commit, merge, migrate, or deploy** |
| Prepared | 28 October 2026 (Asia/Karachi) |
| Repository | `OrderPilotpk/orderpilot-v2` |
| Integration baseline | `codex/monthly-billing-on-develop` at `7adcc8bf0322eb47f64c912937bda305de784344` (snapshot, re-check before work) |
| Existing Dual Billing history | `integration/dual-billing-ai-sync` through `2212f024e4aeec5ba2a548dbfc95d998445d81f2`, included as a merge parent of baseline |
| Primary surfaces | SuperAdmin `/admin/plans`, Businesses / Business 360, Finance; restaurant Owner Settings → OrderPilot Billing |
| Master task IDs | D1.01–D1.08; D2.01–D2.09; D3.01–D3.09 |
| Governing principles | Financial truth, simple UX, PPO/Monthly isolation, backend enforcement, audit, no unapproved live actions |

> **Agent reading rule:** This document is an implementation contract and roadmap, not proof that any target feature already works. Sections marked **EXISTING** are based on source inspection and agent-reported tests; **TO IMPLEMENT** is future scope; **VERIFY** requires fresh repository/tests/environment evidence. Do not claim live deployment, CI, migrations, notifications, or business readiness from the presence of source code. If this plan conflicts with a newer explicit founder decision, stop on the affected policy and request approval rather than guessing.

---

## 01 — Executive scope and product decisions

### 1.1 Product outcome

Create **one understandable OrderPilot commercial administration experience** for two distinct billing models. SuperAdmin should be able to answer, for any restaurant:

1. Which commercial model is currently effective — **Pay Per Order (PPO)** or **Monthly Subscription**?
2. What is its exact effective contracted price/rate and immutable version?
3. Is the restaurant **operationally allowed**, **billing-due**, **under payment review**, or **restricted/suspended**, and why?
4. What was billed, what has been **actually verified as collected**, what remains outstanding, and what is overdue?
5. What is the **one next action**: verify a receipt, review an invoice, extend a trial if financially safe, change a plan, switch billing model, or investigate a hold?

The restaurant owner needs a similarly simple but narrower experience: see plan, trial/renewal, exact amount due, why a particular invoice costs what it costs, payment instructions, receipt submission/retry, and real verification status. **Owners do not edit OrderPilot's commercial terms**.

### 1.2 Locked commercial rules

| Rule | PPO | Monthly Subscription |
|---|---|---|
| Charging basis | Contracted percentage/eligible completed-order basis | Published immutable Monthly plan-version price |
| Ledger | Order billing entries, finalized weekly statements, commercial collections | Subscription invoices, payment claims, verified allocations |
| Timing | **Postpaid**; closed-week statement and due date | **Prepaid**; eligible paid period requires full verified coverage |
| Trial | Preserve existing PPO trial/onboarding policy | **14 calendar days from SuperAdmin approval**, computed in business-local timezone, persisted as UTC |
| Payment methods | Manual payment + evidence + SuperAdmin verification | Same; no automatic bank collection |
| Pending proof | Never counted as verified collected | Never counted as verified collected or prepaid coverage |
| Access | Preserve tested PPO restrictions | Trial allows service as entitled; after unpaid paid boundary, block new managed orders and AI automation; allow owner billing recovery and history |
| Historical charges | Keep existing finalized statements/allocations and amendments | Keep immutable invoices, snapshots, verifications/reversals and audit |
| Renewal | New weekly closed period | Invoice generated in advance under existing scheduler; verify payment before relevant paid coverage |

**Monthly billing policy versioning:** Historical `v1_prorated_signup_anchor` and new `v2_full_month_trial_anchor` are separate contracts. The repository configuration still defaults to **v1** as observed on the integration branch. **V2 must not be silently switched on**. Existing v1 prorated invoices remain legitimate historical facts if generated under that policy; do not rewrite them because the target future UX promises full months.

For v2, a full paid calendar month must preserve the appropriate business-local wall-clock boundary (e.g. 28 Nov 14:00 → 28 Dec 14:00), handle month-end clipping without drift, and handle late verified payment under the already implemented controlled supersession/reanchoring rule. Ambiguous/partially settled cases stop for financial review instead of inventing paid coverage.

### 1.3 Strict non-goals

- No duplicate PPO billing engine or replacement ledger.
- No self-service owner plan prices or arbitrary client-supplied billing-model mutation.
- No invented Basic/Pro price, placeholder subscriber count, fabricated plan, synthetic subscription, default paid state, or misleading revenue.
- No auto-payment gateway/automatic charges. Manual proof submission is not money verification.
- No unconditional grace access beyond the agreed free trial.
- No silent cancellation, historical debt forgiveness, retroactive billing rewrite, unapproved credit/refund, or forced staff deletion.
- No business/customer WhatsApp sender reuse for platform debt notices without explicit platform-sender approval.
- No automatic promotion to staging/production merely because CI is green.

### 1.4 Acceptance meaning

- **Code implemented:** concrete file/API/UI exists.
- **Locally tested:** exact focused test outcomes supplied.
- **CI verified:** GitHub Actions for the exact commit is green; preserve URL and SHA.
- **Staging accepted:** tested against real staging configuration, contracts and workers, with migration/backup evidence.
- **Release approved:** founder/operator explicitly authorizes rollout after the final gate.

Do **not** combine these states into a vague “done.”

---

## 02 — Repository reality, baseline, and gaps

### 2.1 Source snapshot and change discipline

At document preparation, `codex/monthly-billing-on-develop` HEAD was `7adcc8bf0322eb47f64c912937bda305de784344`, a merge commit with parents:

- `d3102823043a948af78d38e6a65bed9603da32f2` — contemporaneous `develop` history.
- `2212f024e4aeec5ba2a548dbfc95d998445d81f2` — prior Dual Billing integration history.

**VERIFY:** Newer `develop` commits appeared after this baseline. Agent must re-fetch and compare; SHA and delta in this document are historic snapshots, not eternal preconditions. This merge branch had no GitHub Actions workflow runs or PR observed at inspection; green local Codex testing was reported by user, not independently established as a CI pass for the merge commit. The earlier Dual Billing commit `2212f024` did have a successful CI run: `https://github.com/OrderPilotpk/orderpilot-v2/actions/runs/38066793917` — **not** a pass for `7adcc8b`.

**Before any feature work:** verify current branch, local HEAD, dirty files, `origin/develop`, unresolved conflicts, check runs, and any owner-approved integration plan. Preserve parallel developers' changes. A sync/merge into the feature branch requires explicit, bounded authorization and conflict tests; **never merge into or push to `develop` by default**.

### 2.2 Current implementation inventory

| Component | Current evidence | Classification / next work |
|---|---|---|
| Billing contracts and model resolver | `BusinessBillingContract`, `BillingContractResolver`, `BillingContractService` | **EXISTING**; verify timestamp isolation on newest integration |
| PPO financial engine | `Domain/CommercialBilling/*`, weekly statements, payment verification, reminders | **EXISTING**; preserve and regression-test |
| Monthly plans | `SubscriptionPlanAdminService`, version service, controllers/routes, React plan-management UI | **EXISTING**; reconcile coherent Monthly/PPO navigation |
| Monthly signup/approval | Signup & `SuperAdminController::approveBusiness` path | **EXISTING**; verify plan version selection and user-facing copy |
| Monthly invoice lifecycle | Subscription invoice/lifecycle/payment services, schedulers | **EXISTING**; verify after conflict integration and rollout |
| Financial status DTO | `MonthlyBillingStatusDto` (`FREE_TRIAL`, `UPCOMING`, `DUE`, `OVERDUE`, `AWAITING_VERIFICATION`, `PAID`, `RESTRICTED`) | **EXISTING API**; owner UI integration incomplete |
| Monthly staff quotas | `BusinessStaffSeatService::{getStaffLimit, addMember, activateMember}` | **FOUNDATION**; tenant-facing invitation/activation routes not observed in reviewed baseline |
| SuperAdmin Business 360 | `Business360DetailPage.tsx` 7 tabs + legacy Plan & Access | **EXISTING**; contextual billing actions and statuses need new UX |
| Owner billing | `BillingUsageRouter`, `MonthlyBillingSettings.tsx`, invoice/payment upload | **EXISTING**; misleading status/amount hierarchy and raw JSON must be fixed |
| Finance | PPO Finance pages + separate `MonthlyFinanceWorkspace` | **EXISTING**; needs unified reporting/navigation while retaining distinct ledgers |
| D2 trial/plan/switch controls | Canonical preview/confirm endpoints not seen in reviewed routes | **TO IMPLEMENT**, not merely UI buttons |
| Billing notification sender/outbox | PPO reminder event scheduler exists; Monthly renewal/lifecycle schedulers exist | **NOT ESTABLISHED** as true platform email/WhatsApp delivery |
| Rollout safety | `billing:backfill-contracts`, `billing:assert-contract-rollout-ready`, rollout runbook | **EXISTING TOOLS**; staging execution/approval not established |

### 2.2A Phase 1 historical deliverables — D1.01–D1.08

Phase 1 **implementation history** was reported complete and committed in the old integration branch, with passing CI at `2212f024`. It is **not** equivalent to validating a fresh merge commit, staging, or production. The item descriptions below are the V3 working categorization aligned to the delivered changes; before closing a regression, cross-check any more specific original D1.01 title or acceptance wording in the governing V2 decision record.

| ID | Delivered focus and code evidence | What Phase 2/3 must preserve or revalidate |
|---|---|---|
| **D1.01** | Financial foundation: effective PPO/Monthly contracts, strictly verified prepaid access, immutable invoice and ledger separation | An unpaid Monthly paid period cannot create managed orders/AI service; old PPO fees still function. Exact original D1.01 label: **VERIFY in Master Spec v2**. |
| **D1.02** | Versioned `v1_prorated_signup_anchor` vs `v2_full_month_trial_anchor`, correct initial invoice amount, calendar anchoring and price snapshots | New policy default-off, v1 history intact, v2 full-month precision/date boundary tests. |
| **D1.03** | Safe late-payment reanchoring and invoice supersession, atomic verified allocation, rollback and idempotent replay | No shortened paid month, no duplicate replacement, no superseded/void invoice granting access. |
| **D1.04** | `MonthlyBillingStatusDto` and `SubscriptionBillingReadService::resolveBillingStatus()`, backward-compatible overview | Consume `billing_status` from Owner UI; avoid trial/pending/due contradictions. |
| **D1.05** | Mandatory immutable manual payment proof and verification integrity | Pending proof not cash; verify/reject/reverse tenant/currency/role checks, exact allocation. |
| **D1.06** | Owner/Manager billing recovery separated from security suspension and operational financial hold | Keep recovery reachable during unpaid restriction; do not bypass global security suspension. |
| **D1.07** | Canonical versioned feature-entitlement behavior and `BusinessStaffSeatService` quota foundation | Unknown feature fail-closed; no override of unpaid/security block; real member mutations must be wired separately. |
| **D1.08** | Legacy v1 compatibility, synthetic plan/price fallback removal and broad backend regression stabilization | No fabricated Pro subscription, no GET seeding, safe truthful empty states, preserve PPO compatibility. |

**Historical evidence:** D1.03/D1.04 corrections at `32bbe68` and `f20e42c`, final D1.07/D1.08 batch at `2212f024`. The agent reported `1,751` passing backend tests (`9,674` assertions) on that earlier workstream; GitHub CI for the final commit was green. Neither test number nor CI should be attached to a newer merge without rerunning it.

### 2.3 Existing code map — inspect before editing

**Backend:**

```text
backend/app/Domain/Billing/
  BillingContractResolver.php
  BillingContractService.php
  ExistingBusinessBillingClassifier.php
backend/app/Domain/CommercialBilling/
  CommercialOrderBillingService.php
  CommercialStatementService.php
  CommercialPaymentService.php
  CommercialAdminReadService.php
  CommercialBillingReminderService.php
  ... existing PPO services (preserve)
backend/app/Domain/SubscriptionBilling/
  BusinessSubscriptionService.php
  BusinessServiceAccessPolicy.php
  BusinessStaffSeatService.php
  CalendarBillingAnchor.php
  MonthlyBillingStatusDto.php
  SubscriptionPlanAdminService.php
  SubscriptionPlanVersionService.php
  SubscriptionInvoiceService.php
  SubscriptionLifecycleService.php
  SubscriptionPaymentService.php
  SubscriptionBillingReadService.php
  SubscriptionPaymentProofStorageService.php
  SubscriptionAuditService.php
backend/app/Http/Controllers/Api/V1/
  SubscriptionBillingAdminController.php
  SubscriptionBillingController.php
  SubscriptionController.php
  SuperAdminController.php
  CommercialBillingAdminController.php
backend/routes/api.php
backend/routes/console.php
backend/config/subscription_billing.php
```

**Frontend:**

```text
frontend/src/features/superadmin/pages/
  PlansBillingPage.tsx
  Business360DetailPage.tsx
  BusinessesListPage.tsx
  FinancePage.tsx
frontend/src/features/superadmin/finance/
  FinanceOverview.tsx
  FinanceRestaurantBilling.tsx
  FinancePayments.tsx
  MonthlyFinanceWorkspace.tsx
  MonthlyPaymentsWorkspace.tsx
frontend/src/features/superadmin/api/subscriptionBillingAdminApi.ts
frontend/src/features/settings/components/
  BillingUsageRouter.tsx
  MonthlyBillingSettings.tsx
  BillingUsageSettings.tsx
frontend/src/api/subscription-billing.api.ts
frontend/src/features/auth/SignupPage.tsx
```

**Status-mapping issue verified:** `SubscriptionBillingReadService::tenantOverview()` already returns `billing_status`, but the reviewed `SubscriptionBillingOverview` TypeScript interface does not declare that nested field, while `MonthlyBillingSettings.tsx` still renders generic `outstanding_minor`, legacy trial status, and raw invoice snapshot. This is **not** a new backend status-engine task; it is an explicit frontend integration contract (D2.06).

### 2.4 Screenshot observations that drive the scope

**SuperAdmin — Business 360 / Guru Dhaba (user-provided October 2026 screenshot):** “Trial Active” + legacy “Business Plan” badge without an authoritative billing-model badge; PPO-oriented `OrderPilot Billing Summary`; fragmented actions; `Last Active: Invalid Date`; dense zero-data performance cards. No need to rebuild all seven tabs.

**Owner — OrderPilot Billing (user-provided October 2026 screenshots):** “Trial active” alongside “Operational access restricted / MONTHLY PAYMENT REQUIRED”; a historical Basic plan at PKR 4,999/month with invoice PKR 2,629 for 24 Oct–10 Nov; raw `plan_snapshot` JSON shown in the invoice drawer; confusing “Outstanding” during trial/at invoice issuance; generic submit-payment action. The invoice snapshot explicitly contained a v1 proration policy; **do not treat PKR 2,629 as automatically wrong or overwrite it**. Present truthful period, effective policy and explanation.

**Privacy rule:** Do not copy screenshot personal emails, phone numbers, account UUIDs or payment proofs into fixtures, reports or mock screenshots. Use anonymized test business and synthetic data.

---

## 03 — Authoritative financial and technical architecture

### 3.1 System boundaries

```text
SuperAdmin React UI                     Owner Settings → OrderPilot Billing
  Plans & Pricing / Business 360         Contract-based BillingUsageRouter
  Finance & Payment Review                        |
             |                                    |
             +------------ Laravel API ----------+
                       Auth / RBAC / tenant scope
                       validation / preview / confirm
                       audit / transaction / idempotency
                                  |
               +------------------+---------------------+
               |                                        |
      Effective Billing Contract Resolver (business + event time)
               |                                        |
      PPO Commercial Billing                     Monthly Subscription
      pricing versions + order events            immutable plan versions
      weekly statements + manual collections     trial + invoices + proofs
      independent financial ledger               verified allocations + lifecycle
               |                                        |
               +------------------+---------------------+
                                  |
                     Unified READ-ONLY finance projection
                     All / PPO / Monthly; currency-specific
                                  |
                    Billing events → outbox → channel jobs
                    (Phase 3, after-commit; no finance writes)
```

**Invariant:** At any effective timestamp a restaurant has **at most one valid commercial billing contract**. No charge under an inactive model for events at or after the cutoff. Historical liabilities may remain payable in both ledgers after a switch, but **current model is unique**.

### 3.2 Logical database entities

| Responsibility | Canonical source | Immutable or safety expectation |
|---|---|---|
| Effective billing model | `business_billing_contracts` | Non-overlapping periods, event-time attribution |
| PPO commercial pricing | Existing pricing versions and policy | Immutable historical pricing snapshots / policy versions |
| PPO usage | `order_billing_entries` | Eligible completed orders only; no duplicate fee event |
| PPO statement | `business_billing_statements` + membership | Finalized closed-week snapshots immutable |
| PPO payment | Existing commercial payment/collection/allocation records | Verified cash only, audited reversal |
| Monthly plan | `plans` identity + `subscription_plan_versions` | Price, currency, staff and feature version immutable |
| Monthly subscriber | `business_subscriptions` | Plan version assignment, trial, period, policy version |
| Monthly invoice | `subscription_invoices` | Frozen amount, due date, period, account and plan snapshots; narrow audited supersession only |
| Monthly payment | `subscription_payments`, `subscription_payment_proofs`, `subscription_payment_allocations` | Proof private; exact verified allocations; reversals retained |
| Billing audit | `subscription_audit_records` and relevant commercial audit | Actor, reason, before/after, timestamps, object IDs |
| Notifications (Phase 3) | New or reused auditable outbox / attempts | Dedupe, delivery state, no assumed delivery |

Before a migration, verify **actual table and model names** on the target HEAD; this is a logical mapping, not permission to create duplicate schemas.

### 3.3 Money and time rules

- Financial amounts: **integer minor units** (PKR 4,999.00 = `499900`); currency explicitly stored; format human amounts only at UI boundary.
- Billed: finalized invoice or statement. **Collected: verified settled allocations net of reversals**. Pending proof is not revenue.
- Outstanding: finalized claim less valid settlements; superseded/void/invalid invoice never resurrects paid coverage merely because outstanding equals zero.
- Overdue: valid outstanding after `due_at`. Upcoming trial invoice may be already billed but has `due_today_minor = 0` before the due instant.
- Store UTC instants, render in business timezone, define inclusive/exclusive boundaries exactly (e.g. coverage `[period_start, period_end)`).
- No auto-FX addition; aggregate by currency or present clearly separated currency figures.
- Historical periods use the **pinned policy version** and immutable invoice terms; do not infer a contract's policy from global current config.
- Scheduler lateness never grants unverified access; enforce eligibility synchronously at order/AI entry points.

### 3.4 Three independent status dimensions

**Never use a single badge to represent three different facts.**

1. **Commercial identity:** PPO, Monthly, Unclassified/Conflict.
2. **Lifecycle/financial status:** trialing, upcoming, due, overdue, pending verification, paid, cancelled; show dates and amounts.
3. **Operational capability/access:** allowed, blocked for payment, operational hold, global security suspension; new managed orders and AI may differ based on entitlements.

An active trial *can* coexist with a genuine global security suspension, but must not be displayed as “monthly payment required” without matching authoritative financial evidence. When source facts conflict (e.g. `trial_ends_at` before now but stored subscription says trialing), UI must not guess; backend should reconcile or return an actionable data/state error; preserve billing recovery and log diagnostic evidence without PII.

### 3.5 Canonical billing status read contract

`SubscriptionBillingReadService::tenantOverview()` already exposes:

```text
billing_model
subscription
billing_status:
  state, state_label, is_restricted
  billed_minor, collected_minor, outstanding_minor
  due_today_minor, upcoming_minor, currency
  paid_through_at, next_payment_due_at, trial_ends_at
  breakdown, current_invoice, pending_payment, policy_version
next_payment_due_at, currency, outstanding_minor, outstanding_balances
access: new_managed_orders_allowed, ai_automation_allowed, restriction_reason
payment_submission: eligible, reason_code
```

**Design policy:** Keep backend authoritative; update frontend TypeScript interfaces, consuming components and tests. Use `billing_status.due_today_minor` for “Due now”, `billing_status.upcoming_minor` for future requests, and `access` for actual operational capability. Avoid showing a pending transfer as collected. Do not remove legacy envelope fields until dependent clients have been safely migrated and tests pass.

### 3.6 API contracts and mutation invariants

**Existing read/mutation examples** (confirmed in `backend/routes/api.php`, under SuperAdmin auth):

```text
GET  /api/v1/superadmin/subscription-billing/overview
GET  /api/v1/superadmin/subscription-billing/businesses
GET  /api/v1/superadmin/subscription-billing/businesses/{business}
GET  /api/v1/superadmin/subscription-billing/plans
POST /api/v1/superadmin/subscription-billing/plans
POST /api/v1/superadmin/subscription-billing/plans/{plan}/versions
POST /api/v1/superadmin/subscription-billing/plans/{plan}/publish
POST /api/v1/superadmin/subscription-billing/plans/{plan}/unpublish
POST /api/v1/superadmin/subscription-billing/plans/{plan}/archive
GET  /api/v1/superadmin/subscription-billing/payments
POST /api/v1/superadmin/subscription-billing/payments/{payment}/verify
POST /api/v1/superadmin/subscription-billing/payments/{payment}/reject
POST /api/v1/superadmin/subscription-billing/payments/{payment}/reverse
```

**Proposed endpoint shapes — TO DESIGN, NOT CLAIMED TO EXIST:**

```text
POST /api/v1/superadmin/businesses/{business}/monthly-trial/preview
POST /api/v1/superadmin/businesses/{business}/monthly-trial/extend
POST /api/v1/superadmin/businesses/{business}/monthly-plan-change/preview
POST /api/v1/superadmin/businesses/{business}/monthly-plan-change/schedule
POST /api/v1/superadmin/businesses/{business}/billing-model-switch/preview
POST /api/v1/superadmin/businesses/{business}/billing-model-switch/schedule
POST /api/v1/superadmin/businesses/{business}/operational-hold/preview
POST /api/v1/superadmin/businesses/{business}/operational-hold/confirm
GET  /api/v1/superadmin/businesses/{business}/commercial-audit
```

The agent must inventory the exact existing routes/services and avoid duplicate mutation endpoints. Choose final names consistent with repository conventions, document them and update typed API clients and tests.

**Every financial mutation:** server-side SuperAdmin RBAC; target restaurant/tenant authorization; required human reason; immutable current-state/version token; idempotency key and unique transaction intent; validation of present and future contracts/invoices; row locking with transaction; deterministic conflict/exception codes; append-only audit; server-confirmed UI refresh. A `preview` does **not** reserve state indefinitely — `confirm` must revalidate it. No optimistic “Success” before the backend commits.

### 3.7 Feature entitlements and staff seats

- Resolve feature eligibility from effective contract, immutable Monthly plan version, supported key registry and authorized audited overrides, then apply non-bypassable security/financial restrictions.
- Unknown feature keys fail closed. UI listing features is not enforcement; validate API and worker call sites.
- PPO retains its own explicit entitlement behavior; never silently apply Monthly seat ceilings to PPO.
- Monthly staff quota: count active seats and relevant pending invitations under defined policy. Add/activate/invite must use atomic service path with business lock; downgrades preserve active users but prevent new seats until compliant. Initial owner creation must remain possible.
- Staff-management routes are **not proven to exist** in the reviewed baseline; do not call quota enforcement “fully wired” until tested end-to-end.

---

## 04 — SuperAdmin information architecture and design system

### 4.1 Target navigation (no duplicate systems)

```text
SuperAdmin
├── Dashboard
├── Businesses
│   ├── Business list (model/status/next action filters)
│   └── Business 360 (7 existing tabs)
│       ├── Overview
│       ├── Users
│       ├── WhatsApp
│       ├── AI & Knowledge
│       ├── Billing & Access      ← rename existing Plan & Access
│       ├── Activity
│       └── Settings
├── Plans & Pricing
│   ├── Monthly Plans             ← canonical plan versions
│   └── Pay Per Order             ← existing PPO pricing/policies
├── Finance
│   ├── Overview                 ← All | PPO | Monthly model filter
│   ├── Restaurant Billing       ← model-specific detail
│   ├── Payments                 ← unified review queue, isolated mutations
│   ├── Costs
│   └── Setup
├── WhatsApp
├── AI Monitoring
├── Activity Logs
└── Settings
```

**Existing screenshot sidebar labels** such as `Plans`, `Finance`, and `Businesses` may remain where navigation compatibility matters; show `Plans & Pricing` in page title or consolidated nav if it is low-risk. Preserve route deep links and tests. Avoid splitting Monthly Plans into both Plans and Finance as competing edit destinations.

### 4.2 UI requirements

- **OrderPilot visual system:** existing navy/green, clean neutral surfaces, shadcn/Tailwind conventions, understated badges, consistent 12–16px base copy and meaningful semantic colors. Never use bright warning panels for informational status.
- **Hierarchy:** one descriptive page heading, one short subheading, top status and next action, up to four primary financial KPI cards, detailed lists below. Don't give every zero equal visual priority.
- **States:** loading skeleton, failed/retry, empty/unconfigured, no permission, stale preview, confirmation pending, success from confirmed server record, expired operation, restricted billing recovery.
- **Accessibility:** keyboard actions and drawer focus management, visible button labels, contrast, status not color-only, accessible form errors and confirmation affordances.
- **Responsiveness:** desktop grid, 2-column tablet, 1-column phone, readable horizontally scrollable tables, persistent accessible primary action without overlapping screen content.
- **Dates:** business-local readable date and time, explicit timezone where boundary-sensitive; invalid/missing date renders `Not available`, never `Invalid Date`.
- **Money:** `PKR 4,999` in UI; currency code always present for mixed-currency contexts; finance totals include accounting basis and date range.
- **Identity:** truncate long emails/UUIDs carefully, reveal/copy with accessible button; do not place private info into public analytics/telemetry.
- **Auditing:** show human-readable summaries; raw JSON only in explicitly labelled advanced SuperAdmin audit view, not Owner invoice drawer.

### 4.3 Navigation ownership separation

- **Plans & Pricing** = *What does OrderPilot charge?* Canonical Monthly plan configurations and PPO commission policies.
- **Business 360 → Billing & Access** = *What is this business contracted to, is it operational, and what change can an admin safely make?*
- **Finance** = *What was billed, verified collected, due, overdue, and what receipt needs review?*
- **Owner → OrderPilot Billing** = *What do I owe, by when, how do I pay, and is my payment verified?*

---

## 05 — Plans & Pricing target: D2.01

### 5.1 Monthly Plans tab

List real plan identities, effective version, status (`Draft`, `Published`, `Hidden`, `Archived`), monthly price/currency, staff-seat cap, feature summary, effective date, and **canonical subscriber count**. Start with truthful empty state, not fake Basic/Pro defaults. SuperAdmin may create two initial plans, but **no maximum-two constraint**.

Actions:

1. **Create Plan:** name/slug/description, integer-minor-unit price via validated PKR input, supported features, staff cap, availability, effective time, reason.
2. **Publish / Unpublish / Archive:** validate references; unpublish affects new selections, not prior historical subscriber contract; show human confirmation.
3. **Create New Version:** immutable new price/features/staff version with explicit effective date and impact preview. Existing subscribers do not auto-migrate when the catalog changes.
4. **View Subscribers:** businesses, pinned plan version, next covered boundary, scheduled changes and counts.
5. No direct editing of historical price/currency/feature snapshots.

**Current implementation to reuse:** `SubscriptionPlanAdminService`, `SubscriptionPlanVersionService`, `SubscriptionBillingAdminController`, `PlansBillingPage`, `CreatePlanSheet`, `PlanManagementSheet`. Audit actual API and UI behavior rather than writing replacements.

### 5.2 PPO tab

Expose the existing canonical PPO default rate, permitted ceiling, eligibility rules, effective pricing versions, per-business overrides, weekly policy and statement generation visibility. **Never duplicate fee computation** or mix PPO rates with Monthly plan cards. Deep-link per-business overrides to Business 360; financial receivables remain in Finance.

### 5.3 Plan acceptance

- Only actually published and currently effective public Monthly versions appear in signup.
- No legacy synthetic plan/price fallback or GET-triggered seeding.
- Subscriber version frozen across unrelated new catalog versions.
- PPO and Monthly screens have visibly different billing basis and period labels.
- Form invalid entries, concurrency collision, archived references, unauthorized user, and empty catalog tested.

---

## 06 — Business 360 comprehensive UX target: D2.05

**Visual baseline:** existing Guru Dhaba screenshot. Preserve current 7 tabs, overall page layout and business identity; selectively correct content/flows.

### 6.1 Header

**Before:** legacy `Trial Active` + `Business Plan` gives no reliable model/financial context, plus a large `Suspend Business` action and `More Actions` menu.

**Target:**

```text
[←]  Business Name  [Restaurant]  [PPO / Monthly]  [Lifecycle label]  [Access label]
     Business address / owner contacts (safe truncation/copy)
     [View as Business]       [More Actions ▾]

Contact / created / last-active facts — valid date or “Not available”
```

- Billing model from **effective contract**, not legacy `businesses.plan`.
- Separate lifecycle status and access decision; never mask `Restricted` under `Trial active` when financial coverage has expired.
- Security suspension requires explicit visually strong state; financial operational hold uses a separate action and recovery semantics.
- Make **destructive/global suspend** less visually dominant than the current financial next-action path, while preserving safety confirmation.
- `More Actions` shows only state-valid and authorized actions; do not present an enabled action without backend support.

### 6.2 Overview (keep restaurant operational performance)

Keep order counts/sales/AI/WhatsApp metrics relevant to restaurant operations and an **OrderPilot Billing Summary** card with the relevant model only:

**PPO:** current commission %, accrued eligible fees this week (estimate), latest finalized weekly statement, finalized due, overdue, next statement, `Open PPO Finance`.

**Monthly:** plan name/version, trial/paid-through, due today, upcoming payment, pending proof/verified status, access reason, `Open Monthly Finance` / `Review Payment`.

- Do not equate restaurant total sales with platform fee collections.
- Never reuse `Commercial fee accruals` language for a Monthly account.
- **Unclassified** business: show `Billing model needs review`, no fabricated dues/plan or simulated paid status.
- Zero-value metrics can be condensed with context; prioritize next real action.

### 6.3 Billing & Access tab (rename Plan & Access)

Arrange **four clear sections**, not a deeply nested new dashboard:

**A. Current Contract & Entitlements**
- Contract type, effective-from, plan version or PPO rate, currency, full price or commission basis, staff cap/active count, feature grid `Included in plan / Override / Effective now / Blocked reason`.
- Show pinned Monthly policy (`v1 prorated` or `v2 full month`) with explanatory copy in advanced details.

**B. Payment & Operational Status**
- Current eligible billed amount, verified collected, due now, overdue, upcoming due, paid-through, current unpaid invoice or PPO statement, proof pending status, access restriction and owner recovery link.
- Semantics must use the same canonical read sources as Owner Billing and Finance, with different permissions/scope.

**C. Manage Business**
- Monthly only: `Extend Trial` (if eligible), `Change Monthly Plan`, `Switch to PPO`, `Pause Operations` / `Resume Operations`.
- PPO only: `Manage Commission`, `View Weekly Statements`, `Switch to Monthly`, `Pause Operations` / `Resume Operations`.
- Under genuine security suspension show explicit separate security control; **resume operational hold never bypasses unpaid Monthly or security gate**.
- Each control opens preview → human reason → confirm → server readback; unsafe cases give actionable reason, not arbitrary success.

**D. Financial & Contract History**
- Chronological read-only list of model/version changes, trial extensions, holds, invoice supersessions, payment verification/rejection/reversal; actor, reason, effective date.
- `Open in Finance` deep-links for exact business and selected ledger; do not create a separate full receivables manager on this page.

### 6.4 Remaining six tabs

| Tab | Bounded adjustment |
|---|---|
| Overview | Contextual billing summary, truthful operational metrics and next action |
| Users | Staff active usage vs Monthly limit; only expose actual safe staff mutation APIs after quota wiring |
| WhatsApp | Transport connection state distinct from plan feature inclusion and paid operational entitlement |
| AI & Knowledge | `Included` vs `Operationally allowed`; warn about payment/security block without claiming the feature is unlicensed |
| Activity | Existing activity remains; billing audit filter and link to financially authoritative records |
| Settings | Preserve existing configuration, avoid duplicating billing write controls |

### 6.5 Business 360 critical test matrix

- Monthly trial account; eligible paid account; unpaid after cutoff; proof pending; payment rejected; reversed; cancelled; global security suspension; operational hold.
- PPO accrued but no finalized statement; unpaid finalized week; paid; rate override; prior debt after switching to Monthly.
- Unclassified/ambiguous contract blocks unsafe actions and never renders fictional plan or currency.
- Missing contact/last-active date displays graceful placeholders; UUID copy works; responsive layout and keyboard accessibility.
- Each preview produces timestamped before/after; stale confirmation fails safely; audit survives page refresh.

---

## 07 — Owner Billing complete UX target: D2.06

**Visual baseline:** owner `OrderPilot Billing` screenshot with Basic PKR 4,999/month, invoice PKR 2,629 for 24 Oct–10 Nov, `Trial active`/`Operational access restricted` contradiction, and JSON snapshot drawer. The figures are **historical screenshot examples, not a verified live ledger**.

### 7.1 Page hierarchy

```text
Settings → OrderPilot Billing

[Monthly subscription]        [Actual lifecycle] [Actual operations access]
Your current plan: <name> — <price> / month
<Plain-language actionable notice, only if needed>

[Due now]       [Next payment / due date]
[Trial / paid-through]     [Plan & staff usage]

[Primary contextual action: Pay invoice / Upload receipt / View payment review]

[Invoices] [Payments]
  • readable reference, period, payable, paid, outstanding, due date, status
  • short detail drawer (NO raw JSON)
```

Use *one contextual primary action*. Avoid `Submit payment` as always-on generic CTA if a valid claim is already pending, receipt is missing, due amount zero, or current invoice is superseded.

### 7.2 Owner-visible financial/status semantics

| Authoritative condition | Primary label | Financial display | Owner action |
|---|---|---|---|
| Active trial, future invoice | **Free trial** | `PKR 0 due today`; upcoming invoice amount + exact due instant | `View upcoming invoice` / optional allowed early payment |
| Future renewal while still paid | **Paid through <date>** | Next payment as upcoming, not overdue | `View renewal invoice` |
| Due invoice with no verification | **Payment due** | Due today/overdue as computed server-side | `Pay invoice / Upload receipt` |
| Past due, operationally restricted | **Service restricted — payment required** | Exact valid outstanding and date; separate access effect | `Pay / Upload proof` |
| Pending proof-backed claim | **Awaiting verification** | Pending is NOT collected; due still visible where appropriate | `View receipt`, `Retry missing proof`, review notice |
| Fully verified for covered period | **Paid** | Verified amount, invoice, `paid_through_at` | `View receipt/invoice` |
| Rejected claim | **Payment rejected** | Still outstanding; reason and correction | `Resubmit` only when safe |
| Reversed verified payment | **Payment reversed** | Reopened due; possibly restricted | `View reason / Repay` |
| Security suspended | **Account suspended** | Billing data preserved but access governed by security policy | Support/contact; do not bypass security via Billing UI |
| Missing/ambiguous billing contract | **Billing not configured** | No invented price or dues | Contact support / admin review |

**Conflict policy:** if stored subscription says `trialing` after `trial_ends_at`, do not trust the string over the actual coverage/due evidence. For the source screenshot, late October vs trial end 24 Oct and `MONTHLY_PAYMENT_REQUIRED` must never present reassuring `Trial active`. Backend should return coherent derived financial and access facts or flag a state inconsistency for admin review.

### 7.3 Existing backend status integration

Frontend `SubscriptionBillingOverview` interface and `MonthlyBillingSettings` must consume `billing_status` from `tenantOverview`. Keep backward-compatible fields during rollout, but do not use `subscription.status` alone as the page's authoritative financial status. Explicit typed fields:

```ts
// Contract sketch; inspect actual server payload and existing client API before implementation.
interface BillingStatus {
  state: 'FREE_TRIAL' | 'UPCOMING' | 'DUE' | 'OVERDUE' |
         'AWAITING_VERIFICATION' | 'PAID' | 'RESTRICTED';
  state_label: string;
  is_restricted: boolean;
  billed_minor: number;
  collected_minor: number;
  outstanding_minor: number;
  due_today_minor: number;
  upcoming_minor: number;
  currency: string;
  paid_through_at: string | null;
  next_payment_due_at: string | null;
  trial_ends_at: string | null;
  breakdown: unknown;
  current_invoice: unknown | null;
  pending_payment: unknown | null;
  policy_version: string | null;
}
```

Do not introduce a new competing frontend status calculation or trust date strings without timezone parsing and backend verification. If the backend DTO lacks necessary semantics, extend it compatibly and add domain tests.

### 7.4 Legacy partial-period invoice explanation

For the historical screenshot:

```text
Plan: Basic
Regular Monthly price: PKR 4,999
Invoice payable: PKR 2,629
Invoice covered service: 24 Oct 2026 – 10 Nov 2026
Reason: first-period proration under pinned legacy v1 policy
```

UI must distinguish **plan list price** from **frozen invoice payable**. Present plain-language reason (`Short first billing period under an earlier billing policy`) and exact period. Never silently change invoice amount/period to fit the future v2 promise. For v2 full-month invoices show full price and full-month period when policy actually applies. Do not claim new full-month terms govern existing v1 records.

### 7.5 Invoice drawer specification

Replace current `<pre>{JSON.stringify(invoice.plan_snapshot)}</pre>` in owner view with:

- Invoice number with copy action, status, issued and due timestamp.
- Total payable, verified paid, remaining outstanding — currency explicit.
- Covered service period with local date/time where relevant.
- Plan name and immutable version, ordinary monthly price, **this** invoice's frozen amount, staff limit and human-friendly included benefits derived from approved feature registry.
- If prorated, short explanation including applicable policy, cycle and why price differs.
- If superseded/void, “Replaced invoice — not payable” and link to valid replacement when authorized.
- Payment status and linked verified/pending proof workflow, without exposing private proof tokens/storage paths.
- Optional `View technical details` **only for authorized internal admin audit**, not restaurant Owner drawer.

No raw identifiers in heading where readable invoice number exists; preserve exact reference in secondary/copy action.

### 7.6 Payment and receipt UX

1. Select payable, finalized invoice or valid outstanding account state; amount and currency prefilled from server (editable only if partial payment policy explicitly allows and remains safe).
2. Show approved receiving accounts and channel instructions (bank transfer/Raast/EasyPaisa/JazzCash only when configured).
3. Submit payment intent with idempotency; upload JPEG/PNG/WebP/PDF proof under existing storage limits. Preserve pending claim ID even if upload fails.
4. If upload failed, offer **Retry receipt** against the existing claim; do not create another claim automatically.
5. Owner sees `Awaiting verification` and exact amount/reference; no paid/access success from upload alone.
6. On SuperAdmin verification, refetch status, invoice, and access. On rejection or reversal, show actionable correction and truthful due.
7. Do not create ambiguous overlapping pending submissions without explicit supported policy; explain existing pending claim clearly.

**Recovery:** restricted unpaid Monthly owner/manager can still load Billing and historical data under financial recovery rules. Operator cannot verify OrderPilot commercial payments. A global security suspension remains a separate lock.

### 7.7 Owner acceptance tests

- Trial active + future invoice → `PKR 0 due today`, price listed as upcoming, correct trial end.
- Expired trial + outstanding invoice → no false `Trial active`; clear payment-required impact.
- Valid v1 prorated invoice → frozen PKR amount and period, accurate explanation; no rewrite.
- V2 paid full-month invoice → accurate full period; late-reanchor correct paid-through.
- Pending proof → no `Paid` state, no unverified operational access.
- Missing proof → retry same claim; duplicate submission prevention.
- Rejection/reversal → precise statuses and balances after refresh.
- Superseded invoice → not payable; replacement referenced.
- Security suspension → no unsafe recovery bypass.
- Drawer has no raw `JSON.stringify(plan_snapshot)`, supports mobile, keyboard, loading/errors, formatted dates and accessible copy.

---

## 08 — Finance and payment workflows: D2.07 and D2.08

### 8.1 One finance workspace, two authoritative ledgers

Preserve Finance Overview / Restaurant Billing / Payments / Costs / Setup. Move away from the current **sixth separate `Monthly Subscriptions` main tab** as final navigation; retain safe redirect/deep-link compatibility during migration. Do not delete the existing PPO Finance capability.

Provide a `All | PPO | Monthly` filter on comparable financial screens:

- **All:** read-only combined summary with **PPO and Monthly breakdown**, grouped per currency.
- **PPO:** weekly statements, fee events, commission policies and PPO payment records.
- **Monthly:** plan/version, subscription periods, finalized invoices, pending review, verified settlements and due.

Finance **Payments** should offer one clear model-filtered review queue with model badges and model-specific detail drawers/actions. Underlying verification endpoints remain separate and never cross-allocate.

### 8.2 Financial KPI definitions

| KPI | Correct computation | Not allowed |
|---|---|---|
| Finalized Billed | Net finalized weekly PPO statements + net finalized Monthly invoices, by currency/date basis | Add PPO accrued fee again on top of finalized statement; count superseded invoices |
| Verified Collected | Verified PPO collections + verified Monthly allocations net reversals, by currency and verification date | Count submitted screenshots or pending claims |
| Outstanding | Currently valid finalized statement/invoice unpaid balance | Count void/superseded items or zero-outstanding as automatic paid coverage |
| Overdue | Valid outstanding beyond due timestamp | Treat upcoming trial invoice as overdue |
| PPO Accrued Fees | Unfinalized eligible fee entry estimate, separately labelled | Present as verified cash |
| Monthly Active Paid | Current subscriptions with verified paid coverage | Infer from plan assignment alone |
| Monthly Run Rate | Active contracted plan-price operational forecast, clearly labelled | Present as actual collected revenue |

Each financial card needs date basis (`issued`, `statement`, `due`, or `verified-at`) and currency. Restaurant sales, OrderPilot fees, and OrderPilot-collected cash are separate concepts.

### 8.3 Receipt-review workflow

Admin must see:

- Restaurant, model badge, amount and currency, method, submitted timestamp, has-proof indicator, status, invoice/statement candidates and requested allocation.
- Secure proof view (private signed access), exact allocation sum, same-business and same-currency validation, overpayment guard.
- Verify, reject with reason, reverse with reason; each action server-authorized, idempotent and audited.
- Pending claim without proof stays pending/ineligible; UI guides the restaurant to upload proof, does not silently verify.
- Processing status loading/confirmation/error and refresh after real commit.
- Model-specific overdue and risk shortcuts; one unified queue surface but no merged write transaction between PPO and Monthly ledgers.

### 8.4 Staff/team management (D2.08 sub-workstream)

- Owner/Manager-facing staff invite/create/activate endpoints only if genuinely in scope and supported by auth model, RBAC, invitation lifecycle and quota service.
- Monthly seat-consuming mutations must be routed to `BusinessStaffSeatService` with row locks, active/invite counts and downgrade semantics.
- PPO must not accidentally inherit Monthly limit; separate cross-model tests.
- If full team-management feature requires a separate product decision, deliver authoritative seat display and safe backend guard first, and mark invitation UX explicitly **not delivered**; do not advertise fake buttons.

### 8.5 Finance acceptance

- All/PPO/Monthly model filter affects cards, server query, table results and export basis consistently.
- One model's historical dues remain payable after a switch without another model's event double-charge.
- Pending/partial/rejected/reversed verification transitions are accurate.
- Paginated, date/currency/model/restaurant filtering, tenant scoping, admin-only writes, empty states and reconciliation fixtures pass.
- Backward-compatible old finance URLs redirect to correct new scope without dead links or two competing plan editors.

---

## 09 — Safe administrative mutation workflows: D2.02–D2.04 and operational holds

### 9.1 Shared preview → confirm protocol

All relevant actions require:

```text
Current canonical contract/status
           ↓
Server preview: before/after dates, price, affected financial objects,
              access effect, constraints, reason-required flag
           ↓
SuperAdmin chooses reason, confirms exact preview/version
           ↓
Server revalidates and row-locks business + relevant financial state
           ↓
Atomic write + audit + idempotent result / or safe explicit exception
           ↓
UI shows committed state; reload business, invoices and Finance data
```

**Never use client-calculated prices or dates as authority**. Preview revalidation must stop on stale invoice, payment, plan-version, contract or access state.

### 9.2 D2.02 — Extend Trial

- SuperAdmin-only; preview current trial end, requested new date, business timezone, amount due today/upcoming, access timing, first finalized invoice and associated due date.
- Extend only if financially safe under actual policy. Where a finalized invoice has frozen due/period snapshots, **do not rewrite it**; use an explicitly validated compensating replacement path only if approved and audited, otherwise return an explainable financial exception.
- Do not extend an already paid/settled interval so that coverage overlaps or cash becomes unaccounted.
- Require actor, reason, idempotency, consent of server current version and audit history; no auto extension from scheduler or owner action.
- Test active unbilled trial, finalized unpaid first invoice, paid pending/verified claims, duplicate calls, old v1, v2, and clock-boundary transitions.

### 9.3 D2.03 — Change Monthly Plan

- Default **next paid-period boundary**, no silent immediate proration/credit/refund.
- Preview old pinned version, proposed immutable version, price/currency, included features, seat cap, existing seats and over-limit impact, upcoming invoice effect.
- If upcoming finalized renewal invoice already exists, **do not mutate it in place**. Either explicitly block/defer change or implement separately authorized safe audited void/reissue with tests; no accidental double invoice.
- Current plan/features/price remain in force until scheduled effective timestamp; upcoming version must not unlock features early.
- Retain old invoices, allocations, reversals, audit and model contract consistency.
- Test upgrade, downgrade with over-limit users, version unpublished, stale preview, renewal scheduler race, already-issued invoice, idempotent replay.

### 9.4 D2.04 — PPO → Monthly switching

- Preview PPO current rate, last eligible order/event cutoff, unfinalized completed order fees, partial-week statement needs, finalized outstanding statements, and proposed Monthly version.
- Prefer a clean future cutoff; if an irregular cutoff/partial PPO week is required, stop until a tested statement closing/cutoff procedure is defined.
- Preserve PPO statements and old debts; no forgiveness, no retroactive price change.
- Monthly starts at same effective cutoff without double model coverage; trial is **not automatically restarted** on switching; new paid coverage needs verified prepaid funds unless founder approves an explicit exception.
- Scheduler and event-driven PPO accrual must use contract at **order completed_at** to avoid double billing.

### 9.5 D2.04 — Monthly → PPO switching

- Default next paid-term boundary; preview remaining prepaid coverage, outstanding invoices/claims, future renewal invoice, possible unused period and any adjustment/refund question.
- No silent forfeiture/refund/credit for immediate switch; block unsafe immediate requests pending approved policy.
- Close Monthly contract and stop future Monthly renewal at cutoff; start PPO contract/pricing at same instant.
- Preserve all old Monthly receivables/verified payments and audit, even while currently PPO.
- After cutoff, only new eligible completed orders get PPO fees. No duplicate commercial model for one event.

### 9.6 Separate operational hold vs security suspension

- **Financial/operational hold:** disable relevant operations as specified, while allowing authorized owner billing recovery; preserve invoices and debt; independent of ongoing plan assignment.
- **Security/global suspension:** hard restriction, never removed merely by paying invoice or “Resume Operations”.
- **Resume Operations:** only clears its own hold reason. Re-evaluate Monthly full verified coverage and unrelated security/role gates; cannot grant service if prepaid invoice remains unpaid.
- Require reason, actor, timestamp, before/after, and route-level tests for PPO and Monthly.
- Existing legacy `toggleBusinessStatus` behavior is not automatically the approved separate hold API; do not reuse it if it conflates structured holds and global suspensions.

---

## 10 — Signup, approvals, plan and entitlement integrity: D2.09

- On signup, display real effective/public Monthly plan versions; no fake names or prices. Persist selected exact version and business-local intended model.
- On SuperAdmin approval, validate saved intent/version has not expired, been unpublished, or changed; do not silently fall back Monthly → PPO.
- Monthly approval starts one **14-day trial**, one initial invoice and one valid contract; repeated requests are idempotent, no duplicate trial/invoice.
- PPO approval retains **its own** product policy; the `3-day` PPO legacy setting is not globally replaced with Monthly 14 days.
- An unknown/ambiguous business must remain unclassified and blocked from implicit billing activation.
- Versioned feature keys are enforced at API and worker job entry points. A hidden legacy `Business Plan` label must not grant AI or orders contrary to effective contract/paid state.
- Staff-seat permission, downgrade, cross-tenant and stale plan cases covered.
- Add responsive/mobile/keyboard tests for approval modals, Business 360 and Owner Billing.

---

## 11 — Phase 2 implementation schedule: D2.01–D2.09

**Important:** This is the approved work breakdown, NOT a statement that each task has been accepted. Existing functionality is preserved and integrated rather than rebuilt. Complete batches in order, but never bypass blocked financial prerequisites to create attractive nonfunctional UI.

| ID | Deliverable | Reuse / target | Done only when |
|---|---|---|---|
| **D2.01** | Plans & Pricing tabs | Plan admin service, `PlansBillingPage`, existing PPO policy | Monthly/PPO separated, real versions, publish/counts, no fake rows |
| **D2.02** | Trial extension | Business subscription/ invoice services, new preview/confirm | No immutable invoice rewrite, correct trial/due/access adjustment or explicit safe block |
| **D2.03** | Plan change | Immutable plan version + lifecycle/renewals | Future-boundary version change, invoice race handled, over-limit safe |
| **D2.04** | PPO ↔ Monthly switch | Contract resolver/service + both ledgers | Cutoff tested, no repeated trial, no lost/duplicate debt |
| **D2.05** | Business 360 | Existing 7-tab page and reads | Accurate header/status, model-specific Billing & Access, state-valid actions, audit |
| **D2.06** | Owner Billing | Existing billing router, status DTO, UI | Correct due/upcoming/paid status, clean invoice, receipt journey, no raw JSON |
| **D2.07** | Unified Finance | Existing PPO Finance + Monthly workspace | All/PPO/Monthly filter, verified basis, model-split detail, reconciliation |
| **D2.08** | Payments & staff | Existing payment review, staff quota service | Verified/rejected/reversed protected; seat-consuming routes enforced if implemented |
| **D2.09** | Signup and integration acceptance | Signup, approval, feature/AI, screens | Real plans, 14-day Monthly, safety, RBAC, integration UI/regression gates |

### Execution batches

**Batch A — Admin pricing and safe subscription controls (D2.01–D2.03)**  
Backend preview/confirm + focused financial tests first, then minimal React controls. Confirm v1/v2 behavior and settled invoice limits. No hand-coded fake plan.

**Batch B — Business 360 and switches (D2.04–D2.05)**  
Cutoff-safe switching + holds with tests, then Business 360 header and Billing & Access UI. Reuse existing 7 tabs, preserve operational screens.

**Batch C — Owner Billing (D2.06)**  
Canonical status DTO consumption, due/upcoming split, readable invoice drawer, proof retry/verification, mobile & screen-state tests. The provided screenshot cases are mandatory fixtures.

**Batch D — Finance, verification and seats (D2.07–D2.08)**  
Consolidate read-only Finance KPIs while preserving ledgers, build model-aware review queue, wire safe seats only where staff operations exist.

**Batch E — Cross-module validation (D2.09)**  
Signup/approval → plan → owner billing → verification → operational gating → Finance; backend and frontend regression, CI at exact integration SHA. Do not declare Phase 2 complete with only screen snapshots.

**Per-task handoff artifact:** changed-file inventory, new/changed endpoint and types, current/target UI examples, exact test command and counts, financial/permission proof, known blockers, SHA/status, and one recommended next task. Keep each agent run bounded; no massive exploratory refactor or test loops.

---

## 12 — Phase 3 automation and release plan: D3.01–D3.09

| ID | Deliverable | Requirements / acceptance |
|---|---|---|
| **D3.01** | Billing domain events + notification outbox | After-commit events, source IDs and per-recipient/channel dedupe, retries, safe state recheck |
| **D3.02** | Platform email | Verified owner/billing contact, templates, SMTP/SES equivalent config, send/failed/bounce evidence, suppression |
| **D3.03** | Platform WhatsApp billing alerts | OrderPilot sender (not tenant customer sender), approved utility template, verified opt-in, provider acknowledgements or explicit disabled state |
| **D3.04** | Trial/renewal/overdue automation | Timezone-specific reminders, invoice advance issuance, status updates, no pending-proof access, scheduler idempotency |
| **D3.05** | Data classification/backfill | DB snapshot/restore rehearsal, read-only classification, owner-approved safe PPO contract `--apply` only, retry gate |
| **D3.06** | CI/AWS/staging integration | Exact SHA green tests, migrations order, API/worker/scheduler candidate image, locks, smoke, no unauthorized sends |
| **D3.07** | Financial E2E | Closed PPO week and full Monthly 14-day trial → verified paid period → renewal → unpaid block → recovery; version switches |
| **D3.08** | Reconciliation, security & rollback | Currency-specific balance integrity, no cross-tenant, concurrency/replays, reversal, backups, operational rollback strategy |
| **D3.09** | UAT and controlled release | Founder-approved plan names/prices, end-user review, release checklist, feature flag enablement separately approved |

### 12.1 Notification lifecycle, recipients, and status

**Delivery model:** Domain write commits → event/outbox → worker claims → rechecks valid current balance/contact → provider transport → delivery status. Sender failures do **not** roll back invoices or make unpaid access active.

**PPO events:** statement `bill_ready`, pre-due, due, overdue day 3, overdue day 7, pending proof, verified/rejected/reversed; reuse existing reminder event policy, not duplicate it.

**Monthly events:** approval/trial start, trial end minus 5 days / minus 1 day, due, renewal issued (up to 5 days before), renewal reminder, unpaid restriction, overdue recovery (e.g. day 1 and day 3), proof submitted, verified, rejected, reversed, plan change, hold and model switch.

**Recipient/transport:** verified opted-in billing owner/contact; messages from OrderPilot-operated platform channels; WhatsApp approved utility templates; email sender domain health. SMS/WhatsApp only when explicitly enabled and credentials/consent proven. Never send commercial collection notices to restaurant's customer database.

**Delivery states:** queued, provider-accepted/sent, delivered, failed, skipped/suppressed, retries. “Event recorded” is not proof of delivered external notification. No secrets/receipts in logs or message URLs.

### 12.2 Migration and rollout contract

Reuse `docs/deployment/dual-billing-contract-rollout.md` on target branch. In order:

1. Staging DB snapshot and restore drill; capture current API, worker and scheduler image/task-definition IDs.
2. Additive schema migration on candidate image only under explicit staging approval; no automatic production migration.
3. `php artisan billing:backfill-contracts` **dry run**; classify active businesses and review `SAFE_PPO`, `AMBIGUOUS`, `UNCLASSIFIED` and conflicts.
4. Separate approval before `php artisan billing:backfill-contracts --apply`; apply only approved safe cases.
5. Dry run again and run `php artisan billing:assert-contract-rollout-ready`; **must exit 0**; conflict/unclassified active businesses block traffic promotion.
6. Promote same tested image in API → worker → scheduler order; verify singleton scheduler/shared locks, invoice jobs, billing routes, smoke and reconciliation.
7. Enable v2 full-month policy **only after explicit founder release decision**, separate from merging code.

**Workflow hazard:** Inspect `.github/workflows/deploy-staging.yml`: a step labelled “Assert Billing Contract Rollout Readiness” was added on the integration merge path. Verify whether the workflow only runs dry-run backfill before asserting readiness. A dry run doesn't create contracts; a `SAFE_PPO_NEEDS_BACKFILL` classification may block staging until the controlled approved `--apply` process is completed. Don't weaken the readiness gate just to make deployment green.

### 12.3 Release evidence matrix

- Exact feature commit SHA, PR and all CI jobs green on same code.
- Database snapshot + restore evidence, migration logs, classification/backfill approvals, readiness exit code.
- Existing PPO tenant E2E: eligible completed orders → closed week → finalized statement → proof → SuperAdmin verify → correct collected/outstanding.
- Monthly E2E: create/publish plan → signup → SuperAdmin approval → trial → upcoming invoice → unpaid boundary blocks → proof pending does **not** unblock → verified funds restore exact coverage → renewal, rejection and reversal.
- Business 360/Owner UX: all states, plan switching, trial changes, staff cap, mobile/accessibility, no raw JSON, no contradictory badges.
- Notification event/retry/suppression and only controlled recipient/provider send tests; delivery confirmed or accurately marked disabled.
- Finance KPIs reconciled directly to finalized source ledgers by currency and period; no duplicate revenue.
- Role matrix, tenant leakage tests, two concurrent verification attempts, stale preview and scheduler replay tests.
- Explicit signoff for migrations/backfill, external sends, v2 feature flag, merge/deployment and final monitoring/rollback.

---

## 13 — Security, financial regression and UAT acceptance matrix

### 13.1 Mandatory automated backend tests

| Scenario | Required behavior |
|---|---|
| PPO completed order before switch | Correct PPO fee once; historic event still payable |
| PPO order completed after effective switch cutoff | No new PPO fee for a Monthly-effective event |
| Same order handled twice | No duplicate billing entry/commission |
| Weekly statement generation rerun | One finalized statement and immutable membership |
| Monthly approval called twice | One contract/trial/initial invoice |
| V1 non-midnight trial | Original legacy anchored/prorated semantics preserved |
| V2 non-midnight trial and month-end/DST | Full local calendar period without shortened paid time/drift |
| Trial expires with unpaid invoice | Managed orders and AI blocked; Billing read/recovery allowed |
| Proof submitted but unverified | No verified cash, no paid access |
| Partial verification | No full-period access until required full settlement |
| Payment reversal | Correct outstanding reopens; operational policy reevaluates immediately |
| Late v2 verification after gap | Safe supersession/reanchor, one replacement, exact paid-through |
| Double verify network replay | One effective allocation/paid interval; conflicting intent rejected |
| Superseded/void invoice zero outstanding | No fake paid coverage; excluded from receivables |
| Trial extension when invoice finalized/settled | Explicit safe transition or deterministic block; no rewritten snapshots |
| Plan change after renewal invoice issued | Explicit safe defer or approved compensating transition |
| PPO ↔ Monthly model switch | No missing/double charge, preserved historic dues, no repeated trial |
| Staff downgrade above capacity | No removal; new/activated seats blocked until compliant |
| Unknown feature/overrides | Unknown denied; billing/security gate cannot be bypassed |
| Security/global suspension | Unrelated operational resume/payment does not clear security lock |
| Cross-tenant read/write/payment proof | Denied across owner/admin scopes appropriately |
| Concurrent billing mutation | Row lock/idempotent financial correctness, audit consistent |

### 13.2 Mandatory frontend / UX tests

| Screen | Acceptance |
|---|---|
| Plans & Pricing | Model tabs; draft/publish/unpublish/version; no mock financial rows; permission and stale action feedback |
| Business 360 header | Real model, lifecycle, access; invalid date fallback; copy controls |
| Business 360 Billing & Access | PPO/Monthly-specific summary and controls; preview, exception, confirmation, history |
| Owner active trial | `0 due today` with upcoming priced request; no misleading current debt |
| Owner overdue restricted | Real due, reason, next action; no contradictory `Trial active` |
| Owner v1 invoice | Actual PKR 2,629 historical example explained against PKR 4,999 list price without invented repricing |
| Owner invoice drawer | No raw JSON, meaningful plan summary, correct amount/period/verification, supersession link |
| Owner proof retry | Same claim resumed; no accidental duplicate transfer intent |
| Payment verification | Admin permission, exact allocations, reject/reverse, server-confirmed states |
| Finance | Currency-separated All/PPO/Monthly KPIs and filters, old links handled |
| Responsive | 375px mobile, tablet and desktop; keyboard/focus, errors and disabled actions |

Use user-provided screenshots as **reference for layout/problems only**. Test data must use anonymized fixture records. Do not claim screenshot is current database truth without querying staging.

### 13.3 Manual product acceptance

Run a guided founder walkthrough:

- Create and publish two arbitrary authentic Monthly plans (names/prices supplied by founder, never invented by agent); verify signup only shows those public active versions.
- Approve new Monthly restaurant; see exact 14-day trial, issue correct invoice, inspect owner summary without misleading debt.
- Submit proof, see pending, verify bank funds as SuperAdmin, observe precise paid-through and operational access after verification.
- Repeat with unpaid renewal, late payment, rejection and reversal.
- Update a future plan, switch one test business in each direction with zero lost commercial history.
- Check existing PPO business unchanged; one-week closed statement and manual verification.
- Confirm Finance explains billed vs collected vs outstanding and every number maps to source records.
- Confirm operational/security holds are visibly and functionally separate.

**Phase 2 Done:** Every D2.01–D2.09 critical behavior integrated, tests passing, actual UI walkthrough and financial edge cases accepted. **Phase 3 Done:** notifications delivered or explicitly disabled, staging migrations/backfill and runtime E2E reconciled. **Production ready:** further explicit owner approval only.

---

## 14 — Agent execution contract and work instructions

### 14.1 Prerequisites / current branch choice

1. Verify branch and HEAD before work: `git branch --show-current`, `git rev-parse HEAD`, `git status --short`, fetch relevant origin refs without destructive operations.
2. Baseline is `codex/monthly-billing-on-develop` only while this remains founder-approved. If it is outdated relative to `develop`, **do not silently switch/merge/force-push**. Propose a safe integration plan, resolve independently authorized conflicts, run focused tests and require PR CI validation.
3. Do not declare CI green based on local Codex tests. Existing CI on `2212f024` is not evidence that later merge `7adcc8b` passed.
4. Verify *current* domain models/routes/screens and test names. If structure changed after this document snapshot, update a scope-controlled implementation report rather than generating parallel duplicate components.
5. Preserve dirty files and unrelated developer edits, including `.agent/`, `.agents/`, `docs/`, scratch and files not explicitly allowlisted for a task.

### 14.2 Mandatory compact guardrails — paste into every coding task

```text
MANDATORY ORDERPILOT DUAL-BILLING GUARDRAILS
- Verify repo, authorized branch, exact HEAD, origin/develop divergence, and git status before edits; stop on unexpected mismatch or at-risk parallel changes.
- Change only task-allowlisted domain/controller/UI/test files. Reuse existing services. No fake financial data, duplicate screens, broad refactor, or unsafe scope growth.
- PPO = postpaid weekly commission. Monthly = 14-day approval-start trial then full VERIFIED prepayment; v1 history immutable and v2 currently default-off. Keep ledgers isolated.
- SuperAdmin owns commercial pricing, trial changes, plan changes, model switches, payment verification and operational holds; Owner/Manager reads/pays own account only. Respect tenant and business-time scoping.
- Use server-side validation, transactions, business row locks, immutable snapshots, idempotency, audit reasons, exact money minor units, and effective-dated contract checks.
- Unverified proof/partial cash never grants paid operational access; security suspension cannot be cleared through billing recovery or operational resume.
- Debugging: maximum three DISTINCT evidence-based attempts for a failure; stop and report blockers. Focused tests first; no repetitive full-suite test loops.
- No schema migrations/backfills, live DB/AWS writes, real email/WhatsApp sends, feature-flag activation, develop push, merge, staging/production deploy, or destructive cleanup without distinct explicit approval.
- Default: NO COMMIT, NO PUSH. Separate reviewed git-only approval required to commit/push specific changed files. Never force-push/reset/rebase user work.
- Deliver exact changed files, endpoints/DTOs, test commands/counts, financial safeguards, blockers, branch/HEAD/git status and safe next step. No fake CI or staging claims.
```

### 14.3 Bounded implementation work format

For each task, create one concise agent execution prompt with:

```text
ID + goal
Source branch and verified expected HEAD
Allowed production files/areas and focused tests
Existing services and endpoint contracts to reuse
Exact UI behavior and screen states
Business and financial invariants
Failure/exception scenarios
Acceptance criteria and test commands
Out of scope / approvals needed
No commit/push/merge/deploy unless separately authorized
Output format with actual evidence
```

Preferred rhythm: small coherent cross-layer batches (backend domain/API → UI → focused tests), source diff inspection, stop for review. Preserve all earlier completed work. Do not redo Phase 1 merely because a new V3 spec exists.

### 14.4 Scope approvals and stop conditions

**Stop and report** if a change requires: unapproved data migration, altering existing settled financial history, uncertain proration/refund/trial policy, unexpectedly missing tenant guards, existing PPO negative test regression, unreviewed worker/notification provider, major new staff invitation infrastructure, loss of a developer's concurrent modifications, CI conflicts without safe resolution, or >3 focused debugging attempts.

Separate approvals required for: scoped code implementation, changed-file commit/push, PR creation/merge, staging migrations/backfill, external messaging, activating v2 full-month default, any production deployment.

### 14.5 Required report after every D2/D3 work unit

1. **Done / Not done / Blocked** per acceptance criterion, no cosmetic-only “complete”.
2. Exact changed files with implementation reason; endpoints/DTO diffs.
3. Critical financial invariants and tested edge cases.
4. Exact test commands, actual pass/fail counts, frontend build and GitHub run URLs **only if run**.
5. Working tree and SHA, commit/push only if separately approved.
6. Risks, policy decisions needed, deployment/migration/send evidence if expressly authorized.
7. Short next recommended task.

---

## 15 — Risk register and pending founder decisions

### 15.1 Risk register

| Priority | Risk | Mitigation / owner |
|---|---|---|
| P0 | Old integration code merged without green new-branch CI | Fresh baseline synchronization, PR CI and financial regression gates |
| P0 | Billing contract readiness gate blocks staging | Explicit dry-run classification, approved safe PPO backfill and readiness before service promotion |
| P0 | v1 prorated invoice accidentally relabelled as v2 full month | Policy pinned in source, truthful Owner invoice copy, no historic amount/date mutation |
| P0 | Payment proof gets treated as collected cash / access | Verified allocation-only KPI and prepaid synchronous access enforcement |
| P0 | Model switch causes double commission or hidden debt forgiveness | Timestamp contract cutoff and both-ledger reconciliation tests |
| P0 | Trial-extension/plan-change mutates finalized invoice | Fail-closed preview, immutable snapshots, approved compensating transaction or defer |
| P1 | Business 360 legacy badge conceals effective model | Three independent commercial/lifecycle/access status dimensions |
| P1 | Owner shows wrong trial or due state | Consume canonical `billing_status`, validate date boundaries, status regression tests |
| P1 | Staff quota exists only in service | Explicit route wiring + transactional seat tests or disclose missing member APIs |
| P1 | Finance duplicates Monthly pages and misleading totals | Single Finance IA, separate ledgers, read-only unified projection |
| P1 | WhatsApp/email reminder events mistaken for delivery | Outbox, provider acknowledgement, opt-in, status and safe disabled fallbacks |

### 15.2 Values/actions requiring explicit founder approval

- Actual Monthly plan **names, PKR monthly prices, staff limits, feature inventory, public/private status and publication dates**. Existing screenshots are historical examples, not approval of those as production tariffs.
- Any future change to PPO percentages/defaults or exception policies.
- Policy for extending trial after an already finalized invoice/settled payment, if a compensating change is needed.
- Mid-period plan/model switches, credits/refunds or exceptional temporary paid access; safe default is next boundary / block.
- Production receiving accounts, billing contact rules, external email sender and platform WhatsApp sender, opt-in/templates.
- Staging DB migration/backfill window and release approval; activation of `v2_full_month_trial_anchor` is separate.

### 15.3 Truthful scope conclusion

The **source foundation** for both PPO and Monthly is substantial. The unfinished product is the cohesive **SuperAdmin commercial control plane**, clear **Business 360**, truthful **Owner Billing**, **unified Finance read experience**, genuinely delivered notifications, and fully reconciled **staging/release proof**. The solution is **integration + safe missing commands + better UX**, **not building another billing engine**.

---

## 16 — Agent quick-start for Phase 2

After repository/branch validation and explicit permission to implement:

1. Build a **Current vs Target** comparison against this document, checking current plan routes, Business 360, `billing_status` typing, Finance and missing mutations. Max one concise reconciliation pass.
2. Implement **Batch A (D2.01–D2.03)** using current services and focused safety tests. Trial extension and plan change need real backend preview/confirm before UI buttons.
3. Implement **Batch B (D2.04–D2.05)** with safe cutoff changes and revised model-aware Business 360.
4. Implement **Batch C (D2.06)** with screenshot-driven Owner Billing regressions, especially expired trial badge, v1 prorated amount, raw JSON removal and proof retry.
5. Implement **Batch D/E (D2.07–D2.09)** and only then request Phase 2 signoff.
6. Phase 3 proceeds under its own operational approvals and evidence gates.

**First safe deliverable:** one concise D2.01–D2.03 implementation report and working code on the approved feature branch, no implicit commit/merge/deployment. Do not ask agent to regenerate this master plan.

---

**End of approved-scope Master Plan V3.**
