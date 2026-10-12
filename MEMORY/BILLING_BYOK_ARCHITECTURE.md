# Billing and BYOK Architecture

## Current product boundary (2026-09-30)

- **Commercial Billing** is the exclusive customer-billing source of truth. It uses immutable commercial pricing versions, persisted order-billing entries, append-only adjustments and collections, and statement snapshots.
- **AI & Platform Costs** is internal operational observability. It reports actual provider calls, tokens, latency and calculated provider cost, including `internal_only` calls. It never becomes a customer receivable or commercial fee.
- Historical AI billing/accounting records are retained for audit and migration support only. The legacy AI statement generator is not scheduled and its customer-billing write endpoints return `410 FEATURE_RETIRED`.

## Commercial financial invariants

- Pricing changes supersede an effective version under a business lock; a referenced pricing version is immutable.
- Order entries snapshot eligible order value, source, calculation, and pricing version. Invalid order totals are excluded/pending with persisted reconciliation diagnostics rather than fabricated fees.
- Fees remain calculated once per eligible completed order. Commercial settlement statements group those immutable order-ledger entries into closed weekly periods; per-order charging is not a settlement cadence.
- Weekly statement periods use business-local Monday 00:00 through the next Monday 00:00 with `[start,end)` semantics, converted to UTC for storage and queries. Scheduled generation processes only the most recently completed week.
- Finalized statement membership is immutable and relationally protected by `business_billing_statement_items`. Its database-unique `order_billing_entry_id` guarantees that one order billing entry cannot be billed through multiple finalized statements, including overlapping ranges.
- Once an `OrderBillingEntry` is claimed through `BusinessBillingStatementItem` membership, new entry-linked adjustments are frozen and rejected with `COMMERCIAL_STATEMENT_FROZEN: Finalized statement entries cannot receive in-place adjustments`. Finalized statements remain immutable snapshots and cannot be mutated or refreshed in-place by late entry adjustments.
- Legitimate pre-finalization idempotent replay remains safe: if an adjustment was created before finalization, retrying with the same existing `idempotency_key` after finalization safely returns the original adjustment without failing or creating duplicates.
- Concurrency invariant: `CommercialAdjustmentService::add()` and `CommercialStatementService::finalize()` acquire `Business` root lock and order locks (`Business` -> `BusinessBillingStatement` -> `OrderBillingEntry`), guaranteeing that an adjustment either commits before finalization and is included in the finalized statement totals, or finalization commits first and the adjustment is rejected with `COMMERCIAL_STATEMENT_FROZEN`. The state where a finalized statement excludes the adjustment while a new adjustment exists against the claimed entry is impossible.
- `entry_snapshot` remains a frozen compatibility/audit snapshot. It is not the sole source of finalized statement ownership.
- Open statements remain refreshable candidate views and exclude entries already claimed by a finalized statement. Finalization, adjustments, collection, reversals and waivers remain audited actions.
- Finalized statements receive a deterministic `due_at` from the configurable platform payment-terms default; open statements have no due date.
- Statement Detail Sheet fetches full breakdowns (`included_orders`, `collections`, `adjustment_history`, `finalized` details) via `commercialBillingAdminApi.statement(businessId, statementId)` with Skeleton states and error retry.
- Owner/Manager access is read-only and tenant-scoped. Commercial list filters/search/pagination execute on the server.
- The entire SuperAdmin Commercial Billing page and backend query services use a single consistent `[start, end)` contract: `period_start` is UTC 00:00:00Z and `period_end` is exclusive UTC 00:00:00Z (the beginning of the day following the chosen end date). Both overview KPI queries, business order summaries, and statement queries filter consistently.
- Business-local commercial periods are converted to UTC before timestamp filtering, preserving orders at month boundaries across SQLite/PostgreSQL and business timezones.
- Tenant `GET /api/v1/billing/overview` preserves historical monthly period fields (`period`, `orders_handled`, `eligible_order_value`, `current_fee_rate`, `estimated_charges`, `pricing_explanation`) while providing additive `current_week` (Monday 00:00 to next Monday 00:00 business-local `[start,end)` with charged-only `billable_orders`, `billable_sales`, `gross_fee`, attributable adjustments, and `estimated_fee`) and `receivables` (`amount_due` summing positive outstanding minor from finalized statements, `overdue` subset where `due_at < now`, statement counts, and earliest non-overdue `next_due_at`). Open statements and pending payment claims never affect receivables.

## Commercial billing platform policy (Task 10A.2)

- `commercial_billing_platform_settings` stores the authoritative SuperAdmin singleton platform policy.
- Global pricing fields (`default_rate_basis_points`, `default_billable_sources`, `default_eligible_components`, `default_discount_treatment`) serve as provisioning templates only; they NEVER dynamically override or mutate existing restaurant pricing versions or historical order entries.
- Unconfigured template preserves `default_rate_basis_points = null`, `default_billable_sources = null`, `default_eligible_components = null`, `default_discount_treatment = null`; no global rate, sources, components, or discount treatment are fabricated.
- Template `configured` status is derived strictly: evaluates to `true` only when rate, billable sources, eligible components, and discount treatment are all non-empty/non-null and valid.
- Weekly billing schedule (`frequency = 'weekly'`, `week_start = 'monday'`, `semantics = 'business_local_closed_week'`) is a read-only V1 policy invariant; mutation is rejected.
- Layered payment terms: DB setting takes precedence over `config('commercial_billing.payment_terms_days', 7)` fallback. Finalized statement `due_at` is permanently frozen at finalization time; policy updates apply strictly to future finalized statements.
- `pdf_generation_enabled` boolean flag is persisted in platform settings (default false); no PDF generation pipeline is executed in this phase.
- Platform policy mutations require a non-empty reason and transactionally record structured old/new snapshots to dedicated global audit table `commercial_platform_policy_audits`.

## OrderPilot receiving accounts & statement snapshot (Task 10A.3A)

- Authoritative OrderPilot receiving accounts (`commercial_receiving_accounts`) are managed exclusively by SuperAdmin for restaurant commercial settlement (not restaurant <-> customer payments).
- Supported methods in V1: `bank_transfer`, `raast`, `easypaisa`, `jazzcash`. No banking secrets, credentials, or private keys are ever collected or stored.
- Method-specific validation rules:
  - `bank_transfer`: requires `account_title`, `provider_name`, and at least one of `account_number` or `iban`.
  - `raast`: requires `account_title` and `raast_id`.
  - `easypaisa` / `jazzcash`: requires `account_title` and `account_number`.
  - General: strings trimmed, display order `>= 0`.
- Multiple simultaneously active accounts are supported; deterministic ordering uses `display_order ASC`, `created_at ASC`.
- Mutations (`create`, `update`, `deactivate`, `reactivate`) require a non-empty reason and are audited to `commercial_platform_policy_audits`.
- Tenant read-only API (`GET /api/v1/billing/receiving-accounts`): owner/manager only; returns strictly active destinations formatted with safe payment instruction fields (no internal timestamps, audit data, or `is_active` flags).
- Statement Snapshot Immutability:
  - On new statement finalization (`statement_status = 'finalized'`), active receiving accounts are snapshotted into `business_billing_statements.receiving_accounts_snapshot` (safe payment fields only).
  - If zero accounts are configured at finalization, `[]` is snapshotted.
  - Finalized statements' snapshots are permanently immutable; subsequent edits or deactivations to receiving accounts affect future statements only.
  - Historical statements with `NULL` remain `NULL` (never backfilled).
  - Open statements do not expose a snapshot (`null`).

## Commercial payment lifecycle

