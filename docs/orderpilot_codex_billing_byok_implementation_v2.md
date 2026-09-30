# OrderPilot v2 — Commercial Billing, BYOK, AI Platform Costs & SuperAdmin UX Hardening

## Codex Execution Brief

You are working inside the private repository:

- Repository: `OrderPilotpk/orderpilot-v2`
- Target branch: `develop`
- Product: OrderPilot v2
- Primary current vertical: Restaurant
- Stack:
  - Backend: Laravel / PHP
  - Main frontend: React + Vite
  - Customer storefront: React + Vite
  - Infrastructure: AWS ECS/Fargate
  - AI provider: Google Gemini
  - WhatsApp: Baileys / Meta Cloud API
- Current business model: **Pay-per-order commercial billing**
- Current owner-facing billing route: **Settings → Billing & Usage**
- Current SuperAdmin commercial route: **Commercial Billing**
- Current SuperAdmin business detail route: **Businesses → Business 360**
- Current SuperAdmin AI area: **AI & Platform Costs**
- Current global config area: **Settings**

---

# 0. Mission

Perform a production-grade implementation and cleanup of OrderPilot's:

1. Commercial Billing
2. Commercial pricing version lifecycle
3. Commercial statements and collections
4. SuperAdmin billing UX
5. Owner Billing & Usage UX
6. SuperAdmin BYOK and per-business AI configuration
7. Global AI model selection
8. Global Gemini API-key operational workflow
9. AI & Platform Costs dashboards
10. Provider-call observability
11. Legacy AI billing cleanup
12. AI & Knowledge Business 360 information architecture
13. Production scheduler infrastructure
14. Financial correctness, security, auditing, tests, and CI

Treat this as a **financial-system + production-SaaS SQA hardening task**, not a cosmetic refactor.

Do not rewrite working architecture unnecessarily.

Preserve the strong existing domain services and improve the weak lifecycle/UX/integration edges around them.

---

# 1. Product rules that are now authoritative

These rules override stale UI concepts, dead mocks, legacy comments, or older product assumptions in the repository.

## 1.1 Customer billing model

OrderPilot customer billing is:

> **Eligible completed order value × business commercial percentage rate**

This is the customer-facing commercial model.

Examples:

- 7.50% of eligible completed order value
- historical pricing must remain immutable
- each billed order must retain the pricing version and rate snapshot that was used
- changing a rate must not mutate already-used historical pricing

Customer billing does **not** depend on Gemini tokens, AI provider cost, AI prepaid balance, managed AI service fee, or BYOK.

---

## 1.2 AI provider costs

Gemini/provider costs are:

> **Internal OrderPilot platform operating costs**

They are used for:

- cost observability
- debugging
- provider health
- token usage
- latency
- model fallback analysis
- internal financial reconciliation
- BYOK/managed attribution

They are **not** customer commercial invoices under the current model.

---

## 1.3 BYOK policy

Restaurant/business owners must **not** configure:

- Gemini API keys
- provider mode
- model selection

SuperAdmin **must** be able to configure:

- global managed Gemini model
- global managed Gemini API key operationally
- per-business Managed vs BYOK mode
- per-business model override
- per-business BYOK credential
- credential replacement/removal
- connection verification

Owner views may show operational status, but these settings are controlled by SuperAdmin.

---

## 1.4 Global model policy

Default AI model selection must work like this:

```text
Global approved default model
        ↓
All businesses inherit it
        ↓
Optional SuperAdmin per-business override
```

Runtime precedence:

```text
if superadmin business model override exists and is valid:
    use business override
else:
    use global default model
```

The setting shown in the SuperAdmin UI must be the **actual runtime source of truth**.

Do not keep a cosmetic `system_settings.aiEngine.defaultModel` value that runtime ignores.

---

## 1.5 Global API key policy

The primary OrderPilot-managed Gemini API key should remain backed by **AWS Secrets Manager** in production.

Do not make a plaintext database field the canonical production secret.

Desired UX:

- show configured/not configured
- show masked last characters only if safely available
- show source = AWS Secrets Manager
- test connection
- support secure rotation
- never return the full stored key after save
- audit key rotation
- use least-privilege IAM

Per-business BYOK credentials may use the existing encrypted database credential architecture.

---

# 2. Non-negotiable implementation constraints

1. Work on `develop`.
2. Inspect current code before modifying it.
3. Reuse existing domain services where correct.
4. Do not introduce duplicate billing engines.
5. Use database transactions for financial mutations.
6. Use minor integer units for PKR commercial money.
7. Use basis points for percentage rates.
8. Keep historical billing snapshots immutable after use.
9. All new list filtering must be **server-side**.
10. Never fabricate metrics.
11. Never display fake defaults such as:
    - `420 ms`
    - `Recently`
    - fake token totals
    - fake business provider costs
12. Remove dead production-looking mocks where no longer used.
13. Do not expose decrypted secrets through API responses, logs, exceptions, or audit payloads.
14. All financial mutations must be auditable.
15. Preserve tenant isolation.
16. SuperAdmin-only controls must remain inaccessible to tenant users.
17. Owner APIs remain read-only for commercial billing.
18. Do not silently reinterpret malformed order financial data.
19. Add tests before declaring any phase complete.
20. Run all relevant backend/frontend tests and builds after implementation.
21. If an existing automated test encodes an obsolete product rule, update the test deliberately and document why.
22. Do not leave dead unreachable code after re-enabling a feature.
23. Prefer small coherent services/components over adding more logic into existing giant files.

