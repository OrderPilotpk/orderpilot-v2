# OrderPilot — AI Usage, API, Budget & Billing
## Master Implementation Plan for Codex Agent

**Project:** OrderPilot  
**Source to work from:** latest uploaded `orderpilot-new(2).zip`  
**Goal:** Add business-level Gemini API configuration, exact usage metering, budgets, managed API service fee, prepaid/postpaid handling, alerts, statements, and clean owner/admin UI without making the existing dashboard congested.

---

# 0. NON-NEGOTIABLE RULES FOR THE AGENT

Read this entire file before changing code.

1. **Work one phase at a time.**
2. After finishing each phase, **STOP** and report:
   - files changed,
   - migrations added,
   - routes/endpoints added,
   - tests run,
   - screenshots/UI state if applicable,
   - known issues,
   - what the next phase will do.
3. **Do not start the next phase until the user explicitly approves it.**
4. **Do not deploy or push live.** Local/repository changes only unless explicitly told otherwise.
5. Do not redesign the whole product. Reuse the current OrderPilot components, spacing, typography, card styles, sidebar, colors and interaction patterns.
6. Do not introduce extra sidebar items unless this document explicitly says so.
7. Do not remove or rename existing working features.
8. New database migrations must be additive and reversible.
9. API keys must never be stored in plain text, returned unmasked to the frontend, or written to logs.
10. Billing numbers must never be calculated from conversation/order counts. Billing must come from **actual provider usage metadata + effective pricing + FX snapshot + applicable managed service fee**.
11. Keep code tenant-safe. Every business-scoped read/write must be protected by the existing tenant/business membership system.
12. Super Admin actions must use `EnsureSuperAdmin` and existing admin patterns.
13. Use the current OrderPilot design tokens. Important current theme values include:
    - primary green: `#16A34A`
    - primary hover: `#15803D`
    - primary light: `#DCFCE7`
    - navy: `#081D2A`
    - background: `#F8FAF9`
    - white cards
    - subtle gray borders
    - Inter/system sans typography
    - rounded `xl/2xl` cards and subtle shadows
14. Never hard-code current Gemini prices into runtime business logic. Pricing must come from versioned database records.
15. Never assume `requested_model` is the model that actually answered. Persist the actual provider-reported model/version when available.

---

# 1. PRODUCT DECISIONS — LOCK THESE

## 1.1 Owner Settings gets a NEW tab

The current Settings page already contains:

- Business Profile
- Table QR Ordering
- WhatsApp
- Payments
- AI Preferences
- Account
- Subscription & Billing

Add exactly one new tab:

> **Usage & API**

Recommended placement:

`AI Preferences → Usage & API → Account`

### Important separation

**AI Preferences** remains behavior-only:

- reply style,
- response length,
- languages,
- AI automation on/off,
- human takeover,
- fallback message,
- restaurant prompt/instructions.

**Usage & API** contains technical/financial AI information:

- API/provider mode,
- selected model,
- BYOK API key setup,
- connection status,
- usage metrics,
- token metrics,
- cost,
- prepaid/postpaid billing status,
- budget/limit status,
- alerts,
- recent AI activity,
- monthly statements.

Do **not** mix these responsibilities back together.

---

# 2. PROVIDER MODES

There are only **two provider modes**.

## 2.1 Managed by OrderPilot

Meaning:

- Gemini credential belongs to **OrderPilot**.
- Business does not provide an API key.
- OrderPilot pays the provider.
- OrderPilot meters each business separately.
- OrderPilot calculates the business's attributable provider cost.
- OrderPilot adds a configurable **Managed API Service Fee**.
- Business is billed by OrderPilot according to its prepaid/postpaid arrangement.

Never show the actual OrderPilot API key in owner or admin UI.

## 2.2 Business API / BYOK

Meaning:

- Gemini credential belongs to the business.
- Business can enter its own key.
- OR Super Admin can enter the business key on the owner's behalf.
- OR Super Admin can create a key inside the business's own Google project and configure it for them.
- Provider billing is paid by the business directly to Google.
- OrderPilot still tracks usage/tokens/cost estimates for visibility.
- The Managed API Service Fee is **not applied by default** in BYOK mode.

Persist who configured the credential:

- `owner`
- `super_admin`

This does not create a third provider mode.

---

# 3. BILLING ARRANGEMENTS

Provider mode and billing arrangement are separate concepts.

## 3.1 Prepaid

Example:

- Business manually pays OrderPilot Rs 2,000.
- Super Admin manually records/adds Rs 2,000 credit.
- No payment gateway/card is involved.
- Actual billable AI usage consumes this balance.
- At zero/limit, AI automatically pauses when hard-stop is enabled.
- Super Admin can manually add/recharge budget later.

## 3.2 Monthly Postpaid