- Restaurant payment submission is evidence of a claimed payment, not verification. Owner/Manager submissions create `commercial_payments` in `pending_verification`; no statement balance changes and no allocation exists at submission time.
- A SuperAdmin must verify against OrderPilot's actual receiving account and explicitly allocate the entire payment across one or more finalized, same-business, same-currency statements. No payment gateway or provider API verification exists yet.
- Only `commercial_payment_allocations` belonging to a `verified` payment contribute to statement settlement. Pending, rejected, and reversed payments contribute zero.
- Payment allocations are immutable accounting history. Reversal changes the payment state and recalculates affected statements without deleting allocation records.
- A payment idempotency key is bound to its normalized amount, currency, payment method, and external reference (trimmed blank references normalize to `null`; currency is uppercase and method lowercase). Notes are descriptive submission context, not immutable payment intent, so an otherwise identical retry with different notes returns the original payment.
- A verified-payment retry must provide the same allocation set as stored; statement/allocation ordering is ignored, but every statement ID and minor-unit amount must match exactly.
- Verification locks the payment and target statements in deterministic order. This prevents duplicate verification and prevents concurrent payments from consuming more than the statement's authoritative remaining balance.
- `commercial_billing_collections` remains the legacy/manual settled-receipt ledger during migration. Statement settlement is the sum of valid legacy collection events plus allocations from verified commercial payments, without double counting.
- A pending commercial payment may have one immutable private proof record (structurally valid JPEG, PNG, WebP, or signed PDF; 10 MB maximum). It is evidence only: upload never verifies, allocates, settles, or changes statement totals. Owner/Manager and SuperAdmin retrieval streams the trusted stored object after authorization; no permanent public URL or storage internals are exposed. The proof disk uses an explicit private override when configured, otherwise the platform `FILESYSTEM_DISK`; public disks fail closed.
- OCR, automatic bank/Easypaisa/JazzCash/Raast verification, receiving-account configuration, reminders, overdue enforcement, limits, and service restriction are deferred. The SuperAdmin Finance Payments workspace is an operational manual-review surface only; it does not alter those boundaries.

## AI runtime and credentials

- Restaurant owner provider/model/BYOK mutations are disabled (`410 FEATURE_DISABLED`).
- SuperAdmin can set a business to `managed` or `business_api`, select an active managed global default model, set a business model override, and save/test/remove an encrypted BYOK credential.
- When saving or verifying a BYOK credential, `BusinessAiSetting` is safely created/updated (`firstOrNew`) and its connection status (`connected`, `error`, `unverified`) is persisted.
- Managed runtime resolves the active global default model unless the business has a valid override. `business_api` runtime resolves that business's credential; it does not use managed budget/customer billing.
- The managed Gemini secret is supplied from AWS Secrets Manager at runtime. Generic settings, API responses, logs, audits, and repository memory never contain a secret value.
- The UI accurately states that the API key is encrypted at rest using OrderPilot application encryption (Laravel encrypted cast) without exposing hard-coded cipher names.
- Configuration changes create safe audit records without credential material.
- Provider call diagnostics expose `fallback` (not `fallback_only`), `requested_model`, `actual_model`, `unresolved_cost`, `incomplete_metering`, `date_from`, `date_to`, and validate Business UUIDs before querying.
- Business 360 separates AI Overview (real runs, provider calls, tool calls, latency and failures), Knowledge (real source/index/generation state), and AI Configuration (SuperAdmin controls).
- Gemini model discovery is non-destructive: models no longer returned by the provider API are marked disabled/unavailable for new selection while fully preserving historical call/pricing records and safely maintaining an active fallback default model.

## Scheduler and deployment

- One dedicated ECS scheduler service per environment runs `php artisan schedule:work`; API and workers do not run scheduler processes.
- Shared Redis supports Laravel `onOneServer()` and overlap locks. ECS desired/min/max scheduler count is one.
- Scheduled work: provider financialization and stale-reservation cleanup every five minutes, commercial reconciliation hourly, and idempotent closed-week commercial statement recovery daily while statement periods remain Monday-to-Monday. No scheduled AI customer-statement generation remains.

## Primary implementation locations

- Commercial: `backend/app/Domain/CommercialBilling/`, `CommercialBillingController`, `CommercialBillingAdminController`, `CommercialAdminReadService`.
- AI policy: `backend/app/Domain/AI/Runtime/BusinessAiRuntimePolicyResolver.php`, `GlobalAiModelService.php`, `ManagedGeminiCredentialService.php`, `GeminiModelDiscoveryService.php`, `BusinessAiCredentialVerificationService.php`.
- Admin UI: `frontend/src/features/superadmin/pages/CommercialBillingPage.tsx`, `finance/FinancePayments.tsx`, `AiUsageMonitoringPage.tsx`, `AiDiagnostics.tsx`, `AiBusinessUsage.tsx`, and `BusinessUsageApiPanel.tsx`.
- Owner/Manager UI: `frontend/src/features/settings/SettingsPage.tsx` (visible label: "OrderPilot Billing", value: `billing_usage`), `components/BillingUsageSettings.tsx`, `api/commercialBillingApi.ts`.
- Owner UI Invariants:
  - Owner Billing 5-second hierarchy uses authoritative `current_week.estimated_fee`, `receivables.amount_due`, and `receivables.overdue` (never legacy monthly `estimated_charges` as weekly).
  - Four dedicated sub-tabs: Overview, Orders, Weekly Bills, Payments.
  - Payment claims submit to `POST /billing/payments` and remain `pending_verification` (labeled "Pending review") until verified by SuperAdmin. Submissions are never displayed as Paid/Settled and do not optimistically reduce Amount Due.
  - Proof is optional evidence only. If payment creation succeeds but proof upload fails, recovery offers proof-only retry targeting `POST /billing/payments/{id}/proof` without resubmitting the payment claim.
  - Separate `Settings -> Payments` (customer payment methods) remains strictly distinct from `Settings -> OrderPilot Billing` (commercial fee settlement).
- Scheduler task: `infra/aws/ecs/backend-scheduler-task-definition.json`.

## SuperAdmin Finance Overview and Restaurant Billing Workspace (Task 4)

- **Finance Overview Period Activity vs. Current Receivables Distinction**:
  - *Selected-period activity*: `OrderPilot Fees` (`accrued_gross_fee` charged-only entries in period), `Received` (`collected` settlement against bills in period), `Billable Orders`, `Billable Sales`, and `finalized_payable`.
  - *Current receivables*: `Amount Due` (`overview.receivables.amount_due` all-time truth, summing positive outstanding minor from finalized statements across ALL periods), `Overdue` (`overview.receivables.overdue` all-time subset where `due_at IS NOT NULL`, `due_at < now`, and `outstanding_minor > 0`), and statement counts (`outstanding_statement_count`, `overdue_statement_count`).
  - *Decoupling invariant*: Changing the selected activity period filter updates period activity metrics but NEVER changes all-time current receivables.
  - *Operational Attention Queue*: Compact section showing real overdue bills (from `overview.receivables.overdue_statement_count`) linking to Restaurant Billing with overdue filter, and pending payment claims (from `commercialBillingAdminApi.payments({ status: 'pending_verification', per_page: 1 }).meta.total`) linking to Finance Payments.
- **Restaurant Billing Table**:
  - Authoritative columns: Billable Orders (selected-period `business.billable_orders`), Billable Sales (selected-period `business.eligible_order_value`), OrderPilot Fees (selected-period `business.accrued_gross_fee`), Amount Due (all-time `business.receivables.amount_due`), Overdue (all-time `business.receivables.overdue`).
  - Server-backed search, billing status, pricing configured/missing, balance filter (`all`, `amount_due`, `overdue`), sort (`name`, `accrued_fee`, `outstanding`, `overdue`, `billable_orders`, `eligible_value`), and pagination.
  - `overdue_only=true` server filter requires at least one finalized statement where `outstanding_minor > 0` and `due_at < now`.