---

# 3. Work order

Execute the work in the following phases.

Do not jump directly to visual redesign before financial/runtime correctness is fixed.

---

# PHASE 1 — Establish test baseline

Before changing behavior:

1. Checkout/update `develop`.
2. Record current commit SHA.
3. Run:
   - backend test suite
   - frontend test suite
   - frontend build
   - webui build/lint if currently part of CI
4. Record failing tests if any.
5. Identify current routes and APIs for:
   - owner billing
   - SuperAdmin commercial billing
   - SuperAdmin AI billing/cost
   - Business 360 AI & Knowledge
   - platform settings
6. Confirm current migrations for:
   - commercial billing
   - AI models
   - provider calls
   - business AI settings
   - BYOK credentials
7. Do not “fix” unrelated failures unless they block this task.

Create a concise implementation note inside the final work summary describing the baseline.

---

# PHASE 2 — Commercial pricing lifecycle

## 2.1 Fix the pricing version change workflow

Current problem:

An existing active pricing version normally has:

```text
effective_until = NULL
```

A new version overlaps with it and is rejected.

Implement an explicit **supersede/change pricing** workflow.

### Desired behavior

Given:

```text
v1:
10.00%
effective_from = 2026-09-01
effective_until = NULL
```

Admin changes pricing to 8.00%, effective `2026-10-05`.

Atomically produce:

```text
v1:
10.00%
2026-09-01 → 2026-10-05

v2:
8.00%
2026-10-05 → NULL
```

Requirements:

- one transaction
- lock business/current pricing rows
- prevent overlaps
- prevent invalid gaps if policy requires continuous billing
- reject effective date before the active version's start
- do not mutate historical rate fields on used versions
- changing pricing should create a new version
- record audit event containing:
  - old version ID
  - new version ID
  - old rate
  - new rate
  - effective timestamp
  - actor
  - reason

### API

Prefer a dedicated endpoint such as:

```text
POST /superadmin/commercial-billing/businesses/{business}/pricing-versions/supersede
```

or an equally explicit REST design.

Do not make the frontend manually perform two unsafe calls.

### UI

Replace confusing “create new version” behavior with:

**Change Pricing**

Form:

- Current rate
- New rate
- Effective from
- Billable sources
- Billing base
- Include delivery
- Discount treatment
- Optional min fee
- Optional max fee
- Reason

Show a clear summary before submission.

Add **View pricing history**.

---

## 2.2 Simplify eligible value configuration

Audit the current `eligible_value_components`.

The current UI exposes separate concepts such as:

- variants
- add-ons
- deals

but the billing calculator does not independently calculate them.

Do not expose unsupported independent toggles.

Target pricing concepts:

- items subtotal
- total
- delivery inclusion
- discount treatment

If `RestaurantOrderItem.line_total` already includes variant/add-on/deal effects, make the UI and backend language explicit.

Do not allow one screen to imply a component can be billed independently when the calculator cannot do so.

---

# PHASE 3 — Commercial billing financial invariants

## 3.1 Add reconciliation before charging

The current billing calculator can sum item lines plus delivery even if that conflicts with the authoritative order snapshot.

Add a reconciliation/invariant layer before finalizing a charge.

At minimum verify consistency among:

- order subtotal
- sum of order item line totals
- delivery fee
- discount
- final total
- selected eligible components

Do not charge a clearly inconsistent malformed record.

Recommended outcome:

```text
billing_status = pending
exclusion_reason / review_reason = data_inconsistent
```

or another explicit review state.

Expose enough non-sensitive breakdown for SuperAdmin diagnosis.

Do not silently cap or silently alter values without a documented policy.

Add tests for:

1. consistent order
2. malformed item total
3. malformed delivery/discount total
4. zero values
5. discounts greater than base
6. pickup order
7. delivery order
8. legacy/imported malformed order

Update existing tests that currently validate an inconsistent fixture as billable.

---

## 3.2 Preserve correct existing money behavior

Do not regress:

- integer minor units
- basis points
- round-half-up fee calculation
- pricing version snapshots
- idempotent order billing
- concurrency protections

Add regression tests around 7.5%, 10%, min/max fee if supported, and exact rounding boundaries.

---

# PHASE 4 — Commercial statements lifecycle

Current commercial statement domain service exists, but normal production statement generation is incomplete.

Implement a complete statement lifecycle.

## 4.1 Statement generation

Support:

```text
billing period closes
        ↓
draft/open statement generated
        ↓
review
        ↓
finalize
        ↓
collection
```

Provide both:

1. automatic generation for normal monthly periods
2. SuperAdmin manual fallback:
   - `Generate Statement`

Requirements:

- idempotent by business + period
- unique statement number
- half-open date boundaries
- business timezone correctness
- include only charged entries in period
- retain entry snapshot
- open statements may refresh
- finalized statements must remain immutable except append-only accounting actions
- generation/finalization must be audited

## 4.2 Filters

SuperAdmin statement list needs server-side:

- business
- statement status
- collection status
- period/date
- outstanding only
- search by statement number