Example:

- Business asks OrderPilot to send the bill at month end.
- No upfront wallet balance is required.
- Usage accrues throughout the billing period.
- Month-end statement is generated from actual usage.
- Payment status is managed manually for now.

## 3.3 Monthly Postpaid with Spend Limit

Example:

- Business is postpaid.
- Business says: "Do not exceed Rs 4,000 this month."
- System allows usage until the configured limit.
- At limit, system pauses AI if hard-stop is enabled.

## 3.4 No automatic payment in this version

Do **not** add Stripe/card auto-charge/payment gateway work as part of this implementation.

For now:

- prepaid credits are added manually by Super Admin,
- postpaid invoices/statements are generated in system,
- payment status is marked manually,
- admin can add notes/reference numbers.

---

# 4. MANAGED API SERVICE FEE

OrderPilot must earn a small configurable fee when using **Managed by OrderPilot**.

## 4.1 Calculation

For each billable managed provider call:

```text
provider_cost_usd
→ convert using effective USD→PKR FX snapshot
→ provider_cost_pkr

service_fee_pkr = provider_cost_pkr × service_fee_percent / 100

total_billable_pkr = provider_cost_pkr + service_fee_pkr
```

### Example only

If:

```text
Provider attributable cost = Rs 100
Managed API service fee = 10%
```

Then:

```text
Provider cost       Rs 100
Managed service fee Rs 10
-------------------------
Billable usage      Rs 110
```

**10% is only a recommended default/example. Make it configurable.**

## 4.2 Configuration hierarchy

Support:

1. Global default managed fee percentage.
2. Optional per-business override.

Suggested fields:

```text
platform default: 10.00
business override: null | decimal
```

Effective fee:

```text
business override ?? global default
```

## 4.3 Budget consumption

For Managed by OrderPilot prepaid/hard-limit businesses, budget must be consumed by:

> **provider cost + managed service fee**

Otherwise a Rs 2,000 budget could produce an invoice above Rs 2,000, which is not acceptable.

## 4.4 Owner display

Show service fee separately in statement/invoice summary:

```text
Gemini API Usage          Rs X
Managed API Service Fee   Rs Y
--------------------------------
Total AI Charges          Rs Z
```

Do not hide the service fee inside token cost.

---

# 5. CLEAN UI INFORMATION ARCHITECTURE

## 5.1 OWNER SIDE — do not add another sidebar item

Add only one Settings tab:

> **Usage & API**

File currently involved:

`frontend/src/features/settings/SettingsPage.tsx`

### Owner Usage & API tab layout

Keep it as one page, clean and scannable.

#### Section A — top summary strip

Cards:

- AI Status
- Current Model
- API Mode
- Current Period Cost
- Total Tokens
- AI Requests
- Conversations
- Budget/Limit Used

Do not show "estimated orders remaining" or "estimated conversations remaining".

#### Section B — Connection & Model

Two-column card/layout:

**Connection Mode**

- Managed by OrderPilot
- Use Business API

**Model**

- dropdown populated only from admin-approved models
- no arbitrary model name text input

### Managed mode behavior

Show:

```text
Managed by OrderPilot
OrderPilot provides and manages the Gemini API, usage tracking and billing.
```

Do not show any API key field.

### BYOK behavior

Show:

- masked key field,
- `Test Connection`,
- `Replace Key`,
- connection status,
- last verified,
- small note:
  `OrderPilot Super Admin can configure your business API key on your behalf.`

After save, never return plaintext key to UI.

#### Section C — Usage & Billing

Show:

- Input Tokens
- Output Tokens
- Thinking Tokens where applicable
- Audio usage where applicable
- Total Tokens
- Provider Cost
- Managed API Service Fee (only managed mode)
- Total AI Charges
- Current period/date range

Chart:

- Cost
- Requests
- Tokens

#### Section D — Billing Status

Owner sees billing arrangement **read-only**.

Why read-only:

- owner must not be able to switch from prepaid to postpaid and bypass financial controls,
- owner must not be able to increase their own allocated balance/hard limit.

Show:

For prepaid:

- Billing Type: Prepaid
- Allocated Balance
- Used
- Remaining
- Progress bar
- Next alert
- Status: Active / Paused

For postpaid:

- Billing Type: Monthly Postpaid
- Current accrued charges
- Optional monthly spend limit
- Remaining allowance if a limit exists
- Status

#### Section E — Recent Activity

Show only 5–10 latest entries by default.

Columns:

- Time
- Channel
- Model
- Input Tokens
- Output Tokens
- Total Tokens
- Cost
- Status

Button:

`View All Activity`

Use modal/drawer/expandable full table if needed; do not overload the initial page.

#### Section F — Statements

Show compact list:

- Billing Period
- AI Usage Cost
- Service Fee
- Total
- Statement Status
- Payment Status
- Download

No payment gateway button yet.

---

# 6. SUPER ADMIN — KEEP THE SIDEBAR CLEAN

The current Super Admin sidebar already has:

- Dashboard
- Businesses
- Users
- Plans & Billing
- WhatsApp
- AI & Usage
- Activity Logs
- Settings

**Do not add separate sidebar entries for AI Models, AI Billing, AI Statements, etc.**

Existing sidebar file:

`frontend/src/features/superadmin/components/AdminSidebar.tsx`

Keep the existing single item:

> **AI & Usage**

Inside the existing `/admin/ai-usage` page, introduce compact internal tabs/segmented navigation:

1. **Overview**
2. **Businesses**
3. **Models & Pricing**
4. **Billing & Statements**

This gives all functionality without congesting the sidebar.

Current main page:

`frontend/src/features/superadmin/pages/AiUsageMonitoringPage.tsx`

---

# 7. SUPER ADMIN TAB DETAILS

## 7.1 Overview

Keep this as platform-level monitoring.

Top metrics:

- Total AI Cost This Month
- Total Billable Amount
- Managed Service Fee Revenue
- Total Tokens
- AI Requests
- Active AI Businesses
- Failed Requests
- Avg Response Time

Main chart:

- Cost
- Requests
- Tokens

Alert panel:

- budget nearing limit,
- budget exhausted/AI paused,
- failed request spike,
- invalid BYOK key,
- token usage anomaly,
- high latency.

Model mix:

- model
- token share
- requests
- attributable provider cost

Keep this page high-level. Do not place full call ledgers here.

## 7.2 Businesses

Business AI usage table only.

Columns:

- Business
- Business Type
- Provider Mode: Managed/BYOK
- Model
- Billing Type: Prepaid/Postpaid
- AI Requests
- Total Tokens
- Provider Cost
- Service Fee
- Total Billable
- Budget/Limit
- Usage %
- Status
- Last Used
- Action: View Details

Filters:

- Search
- Managed / BYOK
- Prepaid / Postpaid
- Healthy / Alert / Paused
- Model
- Highest Usage / Highest Cost / Recently Active

## 7.3 Models & Pricing

Do not create a sidebar menu for this.

Admin controls:

- model name
- provider model ID
- display label
- tier/description
- enabled/disabled
- recommended/default
- owner visibility
- input price
- output price
- cached input price if relevant
- audio price if relevant
- other billable units when needed
- effective from
- effective until
- pricing version

Pricing must be **versioned**.

Old usage must remain attached to the historical pricing version used when the call happened.

## 7.4 Billing & Statements

Platform-level manual finance view.

Top metrics:

- Prepaid Businesses
- Postpaid Businesses
- Outstanding Due
- Collected This Month
- Managed Service Fee Revenue
- Paused for Limit
- Statements Generated

Business table:

- Business
- Mode
- Billing Type
- Current Usage
- Budget/Limit
- Remaining/Due
- Statement Status
- Payment Status
- Next Action

Actions:

- Add Prepaid Credit
- Adjust Credit
- Set/Change Spend Limit
- Generate Statement
- Download Statement
- Mark Paid
- Mark Unpaid
- Add Payment Note
- Pause AI
- Resume AI if financially eligible

Do not implement automatic payment collection.

---

# 8. BUSINESS 360 — DO NOT ADD ANOTHER TOP-LEVEL TAB

Current page:

`frontend/src/features/superadmin/pages/Business360DetailPage.tsx`

Existing top-level tab already exists:

> `AI & Knowledge`

Keep it.

Inside this existing tab add compact nested navigation:

1. `AI Overview`
2. `Usage & API`
3. `Knowledge`

### AI Overview

Keep current AI status, message counts, tool usage and health.

### Usage & API

This is where Super Admin manages one specific business:

- provider mode,
- selected model,
- business BYOK credential,
- configured by,
- last verified,
- billing type,
- prepaid balance or postpaid limit,
- alert rules,
- hard stop,
- service fee override,
- cost trend,
- recent provider calls,
- statement summary.

### Knowledge

Keep current knowledge/RAG management separate.

This prevents the Business 360 top tab bar from becoming crowded.

---

# 9. OWNER VS ADMIN PERMISSIONS

## Owner can

- choose Managed vs Business API **if platform policy allows it**,
- add/replace/remove their own BYOK credential,
- test their BYOK connection,
- select from admin-approved models,
- see usage,
- see token breakdown,
- see charges,
- see budget/limit status,
- see/download statements,
- see alerts.

## Owner cannot

- view OrderPilot's managed API key,
- reveal a stored BYOK key after save,
- set themselves from prepaid to postpaid,
- add prepaid credit to themselves,
- increase their own hard spend limit,
- change managed service fee percentage,
- change model pricing,
- mark an invoice paid.