- **Finance-Native Restaurant Detail Sheet**:
  - 5-tab operational surface: Overview, Orders, Weekly Bills, Payments, Settings.
  - Deep-linkable via `business_id` and `detail_tab` URL search params without disturbing `section=restaurants`.
  - *Overview*: Displays `current_week` fee estimate, all-time `receivables.amount_due` and `receivables.overdue`, billable orders/sales, current fee rate, and billing status.
  - *Orders*: Server-backed, read-only order ledger with status filters and search.
  - *Weekly Bills*: Server-backed statements with bill details drawer showing included orders, verified payment allocations, and separate reversed allocation audit history.
  - *Payments*: Read-only restaurant payment history with status badges, proof indicator, and "Review in Payments" navigation.
  - *Settings*: Commercial configuration managing billing status (active/paused with required reason) and fee rate management.
- **Fee Rate Versioning Behavior**:
  - Fee rates are displayed as clean percentages (e.g. 10.00%) and converted exactly to basis points (e.g. 1000).
  - Historical pricing versions are immutable and NEVER mutated in place once used.
  - Changing fee rate supersedes via `POST /superadmin/commercial-billing/businesses/{id}/pricing-versions/supersede` (or creates via `POST .../pricing-versions` if missing), requiring an effective date and audit reason, while preserving all existing pricing configuration fields (billable sources, discount treatment, eligible components, charge trigger, currency).
- **Legacy Retention**:
  - Legacy `/admin/commercial-billing` route and components remain available and fully intact; removal is deferred to a future parity cleanup task.
- **Task 4 Corrective Hardening (Receivable Filter/Sort & Pricing Truth)**:
  - `amount_due_only=true` is an additive all-time current receivable filter querying finalized statements with `outstanding_minor > 0` regardless of activity period boundaries (`period_start` / `period_end`).
  - Legacy `outstanding_only=true` remains backward compatible and strictly period-scoped.
  - `sort=amount_due` maps to all-time `receivables_amount_due_sum` to match the displayed table column; legacy `sort=outstanding` remains preserved on period-scoped `outstanding_sum`.
  - Authoritative current pricing is server-resolved (`current_pricing_version`) via `CommercialPricingVersionService::resolve`, never inferred from array position (`pricing_versions[0]`).
  - Future/scheduled pricing versions (`effective_from > now`) are distinguished with "Scheduled" badges in history and block conflicting supersede attempts until active.
  - Exact string-to-basis-points conversion (`percentToBasisPoints`) splits/pads decimal strings, rejecting negative values, exponentials, NaN, and >2 decimal places without floating-point rounding errors.
  - Initial fee rate starts completely blank without fabricating arbitrary percentages (e.g. 10%), and explicitly collects required commercial policy choices (billable sources, value components, discount treatment, fee bounds) rather than silently inventing them.

## SuperAdmin Finance Costs Workspace (Task 5)

- **Canonical Cost Workspace**:
  - `Finance -> Costs` (`/superadmin/finance?section=costs`) is the canonical internal cost workspace for SuperAdmin. It replaces the foundation placeholder and provides read-only visibility into internal AI provider costs.
  - It is strictly an EXPENSE / provider-cost workspace. It does not mix customer billing, commercial order fees, prepaid/postpaid balances, or customer receivables.
- **Cost Lifecycle & PKR Conversion Completeness Contract**:
  - Provider cost lifecycle operates in two asynchronous phases:
    1. Provider pricing populates `provider_cost_usd` with `cost_status = 'calculated'`.
    2. Financialization / FX conversion subsequently populates `provider_cost_pkr`.
  - A call with `cost_status = 'calculated'`, `provider_cost_usd` non-null, and `provider_cost_pkr = null` represents a call with a known authoritative USD provider cost but pending/unresolved PKR conversion.
  - Aggregate Rule: For each cost segment (`total`, `managed`, `byok`, `unclassified`), if ALL calculated USD calls have `provider_cost_pkr`, the summed PKR `Money` value is returned. If ANY calculated call has `provider_cost_pkr IS NULL`, `pkr` is returned as `null` and `pkr_unconverted_call_count > 0`. A partial PKR amount is NEVER returned or presented as complete.
  - Authoritative USD remains complete and always includes those calls.
  - Null monetary amounts are never converted or displayed as Rs. 0.00.
- **Provider Cost Unresolved vs. PKR Conversion Incomplete Separation**:
  - Genuinely unresolved provider cost (`metering_state IN ('prepared', 'incomplete')`, `cost_status IN ('pending', 'unresolved', 'error')`, or uncalculated pricing) means provider metering itself is untrusted. Tracked as `unresolved_cost_calls` and `unresolved_call_count`.
  - PKR conversion incomplete (authoritative USD is known, only PKR is pending) is NOT an unresolved provider cost error. It is tracked separately as `pkr_unconverted_call_count` and labeled "PKR Conversion Pending" / "PKR pending".
  - Calls with `cost_status = 'no_usage'` represent resolved zero billable usage: they contribute Rs. 0, do NOT increment unresolved counts, and do NOT increment `pkr_unconverted_call_count`.
- **Managed Provider Cost vs. BYOK Metered Cost Distinction**:
  - *Managed AI Provider Cost* (`provider_costs.managed`): Provider calls where `provider_mode = 'managed'`. Represents calculated provider cost for OrderPilot-managed Gemini usage derived from metered tokens and versioned Gemini pricing. It is NOT an invoice-reconciled record, cash spend, or settled Google bill. Headline cards render PKR primary + USD secondary when complete, or authoritative USD with explicit "PKR conversion pending for N call(s)." when incomplete.
  - *BYOK Metered Cost* (`provider_costs.byok`): Provider calls where `provider_mode = 'business_api'`. Represents calculated metered provider value executing under restaurant-owned Gemini API keys; explicitly labeled as NOT an OrderPilot provider expense.
  - *Total Metered Provider Cost* (`provider_costs.total`): The aggregate of all finalized, calculated provider calls across all modes (`managed` + `business_api` + any unclassified historical rows).
  - Legacy `internal_provider_cost` summed all calls without mode distinction and was misleadingly labeled; it remains in backend API responses for backward compatibility, but UI labels it as "Total Metered Provider Cost".
- **Historical Call Provider-Mode Attribution**:
  - Per-business cost breakdowns (`AiBillingController::adminBusinesses`) aggregate costs based on the individual call row's recorded `provider_mode`, NEVER retroactively inferred from the restaurant's current runtime AI configuration.
  - Switching a restaurant's runtime configuration between Managed and BYOK preserves accounting truth for historical calls.
- **Server-Backed Sorting & Date Boundaries**:
  - `GET /superadmin/ai/overview` and `GET /superadmin/ai/businesses` accept half-open `[date_from, date_to)` date range parameters.
  - `adminBusinesses` supports clean server-side sorting via correlated subqueries on `ai_provider_calls` (`name`, `managed_cost`, `total_cost`, `byok_cost`, `unresolved_cost`, `calls`) before pagination.
  - Cost sorting for `managed_cost`, `total_cost`, and `byok_cost` sorts by authoritative `provider_cost_usd`. This ensures businesses with pending PKR conversions are correctly sorted by authoritative cost and never drop to zero.
- **Absence of Non-AI Platform Expense Ledger**:
  - Repository inspection verified that NO database tables or authoritative ledgers exist for WhatsApp transport costs, cloud hosting/compute, storage, or third-party infrastructure expenses.
  - The UI explicitly renders an informational notice: *"Current authoritative cost tracking covers Gemini provider usage. Other platform operating expenses are not yet represented in this cost ledger."*
  - Zero values (e.g. "Platform Cost: Rs. 0") are NEVER fabricated.
- **Legacy Route Retention**:
  - Legacy `/admin/ai-usage` and its sub-views (Models & Pricing, Diagnostics) remain active and undisturbed for technical platform administration until Task 6.

## Task 6 — Technical AI Relocation & Information Architecture Invariants