Owner statement list needs useful period/status filtering without mutation rights.

---

# PHASE 5 — Commercial Billing SuperAdmin UX

## 5.1 Global Commercial Billing

Target top-level page:

```text
Commercial Billing
├── Overview
├── Businesses
└── Statements
```

Do not expose deeply technical per-business accounting tables at global level by default.

### Overview metrics

Use real commercial data only:

- active billed businesses
- billable orders
- eligible order value
- gross fee
- adjustments
- net payable/revenue
- collected
- outstanding

Make the period explicit.

Do not mix AI provider cost here.

### Businesses table

Add server-side filters:

- search business name
- slug
- phone
- billing status
- pricing configured/missing
- outstanding > 0
- current rate range if useful
- date/period
- sort:
  - name
  - outstanding
  - eligible value
  - billable orders

Pagination must be server-side.

---

## 5.2 Business 360 → Commercial Billing

Reduce current heavy structure.

Target:

```text
Commercial Billing
├── Summary
├── Orders
├── Statements
└── Activity
```

### Summary

Show:

- current pricing rate
- effective since
- pricing configuration
- current period
- orders handled
- eligible order value
- estimated charges
- finalized payable
- collected
- outstanding
- billing status

Actions:

- Change Pricing
- Pause/Resume Billing
- View Pricing History

Do not require a separate full Pricing tab.

### Orders

Add server-side filters:

- search order number
- customer name/phone where permitted
- date range
- source
- billing status
- pricing version
- charged/excluded/pending review

Make exclusion/review reasons human-readable.

### Statements

Inside statement detail expose:

- billable orders
- eligible order value
- gross fee
- adjustments
- final payable
- collected
- outstanding
- included order list
- collection history
- adjustment history

Actions:

- finalize
- record payment/collection
- reverse collection
- add adjustment
- reverse adjustment if supported

Use proper forms/dialogs.

Do not use `window.prompt()` for financial actions.

### Activity

Merge technical audit/accounting history into a human-readable activity stream.

Display:

- pricing changed
- billing paused/resumed
- statement generated/finalized
- adjustment recorded/reversed
- payment recorded/reversed

Show:

- timestamp
- actor identity
- action
- reason
- reference
- concise before/after values

Do not show raw UUIDs as the primary actor label if actor name/email can be resolved.

Raw audit JSON may live in an optional diagnostic drawer.

---

# PHASE 6 — Owner Settings → Billing & Usage

Keep owner billing strictly commercial and read-only.

Owner should see:

- current billing period
- completed/handled orders
- eligible order value
- current OrderPilot percentage
- estimated charges
- order billing history
- statements
- payments/settlement status

Owner should **not** see:

- Gemini key
- Gemini provider cost
- AI managed service fee
- BYOK
- prepaid AI budget
- postpaid AI spend limit
- FX snapshots
- internal provider-call financialization

## Filters

All owner billing search/filtering must be server-side.

Fix any current client-only search that searches only the current page.

Support:

- order number
- date range
- billing status
- source
- statement period/status

Owner commercial billing remains read-only.

Managers may retain read access if existing product policy allows it.

---

# PHASE 7 — Remove legacy AI customer-billing concepts from active product UX

The repository still contains an older AI billing subsystem:

- prepaid
- postpaid
- spend limits
- managed service fee
- AI billing statements
- AI collections

The live product now uses pay-per-order commercial billing.

Do not delete historical financial records prematurely.

Instead:

1. remove obsolete screens from normal navigation
2. remove obsolete tenant-facing AI billing concepts
3. disable obsolete automatic AI statement generation
4. retain historical records/read paths only if required for audit/migration
5. clearly separate internal AI cost from commercial billing

Specifically remove from active UI:

- AI spending limit
- AI prepaid balance
- AI postpaid customer balance
- historical managed fee as a commercial customer price
- AI Billing & Statements top-level tab

Review `ai:generate-billing-statements`.

If it is obsolete under the current product model, remove/disable its production schedule and add a migration/deprecation note.

Do not confuse this with internal provider-cost reconciliation, which should remain.

---

# PHASE 8 — SuperAdmin BYOK re-enable

Current SuperAdmin mutation endpoints intentionally return `410 FEATURE_DISABLED`.

Re-enable the SuperAdmin feature properly.

Owner mutation endpoints must remain disabled.

## 8.1 Provider mode

Support:

```text
managed
business_api
```

### Managed

Uses OrderPilot's global managed Gemini credential.

### business_api / BYOK

Uses that business's encrypted Gemini credential.

---

## 8.2 Credential management

Use existing `BusinessAiCredential` encrypted secret storage.

Add/restore SuperAdmin APIs and UI for:

- save/replace key
- remove key
- verify/test key
- status
- last four
- verified at
- rotated at
- configured by

Security:

- never return secret
- never log secret
- never place secret in audit payload
- redact provider errors
- require SuperAdmin authorization
- rate-limit verification if needed
- use CSRF/auth protections consistent with application architecture

If key becomes invalid during runtime, mark credential invalid safely.

---

## 8.3 Runtime must actually honor BYOK

Current runtime normalizes historical `business_api` back to managed.

Change this.

Target:

```text
if business provider mode == business_api:
    require usable business credential
    use business credential
else:
    use managed credential
```