## Super Admin can

- configure BYOK for a business,
- switch provider mode,
- choose/override model,
- set billing type,
- add/adjust prepaid credit,
- set spend limit,
- set hard-stop behavior,
- set business-specific managed service fee override,
- pause/resume AI,
- generate statements,
- mark payment status,
- control available models and pricing versions.

---

# 10. DATABASE DESIGN

Use additive migrations. Do not put these secrets/settings into generic business metadata JSON.

## 10.1 `ai_business_configs`

Purpose: one active AI provider configuration per business.

Suggested fields:

```text
id
business_id unique
provider                  # gemini
credential_mode           # managed | byok
selected_model_id         # FK to ai_models
byok_api_key_encrypted     # nullable encrypted text
byok_key_last_four         # nullable
credential_status          # unconfigured | valid | invalid | disabled
configured_by_type         # owner | super_admin | system
configured_by_user_id      # nullable FK
last_verified_at           # nullable
last_verification_error    # nullable safe/redacted text
created_at
updated_at
```

Do not store the OrderPilot managed API key here. Managed mode should resolve the platform credential from secure environment/secrets configuration.

## 10.2 `ai_models`

```text
id
provider
provider_model_id
name
short_description
tier
is_active
is_owner_selectable
is_recommended
is_default
created_at
updated_at
```

## 10.3 `ai_model_price_versions`

```text
id
ai_model_id
version
currency                 # USD
input_per_million
output_per_million
cached_input_per_million nullable
audio_input_per_million nullable
audio_output_per_million nullable
other_pricing_json nullable
effective_from
effective_until nullable
is_active
notes nullable
created_at
updated_at
```

Never overwrite historical pricing in-place when rates change. Create a new version.

## 10.4 `ai_provider_calls`

This is the immutable billing-grade usage ledger.

Every actual provider call gets its own row.

Suggested fields:

```text
id
business_id
ai_run_id nullable
conversation_id nullable
provider
call_type                # generate_content | embedding | audio | other
credential_mode          # managed | byok
requested_model_id nullable
requested_model_name
actual_model_name nullable
provider_response_id nullable
turn_index nullable

input_tokens default 0
output_tokens default 0
thinking_tokens default 0
cached_tokens default 0
audio_tokens default 0
tool_tokens default 0
total_tokens default 0

pricing_version_id nullable
provider_cost_usd decimal
fx_rate_usd_to_pkr decimal
provider_cost_pkr decimal
service_fee_percent decimal
service_fee_pkr decimal
total_billable_pkr decimal

latency_ms nullable
http_status nullable
status                    # success | failed
safe_error_code nullable
created_at
updated_at
```

Do not store full prompt/response solely for billing. Respect existing conversation/log architecture and privacy practices.

## 10.5 `ai_billing_profiles`

One per business.

```text
id
business_id unique
billing_type              # prepaid | postpaid
currency                  # PKR
spend_limit_pkr nullable   # postpaid optional hard limit
hard_stop_enabled boolean
alert_thresholds_json      # e.g. [50,80,90,95,100]
service_fee_percent_override nullable
billing_cycle_day default 1
status                     # active | paused_budget | paused_admin
created_at
updated_at
```

Do not store prepaid balance as an editable naked number if avoidable. Derive it from transactions and consumption.

## 10.6 `ai_credit_transactions`

Audit trail for manual prepaid adjustments.

```text
id
business_id
type                       # credit | debit_adjustment | refund | correction
amount_pkr
note nullable
reference nullable
created_by_user_id
created_at
```

Available prepaid balance should be derived/reconciled from:

```text
manual credits/adjustments
- total billable managed usage
- active reservations if implemented
```

## 10.7 `ai_billing_statements`

```text
id
business_id
period_start
period_end
provider_cost_pkr
service_fee_pkr
total_amount_pkr
statement_status           # draft | generated | void
payment_status             # unpaid | paid | overdue | n/a
paid_at nullable
payment_note nullable
generated_at nullable
snapshot_json              # immutable summary used for statement
created_at
updated_at
```

---

# 11. EXISTING CODE THAT MUST BE EXTENDED, NOT REPLACED

Important files found in the latest codebase:

### Backend

- `backend/app/Domain/AI/Clients/GeminiLlmClient.php`
- `backend/app/Domain/AI/Runtime/AgentRuntime.php`
- `backend/app/Domain/Knowledge/Services/VectorSearchService.php`
- `backend/app/Services/SensitiveDataRedactor.php`
- `backend/app/Models/AiRun.php`
- `backend/database/migrations/2026_09_10_181000_create_orderpilot_core_tables.php`
- `backend/database/migrations/2026_09_11_010000_add_phase3_ai_columns.php`
- `backend/app/Http/Controllers/Api/V1/SuperAdminController.php`
- `backend/app/Http/Controllers/Api/V1/WorkspaceController.php`
- `backend/routes/api.php`