- **Finance -> Costs** (`/admin/finance?section=costs`) is the canonical internal provider-cost analysis surface.
- **AI Monitoring** (`/admin/ai-monitoring`) is the canonical operational runtime monitoring surface.
- **AI Monitoring Tabs**: strictly `Businesses` and `Diagnostics` only. No Overview tab, no Models & Pricing tab, no Finance headline cost cards, and cost columns are removed from the business telemetry table.
- **Platform Settings -> AI Runtime** (`/admin/settings?section=ai-runtime`) is the platform/global technical AI authority. It owns the single global default model mutation, model catalog (`AiModelCatalogPanel`), provider pricing metadata, managed credential status/testing, and failover display.
- **Business 360 -> AI & Knowledge -> AI Configuration** (`/admin/businesses/{id}?tab=ai_knowledge&ai=configuration`) owns per-business Managed / BYOK selection, model overrides, and BYOK API key input/management.
- **Legacy Route Mapping**: `/admin/ai-usage` is legacy redirect-only using replace navigation:
  - `overview` -> `/admin/finance?section=costs`
  - `models` -> `/admin/settings?section=ai-runtime`
  - `businesses` / `diagnostics` / default -> `/admin/ai-monitoring`
- **BYOK Activation Semantics**: Activating BYOK mode (`business_api`) requires a usable business credential evaluated via canonical `BusinessAiCredentialResolver::hasValidCredential()`.
  - Credentials in `unverified` status with an encrypted non-empty secret remain usable -> ALLOWED.
  - Missing credentials, or credentials in `invalid` or `revoked` status -> REJECTED with HTTP 422 domain error.
- **Active BYOK Credential Removal Guard**: Deleting a BYOK credential requires the SAVED provider mode to be `managed`. Attempting to delete a credential while saved mode is `business_api` is rejected with HTTP 409 Conflict (`BYOK_CREDENTIAL_IN_USE`) without deleting the key. Merely changing an unsaved select dropdown in UI does not allow deletion.
- **Owner / Tenant Mutation Boundary**: All owner/tenant AI provider, model, and credential mutation endpoints remain retired/disabled (`410 FEATURE_DISABLED` / `410`). SuperAdmin is the single mutation authority.
- **Provider Pricing Copy**: Provider pricing metadata displays in Platform Settings as provider API pricing metadata for operational planning, explicitly distinct from restaurant or commercial customer pricing.
- **Audit Secret Safety**: Secret values (`encrypted_secret`, decrypted key, raw key) are never exposed in API responses or configuration audit records (`ai_configuration_audits`).

## Task 7 — Business 360 Truthfulness, Information Architecture, and De-Duplication Invariants

- **Canonical 7-Tab Information Architecture**:
  - The Business 360 workspace is reduced to exactly 7 canonical tabs:
    1. `overview`: Operational status strip, dynamic vertical performance, compact OrderPilot Billing summary, recent operations list.
    2. `users`: Authoritative business users and memberships.
    3. `whatsapp`: Socket transport status, diagnostic issues, live QR when ready, verified connection method.
    4. `ai_knowledge`: Operational AI overview, knowledge sources, and deep-linkable `ai=configuration` panel (`BusinessUsageApiPanel`).
    5. `plan_access`: Unified subscription tier details, plan entitlements, and SuperAdmin feature overrides.
    6. `activity`: "Recent Business Activity" operational event stream.
    7. `settings`: Factual, read-only configuration parameters.
  - **Removed Standalone Tabs**:
    - `commercial_billing` (belongs in Finance)
    - `features` (merged into `plan_access`)
    - `subscription` (merged into `plan_access`)
  - **URL Legacy Normalization**:
    - `tab=commercial_billing` -> `tab=overview` (with OrderPilot Billing summary visible)
    - `tab=features` -> `tab=plan_access`
    - `tab=subscription` -> `tab=plan_access`
    - Unknown/invalid tab -> `tab=overview`
    - Normalization uses replace navigation; deep links (`?tab=ai_knowledge&ai=configuration`) are preserved.

- **Finance vs Business 360 Separation (No Commercial Duplication)**:
  - Finance (`/admin/finance?section=restaurant-billing`) is the canonical commercial workspace for pricing versions, rate changes, pause/resume billing, statement generation, finalization, adjustments, and payment allocation.
  - Business 360 contains NO pricing mutation forms, statement finalization controls, or payment recording dialogs.
  - Business 360 Overview renders a read-only, compact **OrderPilot Billing Summary** (Billing Status, Current Fee Rate, Current Week Estimated Fee, Amount Due, Overdue) backed by `commercialBillingAdminApi.business(businessId)`.
  - The summary provides a direct deep link CTA: `Open in Finance` -> `/admin/finance?section=restaurant-billing&business_id={id}&detail_tab=overview`.
  - Commercial summary errors or missing data fail gracefully and independently without crashing the Business 360 page.
  - `BusinessCommercialBillingPanel.tsx` has zero production references and has been deleted.

- **Authoritative Membership & User Truth**:
  - `SuperAdminController::showBusiness()` returns user memberships using factual `business_members` table values:
    - `role`: derived from pivot `business_members.role` (owner, manager, staff, etc.), never hardcoded to Owner.
    - `status`: derived from pivot `business_members.is_active` (`active` or `disabled`).
    - `phone`: derived from `users.phone` (or null), never substituted with business contact phone.
    - `lastLoginAt`: returns `null` (since User has no authoritative login timestamp field). Never substituted with `updated_at`.
    - Frontend displays `Not available` when `lastLoginAt` is null.

- **Truthful Plan & Access Contract**:
  - `showBusiness()` exposes an additive `plan_access` block with actual `Subscription` model data:
    - `active_subscription`: contains `{ id, plan_id, plan_name, status, billing_cycle, amount, currency, starts_at, trial_ends_at, current_period_ends_at }`, or `null` if no active subscription exists.
    - No synthesized active status, monthly cycle, or amounts when `active_subscription == null`.
    - `requested_plan`: clearly distinguished from `active_subscription.plan_name` as pending review.
  - **Feature Entitlement Resolution**:
    - `planAccess`: derived from actual active plan (`$activeSub->plan->hasFeature($featureKey)`). If no active plan exists, `planAccess` is strictly `null`.
    - Frontend renders `planAccess === null` as `No active plan` rather than `false` / `Not Included`.
    - `adminOverride`: explicit SuperAdmin toggle (`true`, `false`, or `null`).
    - `finalAccess`: resolved effective entitlement after applying explicit overrides (`Effective Access = plan entitlement after explicit SuperAdmin override`).

- **WhatsApp Connection Truth**:
  - When no WhatsApp connection record exists, `connectionMethod` returns `null` and phone returns `null`.
  - The backend never infers or fabricates "Baileys Multi-Device" in the absence of a connection record.
  - Phone number is never populated with placeholder strings like "Linked".
  - Frontend renders `Not configured` when `connectionMethod` is null.

- **Activity Privacy & Terminology**:
  - Activity is explicitly labeled **Recent Business Activity** (never "Audit Trail" or "Audit Log", reserving those terms for canonical system audit stores).
  - Raw customer chat message contents (`body`) are NEVER included or exposed in Business 360 activity summaries.
  - Message events only expose safe metadata: `Customer message received`, `AI reply sent`, `Human reply sent`, and event direction.

- **Read-Only Settings (Fake Save Form Removed)**:
  - The previous unpersisted form with `alert('Business settings updated')` is completely removed.
  - Business 360 Settings renders an authoritative, clean, read-only configuration view (Name, Type, Phone, Address, Timezone, Currency, ID/Slug, Created Date).
  - No fake inputs or fake save buttons exist.

- **Impersonation Handshake Contract**:
  - SuperAdmin "View as Business" requires a verified backend handshake before any local session state mutation.
  - Action sequence:
    1. Call backend `superAdminApi.impersonateStore(business.id)`.
    2. Validate response confirms the requested business context (`res.business.id === business.id`).
    3. Only upon verification, write `orderpilot_business_id`, `orderpilot_impersonating_from_admin`, and `orderpilot_impersonated_business_name` to `localStorage` and navigate to `/dashboard`.
    4. On handshake failure/error, localStorage is untouched, no navigation occurs, and an inline error is surfaced.
  - Destructive actions (Archive, Delete Permanently) are grouped under "More Actions" overflow and retain explicit confirmation modals.