Provider calls must accurately record provider mode.

Add tests proving:

- managed business uses global key path
- BYOK business uses business credential path
- missing BYOK credential fails before provider request
- invalid BYOK credential is handled safely
- owner cannot configure BYOK
- non-SuperAdmin cannot configure BYOK

Do not expose actual secret in tests or logs.

---

# PHASE 9 — Global AI model configuration

## 9.1 Make one source of truth

The runtime currently reads `AiModel.is_default`.

SuperAdmin Settings currently saves an `aiEngine.defaultModel` JSON value that runtime can ignore.

Fix this.

Recommended source of truth:

`ai_models`

Rules:

- exactly one active global default chat model
- default must be compatible with runtime
- default must not be deprecated/disabled
- switching default is atomic
- audit default changes
- Settings reads the same source that runtime uses

Remove or migrate stale cosmetic `system_settings.aiEngine.defaultModel`.

---

## 9.2 Per-business model override

Add an explicit SuperAdmin override.

Do not reuse owner-controlled historical model selection semantics blindly.

Prefer a clear field/state such as:

```text
inherit_global = true
```

or:

```text
selected_model_id = NULL means inherit
```

Target runtime:

```text
business explicit valid override
    → override model
else
    → global default model
```

Owner cannot change it.

SuperAdmin Business 360 → AI Configuration can.

Add audit trail.

---

# PHASE 10 — Model catalog

## 10.1 Provider model discovery

Support syncing available Gemini models from Google's Models API where practical.

Do not automatically make every provider model usable.

Catalog model states should distinguish:

- discovered
- approved
- active
- disabled
- deprecated
- preview
- internal embeddings
- fallback-only
- business-selectable / runtime-compatible

The global chat model picker should show only models compatible with OrderPilot's chat/tool runtime.

The catalog page may show all discovered models.

---

## 10.2 Pricing metadata

Retain provider pricing provenance in backend:

- pricing version
- source
- checked date
- effective dates
- provider currency
- modality rates

UI should not clutter each card with prominent “official source” links.

Move source details into an optional detail/info drawer.

Do not remove provenance data from backend.

---

# PHASE 11 — Fallback model policy

Current fallback model list is hardcoded in `GeminiLlmClient`.

Make runtime behavior observable and preferably configurable.

At minimum Settings should truthfully show:

- global primary model
- automatic fallback enabled/disabled
- fallback models/order

Provider-call records must show:

- requested model
- actual model
- attempt index
- reason/status leading to fallback where available

Do not promise “all calls use model X” when fallback is enabled.

---

# PHASE 12 — Global Gemini API key operations

## 12.1 AWS Secrets Manager remains canonical

Do not store the managed production Gemini key in `system_settings`.

Expose a safe SuperAdmin Settings card:

```text
Managed Gemini API

Status: Connected / Missing / Error
Source: AWS Secrets Manager
Last verified: ...
[ Test Connection ]
[ Rotate API Key ]
```

## 12.2 Rotation

Preferred secure implementation:

1. SuperAdmin submits new key over authenticated TLS.
2. Backend verifies permission.
3. Validate key with a minimal provider request.
4. Backend writes new secret to AWS Secrets Manager using least-privilege IAM.
5. Never persist plaintext key in application DB/logs.
6. Audit:
   - actor
   - timestamp
   - secret identifier
   - success/failure
   - never secret value
7. Ensure API/worker runtime receives the new value.
8. Trigger safe task refresh/redeploy if required by the environment.
9. Surface success/failure clearly.

If implementing AWS mutation from app is out of scope for the current environment, still build a truthful read-only status/test UI and document the exact safe operational rotation path. Do not fake rotation.

---

# PHASE 13 — AI & Platform Costs redesign

This area is internal infrastructure cost/health only.

Target navigation:

```text
AI & Platform Costs
├── Overview
├── Businesses
├── Models
└── Diagnostics
```

Remove active top-level:

```text
Billing & Statements
```

unless retained in a hidden historical admin migration view.

---

## 13.1 Overview

Show real metrics with explicit time ranges:

- provider calls
- successful calls
- failed calls
- input tokens
- output tokens
- thinking tokens
- cached tokens
- audio tokens if useful
- internal provider cost PKR
- internal provider cost USD
- unresolved pricing/FX calls
- p50/p95 latency
- fallback count/rate
- incomplete metering attempts

Never render fake numbers when the API does not provide them.

If a metric cannot be computed, either:

- omit it
- or display `Not available`

Do not substitute sample values.

---

## 13.2 Provider cost aggregation correctness

Current overview may aggregate only `financial_status = calculated`.

Internal provider spend should include every finalized provider call with valid provider cost, even if legacy managed-service-fee/customer-billing status is `internal_only`.

Define a clean internal-cost aggregation rule, such as:

```text
metering finalized
AND cost_status = calculated
AND provider_cost_usd is not null
```

Then aggregate internal provider cost separately from obsolete billable AI totals.

Keep unresolved costs visible.

---

## 13.3 Businesses

Target columns:

- Business
- AI enabled
- Provider mode
- Effective model
- Calls in selected period
- Success rate
- Tokens
- Provider cost
- Last activity
- Health
- Action

Remove obsolete columns:

- prepaid/postpaid customer billing
- managed service fee
- AI billable total

Add server-side filters:

- search
- AI enabled
- provider mode
- effective model
- health
- date range
- errors only
- BYOK only

---

## 13.4 Diagnostics

This is where raw provider-call operational detail belongs.

Filters:

- business
- provider mode
- requested model
- actual model
- status
- HTTP status
- date
- fallback
- unresolved cost
- incomplete metering

Detail may show:

- request/attempt metadata
- tokens
- latency
- pricing version
- FX snapshot
- provider cost
- financialization state
- safe provider error

Never show prompts/customer content unless explicitly required and safely redacted.

---

# PHASE 14 — Business 360 → AI & Knowledge

Current AI Overview and Knowledge are partially duplicated.

Target:

```text
AI & Knowledge
├── AI Overview
├── Knowledge
└── AI Configuration
```

## AI Overview

Real operational fields:

- AI enabled
- runtime provider
- inherited/overridden model
- connection state
- recent runs
- success/failure
- latency
- tool calls
- last activity
- errors

Do not use hardcoded fallback metrics.

Use actual:

- AiRun
- AiToolCall
- AiProviderCall

where appropriate.

## Knowledge

Only knowledge/RAG concerns:

- sources
- FAQs
- indexing state
- generation ID/status
- chunk count
- last indexed
- failures
- search diagnostics if useful

Do not duplicate AI runtime cards from AI Overview.

## AI Configuration

SuperAdmin controls:

- AI enabled
- provider mode
- inherited global model
- optional per-business override
- BYOK credential state
- Test Connection
- Replace Key
- Remove Key

Keep cost detail linked to AI & Platform Costs rather than duplicating a second full cost dashboard here.

---

# PHASE 15 — Platform Settings audit and cleanup

Every editable Settings field must be an authoritative runtime configuration.

If the product does not consume a setting, either wire it correctly or remove it.

## 15.1 Platform

Keep only truly used:

- platform name
- support email
- default currency
- default timezone
- signup availability
- maintenance mode if actually enforced

If maintenance mode is not enforced, do not show an editable control until it is wired.

---

## 15.2 Onboarding

Fix the current mismatch where Settings may show one trial duration while approval logic defaults to another.

Authoritative fields:

- default plan
- trial days
- public signup enabled
- email verification policy if truly consumed
- team-member default/limit only if actually used

Business approval must read the Settings service instead of hardcoded `3` days.

Response messages must use actual trial duration, not hardcoded text.

---

## 15.3 Business types

Current Settings business-type keys are stale versus the real enum.

Align with actual enum:

- restaurant
- salon
- ecommerce
- clinic
- agency
- other

However, because only Restaurant is production-ready, do not imply inactive verticals are complete.

If business-type enablement is not actually enforced in onboarding/runtime, remove editable toggles for now.

---

## 15.4 WhatsApp infrastructure

Do not store runtime secrets in generic platform JSON.

For gateway secrets:

- show configured status
- show source
- do not accept plaintext into `system_settings`
- use AWS Secrets Manager/environment source
- strictly validate allowed nested keys

Ensure frontend no longer sends stale `sessionSecret` fields.

---

## 15.5 AI Runtime

Settings must control:

- global default approved model
- fallback policy
- global managed credential status
- test connection
- optionally timeout/temperature only if product truly needs editable controls

Do not leave cosmetic JSON settings that runtime ignores.

---

## 15.6 Notifications

Audit whether current settings are actually consumed.

Remove or wire:

- admin new signup alerts
- gateway disconnection alerts
- AI failure spike alerts
- daily report email

Do not show switches that save successfully but have no effect.

---

# PHASE 16 — Dead mocks and misleading placeholders

Search the frontend for:

- `aiUsageMock`
- business usage mock files
- sample financial values
- hardcoded fake latency
- fake “Recently”
- fake token totals
- fake provider cost
- fake health state

Delete unused production mocks.

Test fixtures should remain in test code only.

If a UI needs loading/empty states, make them explicit:

- Loading
- No data
- Not available
- Not configured

Do not fabricate.

---

# PHASE 17 — Scheduler productionization

Laravel schedules currently include financial/reconciliation tasks, but repo-managed ECS does not clearly run Laravel Scheduler.

Implement production scheduler infrastructure.

Acceptable designs:

### Option A — Dedicated ECS scheduler service

Runs:

```bash
php artisan schedule:work
```

with suitable restart/health behavior.

### Option B — EventBridge scheduled ECS task

Runs:

```bash
php artisan schedule:run
```

every minute.

Choose the architecture most consistent with the existing AWS stack.

Requirements:

- staging + production
- logs
- IAM
- deployment workflow
- no duplicate scheduler execution across tasks
- document operational ownership

After legacy AI statement cleanup, ensure only current valid scheduled tasks remain active.

---

# PHASE 18 — Settings and secret validation security

Current platform settings accept broad nested arrays.

Harden validation.

Use explicit nested allowed keys.

Reject/strip unknown secret-like fields.

Do not persist:

- Gemini API secret
- gateway secret
- access tokens
- raw credentials

inside generic `system_settings`.

Add tests proving unwanted secret fields are not persisted.

---

# PHASE 19 — Auditability

Commercial audit and AI configuration audit should answer:

- who changed it?
- what changed?
- when?
- why?
- what was effective before?
- what became effective after?

Important audited actions:

- pricing changed
- billing paused/resumed
- statement generated
- statement finalized
- collection recorded/reversed
- adjustment recorded/reversed
- global model changed
- per-business model override changed
- provider mode changed
- BYOK credential added/replaced/removed
- global managed key rotated
- AI enabled/disabled

Never audit plaintext secrets.

---

# PHASE 20 — API list/filter design

Use consistent query naming.

Recommended patterns:

```text
search=
status=
source=
pricing_version_id=
period_start=
period_end=
date_from=
date_to=
page=
per_page=
sort=
direction=
```

Validate sort columns against allowlists.

Do not inject arbitrary sort field names directly into SQL.

Return pagination metadata consistently.

---

# PHASE 21 — Performance

Audit N+1 and full-table loads introduced by current admin reports.

Especially review:

- global commercial overview
- commercial business summary list
- AI overview
- AI business list

Avoid loading every business and every billing/provider row into PHP just to aggregate.

Prefer SQL aggregation.

Add appropriate indexes for new filters.

Do not prematurely optimize insignificant per-business pages, but global reporting must remain safe as business/order volume grows.

---

# PHASE 22 — Test matrix

Add or update tests for all critical behavior.

## Commercial pricing

- initial pricing
- supersede pricing
- future-dated change
- overlap prevention
- used historical version immutable
- boundary timestamp selects correct version
- concurrency
- audit record

## Commercial order billing

- percentage calculation
- round-half-up
- source inclusion/exclusion
- discount before/after
- delivery inclusion/exclusion
- inconsistent financial snapshot becomes review/pending
- no duplicate entry
- cross-business isolation

## Statements

- draft generation
- idempotent same period
- open refresh
- finalized immutable
- period boundary
- collection
- partial collection
- reversal
- adjustment
- outstanding math
- audit

## Owner access

- owner read
- manager read if allowed
- operator denied
- no commercial mutations
- no AI internal cost leakage
- server-side search works beyond first page

## SuperAdmin commercial

- search
- filters
- sort
- pagination
- pricing change
- statement actions
- activity

## BYOK

- SuperAdmin can switch managed/BYOK
- owner cannot
- manager cannot
- non-SuperAdmin cannot
- secret encrypted
- secret not serialized
- key replacement
- key removal
- verification
- invalid credential handling
- runtime uses correct key path

## Global model

- exactly one global default
- invalid model cannot become default
- disabled/deprecated model cannot become runtime default
- business inheritance
- business override
- override removal returns to inheritance
- audit

## Provider calls

- real usage captured
- requested vs actual model
- fallback attempts
- internal cost aggregation
- incomplete metering excluded where appropriate
- unresolved cost visible
- no fake values

## Settings

- trial duration is actually consumed
- unknown secret fields rejected
- stale business types removed/aligned
- runtime model reflects saved setting
- secret status is safe

## Security

- tenant isolation
- secret redaction
- logs do not contain API keys
- API responses do not contain decrypted key
- SuperAdmin middleware enforced
- mass assignment not used to bypass config policy

---

# PHASE 23 — Frontend UX quality bar

Use existing OrderPilot design language.

Do not redesign the whole product.

Requirements:

- clear visual hierarchy
- reduce nested tabs
- useful empty states
- filters visible without hunting
- destructive actions use confirmation dialogs
- financial actions use structured forms
- no `window.prompt`
- responsive tables
- sticky/filter toolbar where useful
- human-readable statuses
- consistent money format
- consistent date/time + timezone presentation
- accessible labels
- keyboard-friendly dialogs
- loading states
- error states with retry
- toast messages must use actual backend message where safe

---

# PHASE 24 — Migration and backward compatibility

Do not casually delete historical tables.

If removing legacy AI billing from active product:

- preserve historical data
- mark old subsystem deprecated
- remove current navigation
- disable obsolete schedules
- keep migration/export ability where useful

For new schema:

- use additive migrations
- backfill carefully
- avoid long table locks where possible
- add indexes
- preserve historical provider calls

If changing the meaning of an existing field, prefer a new explicit field over silently reusing ambiguous historical semantics.

---

# PHASE 25 — Documentation

Update the repository's relevant technical/product documentation after implementation.

Document:

1. commercial billing truth
2. eligible order calculation
3. pricing version lifecycle
4. statement lifecycle
5. internal AI cost vs customer billing
6. Managed vs BYOK
7. model inheritance
8. AWS managed secret architecture
9. provider-call observability
10. scheduler infrastructure
11. decommissioned legacy AI billing concepts

Remove outdated documentation that tells developers the wrong billing model.

---

# PHASE 26 — CI / deployment

Audit current GitHub Actions behavior.

The target branch is `develop`.

Ensure changes cannot reach staging without relevant checks.

At minimum:

- backend tests
- frontend tests
- frontend build
- webui build/lint if still part of product
- production/staging migration handling
- scheduler task/service deployment if added

Do not silently deploy with failed tests.

If current repo policy intentionally differs, document it.

---

# 27. Recommended resulting navigation

Final target:

```text
SUPERADMIN

Overview

Businesses
 └── Business 360
      ├── Overview
      ├── Commercial Billing
      │    ├── Summary
      │    ├── Orders
      │    ├── Statements
      │    └── Activity
      │
      └── AI & Knowledge
           ├── AI Overview
           ├── Knowledge
           └── AI Configuration

Commercial Billing
 ├── Overview
 ├── Businesses
 └── Statements

AI & Platform Costs
 ├── Overview
 ├── Businesses
 ├── Models
 └── Diagnostics

Settings
 ├── Platform
 ├── Onboarding
 ├── AI Runtime
 ├── WhatsApp Infrastructure
 └── Notifications
```

Owner:

```text
Settings
└── Billing & Usage
     ├── Overview
     ├── Orders
     └── Statements
```

Owner must not get BYOK/model/global infrastructure configuration.

---

# 28. Explicit removals / retirements

Unless a concrete dependency proves they are still required, remove from active UX:

- Owner BYOK
- Owner model selection
- Owner AI provider configuration
- Owner AI prepaid/postpaid billing controls
- AI spending limit as customer billing
- managed AI service fee as customer commercial rate
- AI Billing & Statements top-level SuperAdmin page
- duplicate Business 360 AI overview/knowledge content
- separate heavy Accounting tab
- separate heavy Audit tab
- misleading variant/add-on/deal billing toggles
- prominent repeated “official source” links
- dead AI usage mock data
- fake fallback analytics values

Do not remove the underlying internal accounting/provider-cost records needed for history, reconciliation, or diagnostics.

---

# 29. Important current code facts to verify before changing

These were observed during audit and should be confirmed in current `develop` before implementation:

- `CommercialPricingVersionService` rejects overlapping periods.
- active commercial pricing can remain open-ended with `effective_until = null`.
- `EligibleOrderValueCalculator` currently computes from item lines/delivery/total.
- commercial money uses minor units.
- commercial rate uses basis points.
- `AiBillingController` SuperAdmin provider/BYOK mutations return `410 FEATURE_DISABLED`.
- owner AI provider/BYOK mutations also return `410`.
- `BusinessAiRuntimePolicyResolver` currently normalizes `business_api` back to managed.
- runtime model choice currently prefers an approved DB catalog default.
- platform Settings also carries a separate `aiEngine.defaultModel` JSON value.
- `BusinessAiCredential.encrypted_secret` uses encrypted casting.
- provider calls are durably prepared before Gemini HTTP.
- provider-call token/latency/model data is real runtime telemetry.
- current AI overview cost aggregation may only count `financial_status=calculated`.
- `internal_only` provider costs may therefore be omitted.
- legacy AI runtime budget limits are no longer authoritative for managed runtime.
- `ai:generate-billing-statements` is scheduled.
- `commercial:reconcile-order-billing` is scheduled.
- repo AWS ECS files do not visibly run `schedule:run`/`schedule:work`.
- Business 360 AI Overview/Knowledge content is partially duplicated.
- existing AI business list contains amount columns the list API cannot populate.
- dead `aiUsageMock.ts` contains production-looking sample data.
- platform Settings business types are stale compared to actual `BusinessType`.
- business approval has a hardcoded trial duration default that can conflict with Settings.

If any of these have changed, use the current code as truth and document the difference.

---

# 30. Work style instructions for Codex

Work autonomously.

Do not stop after analysis.

After inspecting the relevant files, begin implementing in the phase order above.

If a decision has two reasonable implementation options:

1. choose the safer, simpler option that preserves financial truth
2. document the decision in the final summary
3. continue

Only pause for user clarification if there is a genuine product contradiction that cannot safely be resolved from this document or repository behavior.

Do not repeatedly ask permission for normal refactors, tests, migrations, or UI cleanup that are explicitly included in this brief.

Use incremental coherent changes.

After each major phase:

- run focused tests
- fix regressions before moving on

At the end:

- run the broad test/build suite
- update MemPalace / `MEMORY/` before the final implementation report
- provide a final implementation report

---



# PHASE 27 — MemPalace / Project Memory Update

This phase is **mandatory** and must be completed after implementation, testing, documentation, and the final architecture state are known.

OrderPilot uses its repository/project memory (MemPalace / `MEMORY/` knowledge) so future Codex/AI agents understand the current system without reconstructing decisions from git history.

## 27.1 Update MemPalace at the end

Before declaring this task complete:

1. Inspect the repository's existing MemPalace / memory structure first.
2. Follow the existing memory conventions instead of inventing a parallel system.
3. Update `MEMORY/INDEX.md` if it is the repository's memory index.
4. Update the most relevant existing memory files, or create narrowly scoped new memory files only where necessary.
5. Ensure the memory reflects the **final implemented state**, not the original audit or an abandoned plan.

The memory update must capture at minimum:

### Commercial Billing
- Pay-per-order is the authoritative customer billing model.
- Exact eligible-order-value rules.
- Percentage/basis-point calculation rules.
- Pricing supersede/version lifecycle.
- Historical immutability guarantees.
- Reconciliation/invariant behavior.
- Billing status/review behavior for malformed orders.
- Statement generation/finalization lifecycle.
- Collection/adjustment/reversal behavior.
- Owner vs SuperAdmin permissions.