### Frontend

- `frontend/src/features/settings/SettingsPage.tsx`
- `frontend/src/api/workspace.api.ts`
- `frontend/src/features/superadmin/pages/AiUsageMonitoringPage.tsx`
- `frontend/src/features/superadmin/pages/Business360DetailPage.tsx`
- `frontend/src/features/superadmin/components/AdminSidebar.tsx`
- `frontend/src/api/superadmin.api.ts`
- `frontend/src/hooks/useSuperAdmin.ts`
- `frontend/src/app/router.tsx`

Current `ai_runs` already contains token-related columns. Keep `ai_runs` as the run/conversation summary. Do **not** make it the financial source of truth.

Financial source of truth must be individual rows in `ai_provider_calls` because one agent run can perform multiple Gemini calls.

---

# 12. GEMINI USAGE METERING

## 12.1 Capture every provider call

One user message may cause several LLM turns/tool loops.

Therefore:

```text
1 AI run != 1 provider call
```

Every actual Gemini request must be metered separately.

From provider response capture when available:

- input/prompt tokens,
- output/candidate tokens,
- thinking tokens,
- cached tokens,
- audio/tool tokens as applicable,
- total tokens,
- actual model/model version,
- response ID,
- latency,
- HTTP status.

## 12.2 Keep `ai_runs` as aggregate

After provider calls complete, `ai_runs` can contain aggregate totals for reporting/compatibility.

Example:

```text
ai_runs.prompt_tokens = SUM(child provider call input tokens)
ai_runs.completion_tokens = SUM(child provider call output tokens)
```

But statement calculations read from `ai_provider_calls`.

## 12.3 Failed calls

Persist failed provider calls too, but only charge what provider usage metadata actually confirms.

Never invent token/cost values for a failed call.

## 12.4 Embeddings / RAG

`VectorSearchService.php` uses Gemini-related AI infrastructure.

If a call type is billable, record it in the same ledger with:

```text
call_type = embedding
```

The architecture must support future:

- chat/generate content,
- embeddings,
- voice/audio,
- other provider features.

---

# 13. PRICING & COST ENGINE

Create a dedicated service, for example:

```text
AiUsageCostCalculator
```

Responsibilities:

1. Receive actual usage metadata.
2. Resolve actual model.
3. Resolve pricing version effective at call timestamp.
4. Calculate provider USD cost.
5. Resolve effective USD→PKR rate.
6. Calculate PKR provider cost.
7. If `credential_mode=managed`, calculate managed service fee.
8. Calculate total billable PKR.
9. Persist all snapshots onto the provider-call ledger row.

## FX rate

For MVP, use an **admin-configurable effective USD→PKR billing rate** rather than adding another external dependency immediately.

Store the rate used on every provider-call row.

Later this can be automated without changing historical rows.

Do not recalculate old calls using today's FX rate.

---

# 14. BUDGET GATE & AUTO STOP

Create a dedicated service, for example:

```text
AiSpendGuard
```

Before sending a billable managed request:

1. Load billing profile.
2. Check business AI status.
3. Check prepaid remaining balance or postpaid spend limit.
4. If not financially eligible, block provider request.
5. Return a structured reason so runtime can trigger configured human fallback/handoff.

## Prepaid

Allow only when balance is available.

At exhausted balance:

```text
billing status = paused_budget
AI provider call is not sent
```

## Postpaid no limit

Allow usage.

## Postpaid with hard limit

Stop when limit is reached.

## Concurrency safety

Several customers can message the same restaurant at the same time.

Implement atomic/transaction-safe spend checks. Prefer a reservation/reconciliation mechanism so concurrent requests cannot massively overshoot a small remaining balance.

At minimum:

- lock/recheck relevant billing row inside a transaction,
- reserve a conservative request amount before provider call,
- reconcile reservation to actual cost after response,
- release unused reservation.

Do not rely on a simple frontend progress bar for enforcement.

---

# 15. ALERTS

Default configurable thresholds:

```text
50%
80%
90%
95%
100%
```

Persist sent threshold state per billing period so the same alert is not spammed repeatedly.

Alert events should be internal first:

- owner dashboard alert,
- super admin alert/event,
- activity log.

Do not add SMS/email/WhatsApp notification delivery unless explicitly approved in a later phase.

At 100% / exhausted:

- if hard stop = true → pause AI,
- if hard stop = false → continue and flag critical alert.

For prepaid managed businesses, default should be hard stop.

---

# 16. MONTH-END STATEMENTS

Statement must be a snapshot, not a live query that changes later.

Statement lines:

For Managed by OrderPilot:

```text
Provider AI Usage            Rs X
Managed API Service Fee      Rs Y
---------------------------------
Total AI Charges             Rs Z
```

For BYOK:

```text
Tracked Provider Usage       Rs X (informational estimate)
Managed API Service Fee      Rs 0
OrderPilot AI Amount Due     Rs 0 unless another approved fee exists
```

Do not imply OrderPilot collected Google's BYOK bill.

Statement metadata:

- period,
- business,
- provider mode,
- models used,
- input/output/thinking/audio totals,
- request count,
- attributable provider cost,
- service fee,
- total,
- generated time,
- payment status.

---

# 17. OWNER API ENDPOINTS — TARGET SHAPE

Use existing tenant middleware and owner/manager authorization patterns.

Recommended endpoint group:

```text
GET    /ai/config
PATCH  /ai/config
POST   /ai/config/test
DELETE /ai/config/byok-key

GET    /ai/usage/summary?from=&to=
GET    /ai/usage/activity?from=&to=&page=&channel=&model=&status=
GET    /ai/billing/status
GET    /ai/billing/statements
GET    /ai/billing/statements/{id}
```

Only expose safe/masked credential information.

Example owner config response:

```json
{
  "credential_mode": "byok",
  "selected_model": "gemini-...",
  "credential_status": "valid",
  "key_masked": "••••ABCD",
  "configured_by": "super_admin",
  "last_verified_at": "..."
}
```

Never return encrypted ciphertext or plaintext.

---

# 18. SUPER ADMIN API ENDPOINTS — TARGET SHAPE

Keep under current `/superadmin` route group.

Recommended:

```text
GET   /superadmin/ai-usage/overview
GET   /superadmin/ai-usage/businesses
GET   /superadmin/ai-usage/businesses/{businessId}

PATCH /superadmin/businesses/{businessId}/ai-config
POST  /superadmin/businesses/{businessId}/ai-config/test

GET   /superadmin/ai-models
POST  /superadmin/ai-models
PATCH /superadmin/ai-models/{id}
POST  /superadmin/ai-models/{id}/pricing-versions

GET   /superadmin/ai-billing
PATCH /superadmin/businesses/{businessId}/ai-billing
POST  /superadmin/businesses/{businessId}/ai-billing/credit
POST  /superadmin/businesses/{businessId}/ai-billing/adjustment

GET   /superadmin/ai-statements
POST  /superadmin/ai-statements/generate
PATCH /superadmin/ai-statements/{id}/payment-status
```

Names can be adapted to existing controller conventions, but keep responsibilities clear.

---

# 19. UI STATES THAT MUST EXIST

Design for these states explicitly.

## Owner

- Managed + prepaid + healthy
- Managed + prepaid + near limit
- Managed + prepaid + exhausted/paused
- Managed + postpaid unlimited
- Managed + postpaid limited
- BYOK connected
- BYOK invalid key
- BYOK missing key
- BYOK configured by Super Admin
- no usage yet
- loading
- API error

## Super Admin

- business healthy
- business near budget
- business paused for budget
- invalid BYOK
- no billing profile yet
- prepaid unpaid/manual top-up needed
- postpaid statement generated/unpaid
- paid statement
- no price version for selected model — must surface as blocking configuration error, never silently bill zero

---

# 20. REFERENCE ORDER CAPACITY TABLE

The sales/reference table discussed previously is **not part of billing calculation**.

It may be stored in docs/admin reference later, but do not use it to deduct budgets.

The business owner may ask:

> "Rs 1,000 me roughly kitne orders ho sakte hain?"

That table is only an estimate based on benchmarks for:

- Text ordering
- Voice ordering
- Hybrid ordering

Actual billing remains:

> actual provider usage metadata × effective pricing + applicable managed service fee

Do not add `average orders remaining` or `average conversations remaining` to the owner dashboard.

---

# 21. IMPLEMENTATION PHASES — DO THESE ONE BY ONE

## PHASE 1 — UI INFORMATION ARCHITECTURE ONLY

**Goal:** Establish the clean UI structure without backend billing logic.

### Owner

- Add Settings tab `Usage & API`.
- Keep `AI Preferences` untouched except necessary tab wiring.
- Build the Usage & API UI shell using current OrderPilot theme.
- Use local/mock placeholder data only for this phase.
- Sections:
  - summary,
  - Connection & Model,
  - Usage & Billing,
  - Billing Status,
  - Recent Activity,
  - Statements.

### Admin

- Keep one sidebar item `AI & Usage`.
- Add internal tabs:
  - Overview,
  - Businesses,
  - Models & Pricing,
  - Billing & Statements.
- Build UI shells with mock/current available data.
- In Business 360 `AI & Knowledge`, add nested tabs:
  - AI Overview,
  - Usage & API,
  - Knowledge.