## Weekly bill PDF document & async generation foundation (Task 10A.4A)

- **PDF Generation Pipeline**:
  - Library: `dompdf/dompdf` (v3.1.6) used directly without external microservices or wrappers. Remote asset fetching is explicitly disabled (`isRemoteEnabled = false`), using standard PDF core fonts (`Helvetica`).
  - Lifecycle Table: `commercial_statement_documents` decouples generation state and file metadata from the accounting statement.
    - Schema: `id` (UUID), `business_id` (FK), `business_billing_statement_id` (FK), `document_type` (`weekly_bill_pdf`), `status` (`queued`, `generating`, `ready`, `failed`), `snapshot` (JSON), `storage_disk`, `storage_path`, `content_sha256` (64-char hex), `requested_at`, `generated_at`, `failed_at`, `last_error`.
    - Constraints: `UNIQUE(business_billing_statement_id, document_type)` enforces one PDF document per finalized statement; indexed on `(business_id, status)`.
  - Binary PDF bytes are stored on private disk, never in database rows.

- **Platform Policy Integration & Finalization Invariants**:
  - When `pdf_generation_enabled = false`: statement finalizes normally; zero document rows are created.
  - When `pdf_generation_enabled = true`: queued document row is created within the SAME accounting transaction as finalization, capturing the issue-time immutable snapshot.
  - Accounting transaction NEVER renders the PDF.
  - After-commit dispatch: `GenerateCommercialStatementPdf` job is dispatched only after successful DB commit (`DB::afterCommit`). Dispatch failure is caught and logged safely without invalidating or rolling back statement finalization.
  - Enabling toggle later does NOT retroactively create document requests for previously-finalized statements.

- **Immutable Issue-Time Snapshot & Pricing Truthfulness**:
  - Document snapshot captures only issue-time data needed to render the bill:
    - Statement financial values: `billable_orders`, `eligible_order_value_minor`, `gross_fee_minor`, `adjustments_minor`, `final_payable_minor`, `currency`, `period_start`, `period_end`, `finalized_at`, `due_at`.
    - Business details: `id`, `name`, `slug`, `timezone`.
    - Truthful rate snapshot: unique `rate_snapshot_basis_points` from included `OrderBillingEntry` records, sorted ascending.
    - Exact `receiving_accounts_snapshot` written to statement.
  - Rendering semantics for pricing:
    - 0 unique rates: fee rate line omitted.
    - 1 unique rate: "Fee Rate: X%".
    - >1 unique rates: "Fee Rates Applied: X%, Y% (applied per order)".
  - PDF represents AMOUNT DUE AT ISSUE; never includes live settlement, collection status, or fluctuating balance data.
  - Snapshot is completely immutable: subsequent business name updates, receiving account alterations, or pricing version changes do not affect existing document snapshots.

- **Private Storage Security**:
  - Deterministic path: `commercial-statements/{business_id}/{statement_id}.pdf`.
  - Config key: `COMMERCIAL_BILLING_STATEMENT_PDF_DISK` (`statement_pdf_disk` in `config/commercial_billing.php`).
  - Strict validation: rejects disks named `public` or declaring `visibility = 'public'` with `COMMERCIAL_STATEMENT_PDF_PUBLIC_DISK_FORBIDDEN`.
  - SHA-256 digest is calculated upon successful render/storage and persisted to `content_sha256`.

- **Lifecycle, Idempotency & Failure Recovery**:
  - Valid transitions: `queued -> generating -> ready`.
  - Generation failure: `generating -> failed`, updating `failed_at` and recording sanitized message in `last_error` (no stack traces or secrets). Statement accounting remains completely untouched.
  - Recovery: `failed -> generating -> ready` upon re-dispatch.
  - Idempotency: repeated generation of a `ready` document with existing file on disk is an immediate no-op. If file is deleted from disk, generator safely re-creates it from the immutable snapshot.
  - Repeated statement `finalize()` calls never duplicate documents.

- **Statement Read Contract**:
  - `CommercialReadService::statement()` exposes safe PDF metadata:
    - `pdf: null` when no document exists.
    - `pdf: { status: 'queued|generating|ready|failed', generated_at: string|null, available: bool }`.
  - Internal filesystem details (`storage_disk`, `storage_path`, `last_error`) are never exposed to clients.

## PDF Pipeline Concurrency, Recovery & Snapshot Hardening (Task 10A.4A1)

- **Exact Receiving Account Snapshot Reuse**:
  - `snapshot['receiving_accounts']` strictly reuses `statement.receiving_accounts_snapshot` verbatim (`===`).
  - No live `CommercialReceivingAccount` rows are queried or enriched during document creation or PDF generation.
  - Mutations or deactivations of live receiving accounts do not affect document snapshot or rendered accounts.

- **Business-Local Date Rendering from Snapshot Timezone**:
  - Dates (`period_start`, `period_end`, `finalized_at` as issue date, `due_at`) are rendered in the business-local timezone stored in `snapshot.business.timezone` (defaulting to UTC).
  - The live `Business` model is never queried during rendering; mutating live business timezone does not alter date display.
  - Inclusive weekly display: exclusive UTC boundary `period_end` (Monday 00:00:00 UTC) is converted to local time and decremented by one second (`subSecond()`) for the user-facing period label (e.g. `28 Sep 2026 – 4 Oct 2026`), matching Monday–Sunday business expectations while preserving exact `[start, end)` timestamps in the snapshot.

- **Atomic Job Claim Algorithm**:
  - To prevent duplicate concurrent job execution or race conditions across queue workers, `CommercialStatementPdfService::generate` claims the document inside a short DB transaction using `lockForUpdate()`:
    1. If `READY` and file exists on disk: returns immediately as a no-op without rendering.
    2. If `GENERATING` and recent ($\le 300$ seconds): another worker owns the generation; returns immediately as a no-op.
    3. If `QUEUED`, `FAILED`, stale `GENERATING` ($> 300$ seconds), or `READY` with missing file on disk: updates status to `GENERATING`, clears `last_error` and `failed_at`, commits the transaction, and proceeds to render.
  - The DB row lock is released *before* Dompdf rendering begins, ensuring database connection pools and row locks are not held during PDF rendering or disk I/O.

- **Queue Retry & Safe Error Storage**:
  - `GenerateCommercialStatementPdf` job configures bounded retries: `$tries = 3`, `$backoff = 30` seconds, `$timeout = 120` seconds.
  - On render or storage exception:
    - Sanitizes the error message (`Str::limit(strip_tags(...), 500)`) without stack traces, database credentials, or disk secrets.
    - Marks document `FAILED`, sets `failed_at = now()`, persists sanitized `last_error`.
    - Rethrows the exception so Laravel queue retry mechanics remain active.
    - Statement accounting state is completely untouched.

- **Stranded & Stale Claim Recovery Command & Scheduler (Task 10A.4A2)**:
  - Artisan command: `commercial:recover-statement-pdfs {--threshold-minutes=2} {--limit=50}`.
  - Dual recovery scope:
    1. `QUEUED` PDF documents older than the safety threshold (`requested_at <= now() - threshold_minutes`, default 2 minutes).
    2. `GENERATING` PDF documents whose worker claim is stale (`updated_at <= now() - STALE_GENERATING_TIMEOUT_SECONDS`, 300 seconds), protecting against hard-crashed or timed-out workers.
  - `FAILED` documents are intentionally NOT automatically redispatched forever by this periodic command; they participate in bounded queue retries (`$tries = 3`).
  - Selection is bounded by `--limit` with deterministic ordering (`requested_at ASC, id ASC`).
  - Dispatches normal `GenerateCommercialStatementPdf` jobs without direct inline status mutations; atomic DB row claims in `generate()` remain the authority.
  - Does NOT generate PDFs synchronously; does NOT touch accounting statements; does NOT retroactively create document rows for old finalized statements that never had a document request.
  - Distinct console reporting: `queued_dispatched`, `stale_generating_dispatched`, `failed_dispatches`.
  - Scheduled in `routes/console.php`:
    - `everyFiveMinutes()`
    - `withoutOverlapping(10)`
    - `onOneServer()`
    - `name('commercial-statement-pdf-recovery')`