### AI / BYOK
- Internal AI provider cost is separate from commercial customer billing.
- Managed vs BYOK behavior.
- Who is allowed to configure BYOK.
- Where business credentials are stored and how they are protected.
- Runtime provider-mode precedence.
- Global model inheritance.
- Per-business model override behavior.
- Fallback-model policy.
- Provider-call observability and what the records mean.

### Global configuration
- Actual source of truth for global model selection.
- Global Gemini key source of truth.
- AWS Secrets Manager behavior.
- Whether key rotation is automated from SuperAdmin or requires an operator action.
- Settings that were removed because they were cosmetic/stale.
- Settings that became authoritative.

### Legacy behavior retired
Record clearly which old concepts must no longer be treated as current product behavior, including where applicable:

- owner BYOK
- owner model selection
- AI prepaid/postpaid customer billing
- AI spending-limit customer billing
- managed AI service fee as customer pricing
- AI Billing & Statements as current customer billing
- stale mock analytics
- duplicate AI/Knowledge UI concepts

### Infrastructure
- scheduler architecture
- scheduled commands that remain active
- scheduled commands retired
- ECS/EventBridge ownership
- CI/deployment gating changes
- required AWS resources/secret names at a conceptual level
- do not copy secret values into memory

### Schema / migrations
- new tables/columns/indexes
- changed semantics
- backfill decisions
- compatibility considerations
- immutable historical fields

### Operational gotchas
Document anything a future agent could easily get wrong, for example:

- never mutate a used commercial pricing version
- never expose/decrypt API keys in UI/API/logs
- owner billing is commercial only
- `AiProviderCall` represents real provider attempts
- internal provider cost must not be interpreted as customer revenue
- global UI model selection must equal runtime source of truth
- business model override must fall back to global model when removed
- server-side filtering is required for paginated admin lists

## 27.2 Memory quality rules

Do not dump raw implementation notes into MemPalace.

Memory should be:

- concise
- factual
- architecture-oriented
- current
- useful to a future coding agent
- free of secrets
- free of temporary debugging details
- explicit about deprecated behavior

Do not store:

- API keys
- AWS secret values
- access tokens
- customer PII
- temporary local paths
- test credentials
- speculative future plans presented as implemented facts

Distinguish clearly between:

- **Implemented**
- **Deprecated/retained only for history**
- **External/manual operator requirement**
- **Known remaining risk**

## 27.3 Verify memory consistency

Before final completion:

1. Re-read the updated MemPalace entries.
2. Compare them against the final code and migrations.
3. Remove or correct stale memory that directly contradicts the new implementation.
4. Ensure `MEMORY/INDEX.md` points to any newly created memory documents.
5. Include the memory files changed in the final implementation report.

A task is **not complete** if the code is updated but MemPalace still describes the old architecture.


# 31. Final completion report format

When done, report:

## Implemented

Organized by:

- Commercial billing
- Pricing
- Statements
- Owner UX
- SuperAdmin UX
- BYOK
- Global model
- API key operations
- AI cost observability
- Settings
- Scheduler
- Security
- Tests
- CI/deployment
- Documentation

## MemPalace / Memory Updated

List every `MEMORY/` / MemPalace file changed and summarize the final architectural truths recorded there.

## Schema changes

List migrations and purpose.

## Behavior changes

Call out anything that changes existing product behavior.

## Legacy features retired

List UI/routes/jobs hidden, deprecated, or removed.

## Tests run

Show commands and results.

## Remaining risks

Only genuine unresolved items.

## Manual AWS actions

If any infrastructure/secrets step cannot be executed from the repository, provide exact required operator actions.

---

# 32. Definition of Done

This project is done only when all of the following are true:

- Commercial order billing is financially reconciled before charging.
- Percentage math remains exact and historically immutable.
- SuperAdmin can safely change pricing without overlap errors.
- Pricing history remains auditable.
- Commercial statements have a real generation lifecycle.
- Commercial list screens have real server-side filtering.
- Owner Billing & Usage is commercial-only and understandable.
- SuperAdmin Commercial Billing is substantially simpler.
- Accounting capabilities remain in backend without forcing a heavy separate tab.
- AI & Knowledge tabs have distinct purposes.
- SuperAdmin BYOK is functional end-to-end.
- Owner BYOK remains disabled.
- Per-business model override works.
- Global default model shown in Settings is the actual runtime default.
- Global managed API key remains secure in AWS.
- AI spending limits/customer AI billing are removed from active current-model UX.
- AI provider calls remain available as real diagnostics.
- Internal provider-cost totals do not omit valid `internal_only` spend.
- AI & Platform Costs contains no fabricated metrics.
- Dead production mocks are removed.
- Scheduler actually runs in staging/production.
- Settings do not accept/store secrets in generic JSON.
- Trial/default settings are actually consumed by runtime workflows.
- Critical financial/security behavior is covered by automated tests.
- MemPalace / `MEMORY/` has been updated to match the final implemented architecture, and stale contradictory memory has been corrected.
- Full relevant CI/build checks pass.

---

## Final instruction

Treat the repository as a real production SaaS handling money, customer data, AI credentials, orders, and WhatsApp traffic.

Favor:

**truthful data, immutable financial history, explicit state transitions, least privilege, auditable admin actions, simple operator UX, and one authoritative source of configuration.**

Do not optimize for preserving outdated screens or legacy product assumptions.