### Acceptance criteria

- no new admin sidebar clutter,
- current sidebar/theme remains consistent,
- Settings remains usable on desktop/mobile,
- no existing behavior broken,
- no backend billing migrations yet,
- user reviews UI before Phase 2.

**STOP after Phase 1.**

---

## PHASE 2 — DATABASE FOUNDATION

Add migrations/models for:

- `ai_business_configs`
- `ai_models`
- `ai_model_price_versions`
- `ai_provider_calls`
- `ai_billing_profiles`
- `ai_credit_transactions`
- `ai_billing_statements`

Seed/migrate existing configured Gemini model safely where possible.

Do not remove existing AI tables/columns.

Add indexes for:

- `business_id + created_at`
- `ai_run_id`
- `conversation_id`
- `provider_response_id`
- statement period
- active price lookup

Write model/relation tests.

**STOP after Phase 2.**

---

## PHASE 3 — PROVIDER CALL METERING

Extend:

- `GeminiLlmClient.php`
- `AgentRuntime.php`
- relevant embedding/vector service

Capture one ledger row per actual provider call.

Persist:

- requested model,
- actual model,
- usage metadata,
- response ID,
- latency,
- status,
- business/run/conversation relation.

Populate existing `ai_runs` aggregate token fields from child calls where appropriate.

No budget stopping yet.

Tests:

- one run with one call,
- one run with several tool-loop calls,
- fallback model differs from requested model,
- failed call,
- separate businesses never mix usage.

**STOP after Phase 3.**

---

## PHASE 4 — MODEL CATALOG + VERSIONED PRICING

Implement admin backend and connect the Admin `Models & Pricing` tab.

Features:

- add/edit/disable model,
- owner-selectable flag,
- recommended/default,
- add pricing version,
- effective date ranges,
- version history.

Implement `AiUsageCostCalculator`.

Admin setting:

- USD→PKR billing rate,
- global Managed API Service Fee %.

Tests must verify historical calls keep old pricing/FX snapshots.

**STOP after Phase 4.**

---

## PHASE 5 — MANAGED VS BYOK CONFIGURATION

Implement business AI config backend.

### Managed

- use OrderPilot server credential,
- no per-business plaintext key,
- show managed status.

### BYOK

- owner can save key,
- super admin can save key on behalf,
- encrypted at rest,
- masked after save,
- test connection,
- replace/remove,
- record configured-by audit.

Connect owner `Usage & API` connection/model UI.

Connect Business 360 `Usage & API` config UI.

Tests for tenant isolation and secret masking are mandatory.

**STOP after Phase 5.**

---

## PHASE 6 — BILLING PROFILE + MANAGED SERVICE FEE

Implement:

- prepaid/postpaid billing profile,
- global fee + business override,
- manual prepaid credit transaction,
- current accrued postpaid charges,
- spend limit,
- billable cost = provider cost + managed fee for Managed mode,
- BYOK fee default 0.

Owner billing arrangement remains read-only.

Admin can edit billing arrangement and fee override.

Connect UI summary values.

**STOP after Phase 6.**

---

## PHASE 7 — BUDGET GATE, ALERTS & AUTO STOP

Implement `AiSpendGuard` with transaction/concurrency safety.

Handle:

- prepaid available balance,
- postpaid unlimited,
- postpaid hard limit,
- budget reservations/reconciliation,
- 50/80/90/95/100 alerts,
- no duplicate alert spam,
- automatic `paused_budget`,
- resume after valid top-up/limit increase.

When blocked, Gemini request must not be sent.

Integrate with existing fallback/human handoff behavior without inventing a legacy bot fallback.

**STOP after Phase 7.**

---

## PHASE 8 — FULL OWNER USAGE & API DATA

Replace mock values in owner `Usage & API` tab with live endpoints.

Show:

- status,
- mode/model,
- tokens,
- requests,
- conversations,
- voice/text usage where available,
- provider cost,
- managed service fee,
- total charge,
- budget status,
- charts,
- recent activity,
- statement list.

Do not show sensitive admin-only controls.

**STOP after Phase 8.**

---

## PHASE 9 — FULL SUPER ADMIN AI CONSOLE

Connect live data for:

- Overview,
- Businesses,
- Models & Pricing,
- Billing & Statements,
- Business 360 nested Usage & API.

Ensure no duplicate pages/sidebar items.

Add filters/pagination server-side where datasets can grow.

**STOP after Phase 9.**

---

## PHASE 10 — MONTH-END STATEMENTS & MANUAL COLLECTIONS

Implement statement generation with immutable snapshots.

Admin actions:

- generate statement,
- regenerate only by creating/replacing draft before finalization according to chosen rule,
- download statement,
- mark paid/unpaid/overdue,
- add payment note/reference.