## Authenticated Weekly Bill PDF Download & Authorization (Task 10A.4B)

- **Dedicated Bounded Service**:
  - `App\Domain\CommercialBilling\CommercialStatementPdfDownloadService` encapsulates verification, disk safety, integrity checking, self-healing dispatch, and streaming HTTP responses.
  - Authorization and business scoping remain strictly outside the storage service, resolved by controllers before download dispatch.

- **Route Endpoints & Strict Authorization**:
  - **Tenant Route**: `GET /api/v1/billing/statements/{statement}/pdf`
    - Middleware: `auth:sanctum`, `tenant`, `business.member`, `business.role:owner,manager`.
    - Scoped strictly to `CurrentBusinessResolver::id()`.
    - Operator role returns `403 Forbidden`. Unauthenticated requests return `401 Unauthorized`.
  - **SuperAdmin Route**: `GET /api/v1/superadmin/commercial-billing/businesses/{business}/statements/{statement}/pdf`
    - Middleware: `auth:sanctum`, `EnsureSuperAdmin`.
    - Route model verification: confirms `statement.business_id === route.business.id` and document `business_id === route.business.id`.
    - Mismatched route business and statement IDs return safe `404 Not Found`.

- **Download Eligibility & Invariants**:
  - A PDF is downloadable ONLY when:
    1. Statement is in `statement_status = 'finalized'`. Open/draft statements are rejected.
    2. Weekly document exists with `document_type = 'weekly_bill_pdf'`.
    3. Document status is `ready`.
    4. Stored disk is configured and private (public disks or disks with `visibility = 'public'` fail closed).
    5. Backing object exists on disk and is non-empty.
    6. Bytes begin with `%PDF-` file signature.
    7. SHA-256 of read bytes matches persisted `content_sha256` using constant-time `hash_equals()`.
  - Internal filesystem details (`storage_disk`, `storage_path`, `content_sha256`, `last_error`) are NEVER exposed in HTTP headers or JSON.

