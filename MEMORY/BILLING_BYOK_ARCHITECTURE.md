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