Owner can view/download own statement only.

No automatic card collection.

**STOP after Phase 10.**

---

## PHASE 11 — RECONCILIATION, SECURITY & LOAD TESTS

Required checks:

### Billing

- sum provider calls by business equals statement provider cost,
- service fee math exact to defined decimal precision,
- prepaid balance reconciles with credit ledger,
- postpaid limit enforcement works,
- historic pricing versions do not change old calls.

### Concurrency

Simulate many simultaneous customers on a business close to its remaining budget.

Ensure hard limit does not materially overshoot because of race conditions.

### Security

- no plaintext key in API response,
- no plaintext key in logs,
- redactor covers credential/error cases,
- owner cannot access another business usage,
- owner cannot mutate admin-only financial settings,
- super admin endpoints require super admin.

### Existing app regression

Run existing test suite and verify:

- ordering,
- WhatsApp,
- menu/catalog,
- AI runtime,
- admin dashboard,
- owner Settings.

**STOP after Phase 11 and provide final implementation report.**

---

# 22. UX COPY TO USE

## Owner provider mode

### Managed by OrderPilot

> OrderPilot provides and manages the Gemini API, usage tracking, and billing for your business.

### Use Business API

> Connect your own Google Gemini API key. Google bills your account directly while OrderPilot tracks usage for this workspace.

### Admin-assisted BYOK note

> Need help? OrderPilot Super Admin can configure your business API key on your behalf.

## Service fee

Use label:

> **Managed API Service Fee**

Helper:

> Applies only when OrderPilot provides and manages the AI provider connection.

## Prepaid

> AI usage is deducted from your manually allocated balance. AI can pause automatically when the balance is exhausted.

## Postpaid

> AI charges accumulate during the billing period and are settled manually after the statement is generated.

---

# 23. STATUS LABELS

Use a small consistent set.

## Provider

- Connected
- Needs Setup
- Invalid Key
- Disabled

## Billing

- Active
- Near Limit
- Paused — Budget Exhausted
- Paused by Admin
- No Limit

## Statement

- Draft
- Generated
- Void

## Payment

- N/A
- Unpaid
- Paid
- Overdue

Do not invent many overlapping statuses.

---

# 24. DO NOT BUILD IN THIS PROJECT PHASE

Unless separately approved, do not add:

- automatic Stripe/card payments,
- Google Cloud billing account integration,
- automatic bank settlement reconciliation,
- estimated remaining orders/conversations on the owner dashboard,
- customer-facing AI order capacity promises,
- a second admin sidebar item for AI billing,
- a second admin sidebar item for models,
- arbitrary owner model IDs,
- plaintext credential reveal,
- automatic emailing/WhatsApping invoices,
- unrelated dashboard redesigns.

---

# 25. FINAL TARGET EXPERIENCE

## Business Owner

The owner goes to:

```text
Settings
→ Usage & API
```

and immediately understands:

- Which API mode is being used?
- Which Gemini model is selected?
- Is the API connected?
- How many tokens/requests were used?
- How much AI cost has accumulated?
- How much Managed API Service Fee applies?
- What is the total AI charge?
- Is the business prepaid or postpaid?
- How much budget/limit is left?
- Has an alert or pause occurred?
- What are the recent AI usage records?
- What statements exist?

## Super Admin

The admin remains on a clean sidebar and goes to:

```text
AI & Usage
```

Then uses internal tabs:

```text
Overview
Businesses
Models & Pricing
Billing & Statements
```

For a specific business:

```text
Businesses
→ Business 360
→ AI & Knowledge
→ Usage & API
```

There the admin can configure the provider, model, BYOK key, billing arrangement, budget/limit, service fee override, alerts and statements without crowding the rest of Business 360.

---

# 26. CORE ACCOUNTING RULE

This is the most important rule in the whole implementation:

```text
Every billable provider request
→ belongs to exactly one business
→ records actual provider usage
→ records actual/effective model
→ records the pricing version used
→ records the FX rate used
→ calculates provider cost
→ applies managed fee only when applicable
→ calculates final business billable amount
→ feeds budget enforcement and statements
```

Never split Google's month-end bill between businesses using percentages.
Never infer a business bill from number of orders or conversations.
Never recalculate historical usage using today's pricing.

---

# 27. FIRST TASK TO EXECUTE

**Start only with PHASE 1 — UI Information Architecture.**

Before coding, inspect the current `SettingsPage.tsx`, `AiUsageMonitoringPage.tsx`, and `Business360DetailPage.tsx` and identify reusable existing cards/tables/components.

Then implement the UI structure described in Phase 1 using mock/static data while preserving the current theme and responsive behavior.

Do not add billing migrations or Gemini metering in the first task.

When Phase 1 is complete, stop and wait for approval.