- **Integrity Verification & Corrupt/Missing File Recovery**:
  - If a `ready` document is missing from disk, has an invalid signature, or fails checksum verification:
    - Accounting statements are completely untouched (zero financial mutation).
    - Inside a DB transaction with row locking (`lockForUpdate()`), status transitions from `ready` to `queued` (preventing concurrent duplicates and ensuring the generator's `ready + existing file` no-op check does not block regeneration).
    - Dispatches `GenerateCommercialStatementPdf` after commit to asynchronously heal the file.
    - Returns generic safe `404 Not Found` (`COMMERCIAL_STATEMENT_PDF_UNAVAILABLE`).
    - No second document row is ever created.
    - Generation failures participate in standard queue retries (`$tries = 3`) and transition to `failed` without creating infinite HTTP request retry loops.

- **HTTP Response & Attachment Headers**:
  - Successful download returns `HTTP 200`:
    - `Content-Type: application/pdf`
    - `Content-Disposition: attachment; filename="orderpilot-weekly-bill-{sanitized_statement_number}.pdf"`
    - `X-Content-Type-Options: nosniff`
    - `Cache-Control: private, no-store`
    - `Content-Length: {byte_count}`
  - Safe filename generation strips path separators (`/`, `\`), control characters, and quotes, preventing header injection.

- **Uniform Unavailable Response Semantics**:
  - Consistent `404 Not Found` response with `ApiResponse::error('COMMERCIAL_STATEMENT_PDF_UNAVAILABLE', 'Statement PDF is temporarily unavailable.', 404)` is returned for:
    - Non-existent statement
    - Cross-tenant statement requests
    - Non-finalized (open) statements
    - Missing document
    - Queued, generating, or failed document states
    - Corrupt file or checksum mismatch
  - Cross-tenant requests never reveal whether another business has generated a PDF.

- **Historical Toggle Semantics**:
  - `pdf_generation_enabled` toggle controls automated document creation at statement finalization only.
  - Historical `ready` PDFs remain downloadable even if SuperAdmin subsequently disables the platform toggle (`pdf_generation_enabled = false`).

## Commercial Billing Reminder Engine & Dashboard History (Task 10A.5A)

- **Dedicated Bounded Service**:
  - `App\Domain\CommercialBilling\CommercialBillingReminderService` encapsulates reminder stage evaluation, business+currency pending payment coverage, idempotent reminder event recording, and dashboard payment/reminder state derivation.
  - Channel-agnostic event layer: dashboard and backend only for this phase; WhatsApp delivery is strictly deferred to a separate dedicated adapter (never reuse restaurant customer-facing `WhatsAppConnection`).

- **Authoritative Platform Policy**:
  - `reminders_enabled` boolean added to `commercial_billing_platform_settings` (approved default `true`).
  - Read-only fixed V1 cadence exposed via `GET /api/v1/superadmin/commercial-billing/setup/policy`:
    - `bill_ready`: immediate on finalization
    - `pre_due`: 2 calendar days before due date
    - `due`: on due date
    - `overdue_3`: 3 calendar days overdue
    - `overdue_7`: 7 calendar days overdue
  - Attempts to mutate cadence fields (`pre_due_days`, `overdue_days`, `due_date`, `bill_ready`, `schedule`, `automatic_reminders`, `editable_schedule`) are rejected with `422 Unprocessable Entity`.
  - SuperAdmin may toggle `reminders_enabled` with required reason and structured audit logging in `commercial_platform_policy_audits`.

- **Immutable Reminder Event Schema (`commercial_billing_reminder_events`)**:
  - `id` (UUID primary key), `business_id` (FK -> businesses), `business_billing_statement_id` (FK -> business_billing_statements).
  - `event_type`: `bill_ready`, `pre_due`, `due`, `overdue_3`, `overdue_7`.
  - `title`, `message`, `currency` (3), `amount_due_minor`, `due_at` (nullable), `pending_payment_minor` (default 0), `payment_coverage_state` (`none`, `partial`), `created_at`.
  - Unique constraint: `UNIQUE(business_billing_statement_id, event_type)` ensures strict idempotency and safe concurrent execution.
  - Indexes: `(business_id, created_at)` and `(business_billing_statement_id, created_at)`.
  - Immutable: past events are never edited, overwritten, or deleted when payment states change.

- **Bill Ready Event Semantics**:
  - Integrated directly into `CommercialStatementService::finalize()`.
  - Evaluates `reminders_enabled`: if true, creates exactly one `bill_ready` event using finalized statement values (statement number, final payable/outstanding-at-issue amount, currency, due date).
  - Repeated `finalize()` calls are idempotent and never duplicate `bill_ready`.
  - If reminders are disabled at finalization, `bill_ready` is not created and is NEVER retroactively created when reminders are re-enabled later.

- **Business-Local Calendar Date Semantics**:
  - Reminder calculations and message text use the restaurant's local timezone (`business.timezone`, fallback `UTC`).
  - Pre-due triggers when `local_today == local_due_date - 2 days`.
  - Due triggers when `local_today == local_due_date`.
  - Overdue 3 triggers when `local_today >= local_due_date + 3 days` and `< local_due_date + 7 days`.
  - Overdue 7 triggers when `local_today >= local_due_date + 7 days`.
  - Server UTC time is never accidentally used for stage boundaries or presentation strings; reminder title/message formats the date in the validated business timezone, while API/DB `due_at` remains the authoritative ISO UTC timestamp.

- **Missed-Run / Current-Stage Semantics**:
  - The engine determines the single HIGHEST CURRENT APPLICABLE stage for each statement.
  - If the scheduler was offline and runs on Day +8, only `overdue_7` is created; it does NOT backfill `pre_due`, `due`, and `overdue_3`.
  - If the highest current stage event already exists, the statement is safely skipped with zero duplicates.

- **Pending Payment Coverage & Suppression**:
  - Pending payments are evaluated at the BUSINESS + CURRENCY level (never allocated to individual statements until SuperAdmin verification).
  - `business_outstanding_minor`: sum of `outstanding_minor` for finalized statements in that currency.
  - `pending_payment_minor`: sum of `amount_minor` for `CommercialPayment` in `pending_verification` for that business/currency.
  - `FULL PENDING COVERAGE` (`pending >= outstanding`):
    - Completely suppresses aggressive unpaid reminders (`pre_due`, `due`, `overdue_3`, `overdue_7`).
    - Dashboard reports `payment_awaiting_verification` with truthful message: "Payment submitted — awaiting verification."
    - Accounting outstanding is NEVER reduced until payment is verified.
  - `PARTIAL COVERAGE` (`0 < pending < outstanding`):
    - Emits current-stage reminder with `payment_coverage_state = 'partial'` and `pending_payment_minor`.
    - Message explicitly explains payment is submitted for verification, accounting outstanding remains due until verified, and further action may be required.
    - Never subtracts unverified payment from accounting amount due.
  - `REJECTION / RESUME`:
    - When pending payment is rejected after previously suppressing reminders, subsequent engine runs evaluate the current date again and emit only the CURRENT applicable stage (e.g. `overdue_3` or `overdue_7`), never a burst of historical stages.

- **Settled Statements & Reversals**:
  - Statements with `outstanding_minor <= 0` are excluded from scheduled reminders. Verified payment stopping outstanding stops future reminders.
  - Reversals restoring positive outstanding allow the next current applicable reminder stage to be created.

- **Read APIs**:
  - **Tenant Route**: `GET /api/v1/billing/reminders`
    - Middleware: `tenant`, `business.member`, `business.role:owner,manager`. Operator denied (`403`).
    - Returns current dashboard payment/reminder state, root amounts (never combined across currencies), per-currency breakdown, `latest_event`, and bounded event history (`limit 50`).
  - **SuperAdmin Route**: `GET /api/v1/superadmin/commercial-billing/businesses/{business}/reminders`
    - Middleware: `auth:sanctum`, `EnsureSuperAdmin`.
    - Returns read-only reminder state and event history for the requested business.

- **Hourly Scheduler**:
  - Scheduled command: `commercial:process-billing-reminders` running `hourly()`, `withoutOverlapping(15)`, `onOneServer()`, `name('commercial-billing-process-reminders')`.
  - Chunks eligible businesses (`chunk-size = 100`) and wraps each in an isolated try-catch so one broken business cannot block others.

---

### Commercial Account Limit & Exposure Foundation (Task 10A.6A)

- **Dedicated Control Schema**:
  - Table: `commercial_billing_account_controls`
  - Columns:
    - `id` UUID primary key
    - `business_id` UUID FK `businesses`, cascade delete, UNIQUE (strictly one control per restaurant)
    - `account_limit_minor` unsignedBigInteger nullable (null indicates unconfigured limit; zero rejected)
    - `currency` string(3) snapshots business currency at time of configuration
    - `created_at`, `updated_at` timestamps
  - Model: `CommercialBillingAccountControl` (`BelongsToBusiness`, `HasUuid`, `HasFactory`).
  - Relationship: `Business::commercialBillingAccountControl()`.

- **Exposure Definition (`CommercialAccountExposureService`)**:
  - Calculated **PER CURRENCY**. Currencies are NEVER added together mathematically.
  - Core formula:
    `exposure_minor = finalized_outstanding_minor + unbilled_accrued_minor`
  - **Finalized Outstanding Component**:
    - Sum of `business_billing_statements.outstanding_minor` where `business_id` matches, `statement_status = 'finalized'`, `currency` matches, and `outstanding_minor > 0`.
    - Verified payments reduce statement outstanding via canonical accounting; pending or rejected payments never reduce finalized outstanding; reversals restore outstanding.
  - **Unbilled Accrued Fees Component**:
    - Sum of `order_billing_entries.fee_amount_minor` where `business_id` matches, `billing_status = 'charged'`, `currency` matches, and `whereDoesntHave('statementItem')`.
    - Canonical statement-item membership check prevents double-counting charged entries already claimed into finalized statements.
    - Pending or excluded entries do not contribute.
  - **Unbilled Adjustments Component**:
    - Sum of `billing_adjustments.amount_minor` where `business_id` matches, `currency` matches, and:
      - (A) Adjustment is linked to an OPEN commercial statement, OR
      - (B) Adjustment is linked to a CHARGED entry not claimed by any statement item (`whereDoesntHave('statementItem')`).
    - Handled via single query with `OR` grouping so each row is counted exactly once even if linked to both.
    - Reversals naturally reduce via signed `amount_minor`.
    - Clamped: `unbilled_accrued_minor = max(0, unbilled_charged_fee_minor + unbilled_adjustments_minor)`.
    - Clamping ensures negative future adjustments never erode or reduce finalized debt.

- **Limit State Semantics**:
  - When no control exists or `account_limit_minor === null`:
    - `state = "not_configured"`, `configured = false`, `account_limit = null`, `remaining_headroom_minor = null`, `over_limit_minor = null`.
  - When control exists with non-null `account_limit_minor`:
    - `configured = true`.
    - `exposure_minor <= account_limit_minor` => `state = "within_limit"`, `remaining_headroom_minor = max(0, limit - exposure)`, `over_limit_minor = 0`.
    - `exposure_minor > account_limit_minor` => `state = "limit_exceeded"`, `remaining_headroom_minor = 0`, `over_limit_minor = exposure - limit`.
    - Exact rule: Equality (`exposure == limit`) is `within_limit`. Exceeded requires strictly `exposure > limit`.

- **Multi-Currency Reporting**:
  - Account limit evaluation applies to the control's snapshot currency.
  - Any exposure in other currencies across statements, entries, or adjustments is reported separately in `other_currency_exposure` array and never merged mathematically.

- **SuperAdmin APIs**:
  - `GET /api/v1/superadmin/commercial-billing/businesses/{business}/account-limit`
  - `PATCH /api/v1/superadmin/commercial-billing/businesses/{business}/account-limit`
    - Input: `account_limit_minor` (nullable, integer >= 1), `reason` (required, string, 1-500 chars).
    - Setting positive value creates/updates control row, snapshots business currency, records `account_limit_updated` audit.
    - Setting `null` sets `account_limit_minor = null`, records `account_limit_cleared` audit.
    - Also exposed in `GET /api/v1/superadmin/commercial-billing/businesses/{business}` under `account_limit`.
    - List endpoint `GET /api/v1/superadmin/commercial-billing/businesses` deliberately avoids per-row exposure queries in this task to prevent N+1 overhead.

- **Atomicity & Currency Hardening (Task 10A.6A1)**:
  - Dedicated service: `CommercialAccountLimitService::update()`.
  - **Transaction & Lock Ordering**:
    - Atomic `DB::transaction` wraps target Business lock (`whereKey($businessId)->lockForUpdate()`), existing control row lock (`where('business_id', $businessId)->lockForUpdate()`), control create/update, and `CommercialAuditRecord` creation.
    - If audit creation fails or any exception occurs, the account-limit mutation completely rolls back.
  - **Currency Snapshot & Preservation Invariants**:
    - *First configuration*: Snapshots restaurant's current `business.currency` (e.g. PKR).
    - *Existing configured control*: When updating an existing configured limit (e.g. 6,000,000 -> 8,000,000), `control.currency` is strictly PRESERVED, even if `business.currency` was changed to another currency later.
    - *Clear + Reconfigure*: Setting `account_limit_minor = null` clears the configured limit (`not_configured`). A subsequent configuration after clearing is a fresh configuration that snapshots the restaurant's CURRENT business currency.
  - **Limit Evaluation Currency**:
    - Account limit comparison is strictly evaluated against `control.currency`, NEVER a mutated `business.currency`.
  - **Multi-Currency Discovery**:
    - Currency discovery explicitly collects `primaryCurrency`, `business.currency`, `control.currency`, and all currencies from finalized statements, charged order entries, and billing adjustments. Real exposures in any currency are always surfaced in `other_currency_exposure` and never mathematically combined.

- **Tenant Read API**:
  - `GET /api/v1/billing/overview` exposes read-only `account_protection`:
    - `configured`, `state`, `account_limit`, `exposure`, `remaining_headroom_minor`, `over_limit_minor`.
    - Internal audit details are strictly excluded from tenant visibility.
    - Protected by `business.role:owner,manager` middleware (operator denied `403`).

- **Strict No-Enforcement Invariant**:
  - `limit_exceeded` is purely a financial calculation state in Task 10A.6A.
  - Exceeding limit does NOT mutate `business.is_active` or `commercial_billing_status`.
  - It does NOT block login, order placement, order completion, statements, payments, or owner dashboard. Enforcement is strictly reserved for Task 10A.6B.

## Manual Commercial Restriction & New Billable Order Intake Guard (Task 10A.6B)

- **Locked Product Rule (No Automatic Restriction or Unrestriction)**:
  - `limit_exceeded` is strictly a financial state (`exposure > account_limit`). It NEVER automatically restricts anything.
  - Commercial restriction is a separate, manual human decision made by SuperAdmin.
  - Flow: Limit Exceeded -> SuperAdmin reviews -> SuperAdmin manually sets `restricted = true`.
  - When verified payments lower exposure below account limit: NO automatic unrestriction. Restaurant remains Restricted until SuperAdmin explicitly sets `restricted = false`.
  - There are NO jobs, listeners, observers, or schedulers modifying `is_restricted`.

- **Operational Meaning of Restricted**:
  - **BLOCKED**: Creation of NEW orders from OrderPilot-managed billable channels:
    - WhatsApp AI (`whatsapp_ai`)
    - Table QR / Storefront (`table_qr`, `qr_menu`)
    - Web / Storefront / Online billable channels (`web`, `storefront`, `online`)
  - **ALLOWED**:
    - Existing orders continue normally through full Kanban workflow (`new` -> `confirmed` -> `preparing` -> `ready` -> `completed`).
    - Payment verification and cash settlement for existing orders.
    - Public status tracking for already-created QR orders (`GET /orders/{orderId}/status`).
    - Restaurant Owner / Manager dashboard access and navigation.
    - Finance & Billing reads (`GET /api/v1/billing/overview`, statements, PDF downloads).
    - Commercial payment submission, proof uploads, verification, rejection, reversal.
    - Menu browsing / Storefront catalog access.
    - Dashboard / manual non-billable order creation (`source = 'dashboard'` / `manual` / `pos` / `admin`).

- **Non-Negotiable Isolation Invariants**:
  - STRICTLY DO NOT mutate `business.is_active = false`. Commercial restriction is NOT global restaurant suspension.
  - DO NOT repurpose `commercial_billing_status = paused`. Paused billing has distinct billing semantics.
  - Restriction state is tracked in dedicated columns on `commercial_billing_account_controls`.

- **Database Schema (`2026_10_04_000019_add_restriction_to_commercial_billing_account_controls.php`)**:
  - Added to `commercial_billing_account_controls`:
    - `is_restricted` boolean NOT NULL default false, indexed.
    - `restricted_at` timestamp nullable.
    - `restricted_by_id` foreignUuid nullable references `users.id` nullOnDelete().
    - `restriction_reason` string(500) nullable.
  - Current operational state lives on `commercial_billing_account_controls`.
  - Complete historical restriction / unrestriction events remain in `CommercialAuditRecord` (`account_restricted` and `account_unrestricted`).

- **Domain Services & Locking Order**:
  - `CommercialAccountRestrictionService::update(string $businessId, array $data, string $actorId)`:
    - Atomic `DB::transaction`.
    - **Canonical Lock Order**:
      1. Lock `Business` row (`whereKey($businessId)->lockForUpdate()->firstOrFail()`).
      2. Lock `CommercialBillingAccountControl` row (`where('business_id', $businessId)->lockForUpdate()->first()`).
    - **Restrict Eligibility (`restricted = true`)**:
      - Requires configured account limit; otherwise `422 COMMERCIAL_ACCOUNT_LIMIT_NOT_CONFIGURED`.
      - Requires current financial state `limit_exceeded`; otherwise `422 COMMERCIAL_ACCOUNT_RESTRICTION_REQUIRES_LIMIT_EXCEEDED`.
      - Already restricted => `422 COMMERCIAL_ACCOUNT_RESTRICTION_NO_CHANGE` (no audit, no timestamp mutation).
      - Populates `is_restricted = true`, `restricted_at = now()`, `restricted_by_id = $actorId`, `restriction_reason = $reason`.
      - Writes `account_restricted` audit with full snapshots inside the same transaction.
    - **Unrestrict Eligibility (`restricted = false`)**:
      - Permitted regardless of current exposure level.
      - Already unrestricted => `422 COMMERCIAL_ACCOUNT_RESTRICTION_NO_CHANGE`.
      - Populates `is_restricted = false`, nulls operational fields.
      - Writes `account_unrestricted` audit inside the same transaction.

- **Central Order Intake Guard (`CommercialOrderIntakeGuard`)**:
  - Evaluates whether new order intake is permitted based on source channel and restriction state.
  - Managed billable channels: `CommercialSourceNormalizer::WHATSAPP_AI`, `CommercialSourceNormalizer::TABLE_QR`, `CommercialSourceNormalizer::WEB`.
  - Non-billable channels (`manual`, `dashboard`, `pos`, `admin`) are always permitted without database restriction checks.
  - **Concurrency Boundary**: Executed inside order-creation transactions AFTER the `Business` row is locked `FOR UPDATE`.
  - **Idempotency Invariant**:
    - Idempotency replay check for existing orders executes BEFORE the restriction guard.
    - If a valid existing order is found for the idempotency key, it is returned successfully even if the restaurant is currently restricted.
    - Only genuinely NEW order creation encounters the intake restriction guard.

- **Channel Integrations & Customer Debt Privacy**:
  - **Storefront Table QR (`StorefrontController::placeOrder`)**:
    - Executed after Business row lock and after idempotency check.
    - If restricted, throws `CommercialOrderRestrictedException`. Transaction aborts immediately.
    - Returns HTTP 403 with `error.code = 'ORDERING_TEMPORARILY_UNAVAILABLE'` and safe message:
      *"New online orders are temporarily unavailable for this restaurant. Please contact the restaurant directly."*
    - Zero side effects: no `RestaurantOrder`, no `RestaurantOrderItem`, no `Customer`, no sequence increment, no tracking tokens.
    - Debt, account limit, or billing details are never leaked publicly.
  - **WhatsApp AI (`RestaurantOrderService::createFromCart`)**:
    - Executed after Business row lock and after idempotency check.
    - If restricted, throws `CommercialOrderRestrictedException` (`ORDERING_TEMPORARILY_UNAVAILABLE`).
    - Zero side effects: no `RestaurantOrder`, cart remains `active` (not converted), order sequence is not incremented.

- **Read Contracts**:
  - **SuperAdmin (`CommercialAdminReadService` & `/account-limit`)**:
    - Returns full restriction object: `state` (`restricted`/`unrestricted`), `is_restricted`, `new_billable_orders_allowed`, `restricted_at`, `reason`, `restricted_by_id`.
  - **Tenant (`CommercialReadService` & `/billing/overview`)**:
    - Returns masked safe restriction object under `account_protection.restriction`: `state`, `is_restricted`, `new_billable_orders_allowed`, `restricted_at`.
    - Internal `reason` / `restriction_reason` and `restricted_by_id` are strictly withheld from restaurant tenants.
