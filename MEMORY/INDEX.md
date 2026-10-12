# MemPalace Symbolic Index - OrderPilot v2

This document provides a dense, token-efficient symbolic index of the OrderPilot v2 architecture. LLM agents should scan this layer to locate component boundaries, entity keys, and active invariants.

> **Current billing/BYOK override (2026-09-30):** Historical Task 1-12 entries below are retained as chronology, not current product behavior. The authoritative current implementation is [Billing and BYOK Architecture](BILLING_BYOK_ARCHITECTURE.md). Commercial Billing is the sole customer-billing ledger; AI & Platform Costs is internal-only. Owners cannot mutate AI provider/model/BYOK settings. SuperAdmins can manage BYOK and the managed global model, and those settings drive runtime. Exactly one ECS scheduler service runs `schedule:work`; legacy AI statement generation is not scheduled.

---

## 🦅 WINGS (System Entities)

```
§ W-01/BACKEND   @e orderpilot-laravel ~src=backend ~db=postgresql/sqlite ~cache=redis ~port=8000
§ W-02/FRONTEND  @e react-vite-spa ~src=frontend ~style=tailwind ~state=zustand-react-query
§ W-03/GATEWAY   @e whatsapp-gateway ~src=backend/whatsapp-gateway ~proto=ws/meta-cloud ~stateless
§ W-04/CHATBOT   @e native-chatbot-engine ~src=backend/app/Domain/AI ~runtime=configured-gemini-model
§ W-05/DATABASE  @e postgresql ~schema=database/migrations
```

---

## 🏛️ CANONICAL DOMAIN SERVICES (Sources of Truth)

1. **Business Profile**: `App\Domain\Business\Services\BusinessProfileService` (Reads `businesses` table; unconfigured fields return `null`).
2. **Operating Hours**: `App\Domain\Business\Services\BusinessOperatingHoursService` (Reads `business_hours` table; absolute interval evaluation for overnight schedules).
3. **Payment Configuration**: `App\Domain\Business\Services\BusinessPaymentMethodService` (Reads `businesses.metadata['payment_settings']`; domain validation for orders).
4. **Order Management & Pricing**: `App\Domain\Restaurant\Services\RestaurantOrderService` (Single pricing engine; compound unique `(business_id, idempotency_key)` & `(business_id, order_number)`; canonical `matched_zone_name` persistence in `restaurant_orders.area`).
5. **Cart Consistency**: `App\Domain\Restaurant\Services\RestaurantCartService` (DB transaction with `Conversation::lockForUpdate()`; multi-item add-on routing; `available_add_ons` dynamic querying from DB; addon merge/replace/remove).
6. **Capabilities & Tool Gates**: `App\Domain\AI\Services\EffectiveCapabilitiesResolver` (Filters tool registry; physical tool exclusion).
7. **AI State Snapshot**: `App\Domain\AI\Services\ConversationStateSnapshotService` (Fresh database state snapshot before each LLM turn; explicit `active_cart` and `latest_placed_order` separation).
8. **Knowledge RAG**: `App\Domain\Knowledge\Services\VectorSearchService` & `NativeKnowledgeIndexer` (Generational index `current_generation_id`; provider compatibility checks).
9. **Secret Sanitization**: `App\Services\SensitiveDataRedactor` (Boundary redaction for URLs, tokens, keys, exceptions).
10. **Delivery Fee Resolver**: `App\Services\DeliveryZoneService` (Canonical resolver: `null` = unconfigured, `0` = free, `>0` = paid; zone matching and min order).
11. **Order Authorization Context**: `App\Domain\Restaurant\Services\OrderAuthorizationContext` (Server-side capability derivation for manual overrides and discounts).
12. **Customer Choice Grounding**: `App\Domain\AI\Services\CustomerChoiceGrounder` (Variant distribution allocation with safe aliases; add-on, payment, and fulfillment grounding; pending clarification TTL & invalidation; conversation-level `greeted_at` tracking).
13. **System Prompt Composition**: `App\Domain\AI\Services\SystemPromptComposer` (Universal, vertical-neutral prompt composer; enforces authority hierarchy: safety > canonical backend > validation > vertical profile > custom instructions > preferences > RAG; purged concrete inventory examples).
14. **Conversation Session Boundary & Reset**: `App\Domain\AI\Services\ConversationSessionManager` (Enforces configurable idle session boundary e.g. 24h via `AI_CONVERSATION_IDLE_HOURS`; marks stale carts `abandoned`; clears ephemeral pending clarification, fulfillment, and greeting state; intercepts exact normalized reset commands before Gemini without cancelling placed orders or altering human takeover).
15. **Restaurant RBAC & Middleware**: `App\Domain\Restaurant\Services\RestaurantRbacService` & `App\Http\Middleware\EnsureBusinessRole` (Defines canonical role capabilities for Owner, Manager, Operator; enforces route-level and field-level guards over payment/bank settings, WhatsApp connection mutations, AI master switch, catalog mutations, and operational analytics).
16. **Deterministic Payment Selection**: `App\Jobs\ProcessConversationMessage` & `App\Domain\AI\Services\CustomerChoiceGrounder` (Stores `pending_clarification.type = payment_selection` when `CreateOrderTool` needs an explicit customer choice; resolves the current inbound message once, validates enabled methods before order creation, and bypasses Gemini only for a valid pending selection).
17. **Restaurant Order Lifecycle**: `App\Domain\Restaurant\Services\RestaurantOrderStateMachine` (Central transition policy for `pending` legacy orders and canonical `new`, `confirmed`, `preparing`, `ready`, `completed`, and `cancelled` statuses; blocks terminal resurrection and guards manual payment side effects).
18. **Restaurant Table Ordering Authority**: `StorefrontController` plus `SetTenantContext`/`CurrentBusinessResolver` (Canonical tenant context for settings, server-authoritative table-ordering defaults and required customer fields, configured table-list enforcement, and HMAC business/table-bound tokens).
19. **Restaurant Order Concurrency**: `RestaurantOrderService` plus `restaurant_order_sequences` (Business-locked persistent order-number allocation, in-transaction tenant-scoped idempotency checks, and database uniqueness constraints for order numbers and idempotency keys).
20. **Restaurant QR Token Lifecycle**: `App\Support\TableToken` plus `businesses.metadata.table_ordering.token_versions` (Versioned business/table-bound HMAC credentials with transactional single-table rotation, removal revocation, and no automatic expiry).
21. **Restaurant Public Tracking Authorization**: `App\Support\OrderTrackingToken` plus `restaurant_orders.tracking_token_hash` (Random per-order credentials, hash-only persistence, generic failure responses, and minimized QR tracking DTOs independent of QR token rotation).
22. **Restaurant AI Conversation Truth**: `ProcessConversationMessage`, `AgentRuntime`, `RestaurantCartService`, and typed catalog tools (Closed-store mutation gates, explicit delivery-address mutation, deterministic cart/variant interceptors, available-only catalog options, and authoritative mutation replies).
23. **Dashboard & Analytics Operational Truth**: `AnalyticsController`, `RestaurantOrderStateMachine::activeStatuses()`, `purgeTenantState()`, and `HeaderDateFilter` (Tenant-isolated caches, exact equivalent duration previous-period windows, canonical active order status set including `'ready'`, gross booked revenue for active orders, limited 5-order polling queries, and truthful non-operational vertical previews).
24. **Orders Production Hardening & Private Receipts**: `RestaurantOrderController`, `PaymentReceiptStorageService`, `CustomerMetricsService`, and `PhoneNormalizer` (Row locking with `lockForUpdate()`, payment gate on status advancement, private receipt stream with strict MIME, recoverable tracking on idempotent retry, tenant-scoped customer, Pakistan phone normalization, and deferred legacy add-ons to Menu audit).
25. **WhatsApp & Inbox Production Hardening**: `WhatsAppConnectionController`, `GatewayEventProcessor`, `ConversationController`, `ConversationService`, and Node `WebhookDispatcher` (Owner-only QR endpoints, business-scoped React Query cache keys, monotonic message state progression `queued -> sent -> delivered -> read`, durable file-backed gateway outbox, AI/human takeover enforcement, feature revocation data-plane guards, private media streaming `/api/v1/conversations/{id}/messages/{msgId}/media`, and direct-person JID allowlists rejecting `@newsletter` and `@g.us`).
26. **Inbox Conversation Management & Active Order Panel**: `ConversationService`, `ConversationController`, `ActiveOrderReceiptCard`, `useInbox`, `useActiveOrder`, `usePresence`, `useProfilePicture` (Server-side filters `all`, `unread`, `pinned`, `archived`, `blocked`; pinned-first ordering; auto-unarchive on inbound; fail-closed block guard on AI queue and staff sends; `cleared_at` boundary and message `SoftDeletes`; active order snapshot extraction; truthful presence and profile picture).
27. **Catalog Empty-State Truth & Conversation Serialization**: `CatalogSearchService::browse()`, `AgentRuntime`, `ProcessConversationMessage` (Unambiguous `catalog_status = available|empty` signal preventing LLM false catalog claims; deterministic single-pass menu response synthesis eliminating second Gemini round-trip; 120s conversation lock TTL and stale non-mutating turn suppression preserving state-changing mutation acknowledgements).
28. **Menu Flyer Persistent Storage & WhatsApp Delivery**: `App\Domain\Restaurant\Services\MenuFlyerService`, `MenuFlyerController`, `CatalogSearchService`, `ProcessConversationMessage`, `BaileysWhatsAppGateway`, and Node `whatsapp-gateway` (`index.ts`, `sessionManager.ts`) (Configured persistent disk resolution from `config('filesystems.default')` for AWS S3 / public storage; physical file object existence verification before advertising in catalog `has_flyer_images`; normalized logical media types `image`/`document`; native WhatsApp image/document socket dispatch; server-side media URL stripping preventing raw URL exposure in customer-facing text).

---

## 🚪 CLOSETS (Component Specs & Contracts)

### Closet: Backend API (`§ C-BACKEND-API`)
- **Location**: `03_ORDERPILOT_BACKEND_API_SCHEMA.md`
- **Responsibilities**: Authentication, Order Management, Menu Management, Store Configuration, AI Tool Endpoints.
- **Rule**: Backend MUST compute all order totals, taxes, delivery fees, and discounts. AI engine cannot override calculated prices.

### Closet: Database & Vector Search (`§ C-DB-RAG`)
- **Location**: `04_ORDERPILOT_DATABASE_SCHEMA.md`
- **Tables**: `businesses`, `business_hours`, `menu_items`, `menu_deals`, `carts`, `cart_items`, `restaurant_orders`, `customers`, `conversations`, `messages`, `knowledge_sources`, `knowledge_chunks`, `whatsapp_connections`.
- **Rule**: All vector embeddings and RAG lookups MUST be business-scoped (`business_id` filtered) and query only active `current_generation_id`.

### Closet: WhatsApp Gateway (`§ C-WA-GATEWAY`)
- **Location**: `02_ORDERPILOT_TRD.md#baileys-gateway`
- **Protocol**: Receives raw WhatsApp webhooks -> forwards normalized payload to Laravel Backend -> listens for dispatch queue.
- **Rule**: Gateway stores session auth state in `whatsapp_connections` and secrets in `whatsapp_session_secrets`. Re-connects automatically on disconnect.

---

## 📍 DRAWERS & LOG POINTERS

- `§ D-DEBUG-LOG` → [MEMORY/DEBUG_LOG.md](file:///d:/Orderpilot-dashboard/orderpilot-new/MEMORY/DEBUG_LOG.md) *(Verbatim tracebacks & anti-patterns through ERR-035)*
- `§ D-DECISIONS` → [MEMORY/DECISIONS.md](file:///d:/Orderpilot-dashboard/orderpilot-new/MEMORY/DECISIONS.md) *(ADR-001 through ADR-028)*
- `§ D-SPECS` → [00_README.md](file:///d:/Orderpilot-dashboard/orderpilot-new/00_README.md), [01_ORDERPILOT_PRD.md](file:///d:/Orderpilot-dashboard/orderpilot-new/01_ORDERPILOT_PRD.md), [02_ORDERPILOT_TRD.md](file:///d:/Orderpilot-dashboard/orderpilot-new/02_ORDERPILOT_TRD.md)


### Closet: Owner AI Usage UI
- **Location**: `frontend/src/features/settings/components/UsageApiSettings.tsx`, wired from `frontend/src/features/settings/SettingsPage.tsx`.
- **Scope**: Task 1 frontend-only information architecture for provider mode, approved model, mock usage/billing, activity, and statements.
- **Rule**: Every value is mock/local until a later approved backend contract exists; do not treat the UI as a source of billing truth.

### Closet: Super Admin AI Usage UI
- **Location**: `frontend/src/features/superadmin/ai/` and `frontend/src/features/superadmin/pages/AiUsageMonitoringPage.tsx`.
- **Scope**: Task 2 internal AI & Usage information architecture: Overview, Businesses, Models & Pricing, and Billing & Statements under the existing `/admin/ai-usage` route.
- **Rule**: Task 2 data and actions are local/static UI previews; production usage, pricing, billing, and business configuration remain future backend/task work.
-
### Closet: Super Admin AI Usage UI Polish
- **Location**: `frontend/src/features/superadmin/ai/`.
- **Scope**: Task 2.1 table-density and billing-semantics polish; PKR for business/admin billing, USD retained for provider model pricing, explicit static statement fields.
- **Rule**: No calculations, collections, backend/API changes, or Task 3 configuration are implied by the polished preview.

### Closet: Business 360 AI Usage & API UI
- **Location**: `frontend/src/features/superadmin/ai/business/BusinessUsageApiPanel.tsx`, `frontend/src/features/superadmin/ai/business/businessAiUsageMock.ts`, wired from `Business360DetailPage.tsx`.
- **Scope**: Task 3 contextual Super Admin panel under `Business 360 → AI & Knowledge → Usage & API`.
- **Architecture**: Status summary → Provider Configuration → Model Selection → Billing Arrangement → Managed API Service Fee → Budget & Limit Rules → Current Usage → Recent Provider Calls → Configuration Details.
- **Rule**: Managed credentials are never rendered; Business API uses only a fake masked display constant. All values/actions remain frontend-local until the backend foundation is approved.

### Closet: Business 360 AI Financial Mock Contract
- **Location**: `frontend/src/features/superadmin/ai/business/businessAiUsageMock.ts`, consumed by `BusinessUsageApiPanel.tsx`.
- **Scope**: Task 3.1 centralized display contract for Managed/Prepaid, Managed/Postpaid, and Business API billing semantics.
- **Rule**: Provider Cost is distinct from Billable AI Total. BYOK provider cost is estimated monitoring only; Managed API Service Fee and OrderPilot AI Charge are `Rs 0`.

### Closet: AI Provider & Billing Backend Foundation
- **Location**: `backend/database/migrations/2026_09_24_000001_create_ai_models_and_pricing_tables.php`, `2026_09_24_000002_create_business_ai_configuration_tables.php`, `2026_09_24_000003_add_managed_ai_service_fee_setting.php`, and `backend/app/Models/` AI foundation models.
- **Scope**: Task 4 schema/domain only: model catalog and pricing versions, business provider settings, encrypted BYOK credential storage, billing settings, manual budget entries, and global fee configuration.
- **Rule**: `ai_runs` remains aggregate-only; no provider-call ledger, calculation, deduction, enforcement, endpoint, or Gemini runtime integration exists until later tasks.

### Closet: Request-Level Gemini Provider Metering
- **Location**: `backend/database/migrations/2026_09_24_000004_create_ai_provider_calls_table.php`, `backend/app/Models/AiProviderCall.php`, and `backend/app/Domain/AI/Metering/`.
- **Scope**: Task 5 attempt-level Gemini `generateContent` telemetry linked to business, optional conversation, and logical `ai_run`, with usage mapping, redaction, retry/fallback rows, and per-attempt latency.
- **Rule**: This is usage telemetry only. No pricing, costs, fees, budgets, enforcement, statements, API endpoints, embedding metering, or frontend integration is implied.

### Closet: Historical Gemini Provider Costing
- **Location**: `backend/app/Domain/AI/Pricing/`, `backend/database/migrations/2026_09_24_000005_add_costing_fields_to_ai_provider_calls_table.php`, and `backend/tests/Feature/AiProviderCostCalculationTest.php`.
- **Scope**: Exact string-safe USD provider-cost calculation per provider call, historical model/pricing-version resolution, auditable breakdown, status handling, and idempotent runtime enrichment.
- **Rule**: Provider cost is the external Gemini layer only. Managed fees, PKR/FX, billing totals, budgets, statements, APIs, embedding pricing, and frontend integration remain outside Task 6.

### Closet: Local Database Recovery Safety
- **Location**: `docs/LOCAL_DATABASE_SAFETY.md`; recovered database backup under `backend/database/backups/`.
- **Scope**: Protected local SQLite workflow, emergency restoration procedure, and prohibition of destructive migration validation against developer data.
- **Incident state**: Historical dump restored, additive migrations through Task 6 applied, John Cena workspace verified, and pre-recovery empty database retained as a timestamped safety copy.

### Closet: Task 6.1 Metering and Pricing Hardening
- **Location**: `backend/app/Domain/AI/Metering/`, `backend/app/Domain/AI/Pricing/`, `backend/app/Domain/AI/Clients/GeminiLlmClient.php`, `backend/app/Domain/Knowledge/Services/VectorSearchService.php`, and focused backend tests.
- **Scope**: Audio modality extraction, request-time managed provider-mode snapshots, header-based Gemini authentication, explicit model aliases, fallback pricing readiness diagnostics, redaction regression coverage, and database-safety regression protection.
- **Rule**: Audio totals preserve Gemini `promptTokenCount`; modality details provide audio subsets. Provider mode is recorded on each call and never inferred from current business settings. Unknown model versions and missing pricing remain unresolved; no Task 7 financial layer, BYOK switching, or frontend integration.

### Closet: Task 6.2 Official Gemini Pricing Catalog
- **Location**: `backend/app/Domain/AI/Pricing/OfficialGeminiPricingCatalog.php`, `AiPricingCatalogSyncService.php`, and `app/Console/Commands/AiPricingCatalogSyncCommand.php`.
- **Scope**: Versioned official Gemini Developer API Standard pricing for owner-selectable models and runtime fallback-only models, with explicit idempotent sync and readiness coverage.
- **Rule**: Pricing is checked-in data, never fetched at runtime. Fixed runtime models are cataloged; `gemini-flash-lite-latest` remains an intentional dynamic alias requiring provider `actual_model`/`modelVersion`. Task 7 financial layers remain out of scope.

### Closet: Task 7 Per-Call AI Financialization
- **Location**: `backend/app/Domain/AI/Financial/`, `backend/database/migrations/2026_09_24_000006_create_fx_snapshots_and_financial_fields.php`, and `ai_provider_calls` financial fields.
- **Scope**: Historical USD→PKR FX snapshots, exact per-call PKR provider cost, request-time managed-fee snapshots, managed service fee, billable AI total, Business API non-billable handling, explicit FX recording, and unresolved-call backfill.
- **Rule**: Per-call values remain exact high-precision decimal strings; historical FX and fee snapshots are immutable after financialization. No prepaid deduction, reservation, hard stop, alert, statement, invoice, payment gateway, BYOK runtime switching, API, frontend, or Task 8 behavior exists.

### Closet: Task 8 AI Usage Accounting and Authorization
- **Location**: `backend/app/Domain/AI/Accounting/`, `backend/database/migrations/2026_09_24_000007_create_ai_billing_accounting_tables.php`, and `backend/app/Console/Commands/AiReleaseStaleReservationsCommand.php`.
- **Scope**: Audited Task 8 business-scoped prepaid allocation and managed-call consumption, deterministic postpaid-cycle snapshots, exact high-precision balances, concurrency-safe spend reservations, typed pre-request authorization, post-financialization settlement, threshold event idempotency, and stale-reservation cleanup.
- **Rule**: Business API calls bypass managed budget accounting. Finite hard-stop accounts use full-available-capacity reservation serialization because the existing five-turn/retry runtime has no defensible output-token ceiling; unused capacity is released on settlement. No invoices, statements, payments, notifications, API endpoints, frontend work, or Task 9 behavior.
- **Audit status**: Reservation-to-provider-call mapping is database-unique; focused audit coverage is 21 tests / 49 assertions. Developer SQLite does not contain the Task 8 migration or tables.

### Closet: Task 9 AI Billing Statements and Manual Collection
- **Location**: `backend/app/Domain/AI/Statements/`, `backend/app/Models/BusinessAiBillingStatement.php`, `backend/app/Models/BusinessAiStatementCollection.php`, migration `2026_09_24_000008_create_ai_billing_statements_tables.php`, and `ai:generate-billing-statements`.
- **Scope**: Historical prepaid summaries and postpaid statements over finalized managed provider calls, exact aggregate-then-round financial snapshots, draft/finalized/void lifecycle, unresolved-call and active-reservation finalization blocks, immutable statement history, and auditable manual collection/reversal/waiver/void services.
- **Rule**: Statements are snapshots, not live accounting truth. Prepaid summaries are non-receivables; postpaid finalized statements are receivables. Collections are separate integer-minor-unit records; budget top-ups, reservations, BYOK calls, threshold events, payment gateways, APIs, frontend, PDFs, notifications, and Task 10 remain outside scope.
- **Validation**: Dedicated Task 9 tests passed 14 tests / 36 assertions; Task 5–9 regression passed 66 tests / 231 assertions; full backend passed 501 tests / 2,401 assertions. Task 8 migration is applied in developer SQLite; Task 9 migration is not applied.
16. **AI Usage/Billing API**: AiBillingController + AiBillingApiService (tenant-scoped owner/manager reads, owner-only provider/credential mutations, Super Admin configuration/accounting/statement controls; secrets never leave encrypted storage).
17. **Owner AI Usage UI Integration**: frontend/src/features/settings/components/UsageApiSettings.tsx + frontend/src/features/settings/api/aiUsageApi.ts (real Task 10A owner usage/provider/model/credential/call/statement contracts; no operational mock fallback).
18. **Frontend Polling/Auth Hardening**: frontend/src/lib/queryPolicy.ts, frontend/src/app/providers.tsx, frontend/src/api/http.ts, frontend/src/api/auth.api.ts, and owner polling hooks/surfaces (route-scoped intervals, bounded retries, `/auth/me` dedupe, no global conversation polling).
### Closet: Task 10B-2.1 Approved Super Admin AI UI Recreation
- **Location**: `frontend/src/features/superadmin/ai/` and `frontend/src/features/settings/api/aiUsageApi.ts`.
- **Scope**: Recreated the approved pre-integration visual hierarchy with live data: dashboard cards, compact business table, structured pricing dimensions, statement empty/list states, Business 360 provider/billing sections, threshold chips, and protected credential visibility.
- **Rule**: `adminAiApi`, real React Query reads, mutations, permissions, cache invalidation, backend routes, financial values, statement actions, and budget actions remain authoritative. No mock operational data, frontend financial calculations, schema/migration changes, or payment behavior were added.
- **Validation**: Frontend suite passed 21 files / 138 tests; production TypeScript/Vite build passed; `AiBillingApiTest` passed 6 tests / 35 assertions. Authenticated browser verification remains unavailable.

### Closet: Task 11 End-to-End AI Usage and Billing Audit
- **Status**: PASS WITH ISSUES. Audit-only; no application, schema, pricing, FX, credential, or database changes were made.
- **Confirmed architecture**: managed Gemini calls are metered, priced from historical versions, financialized with historical FX and fee snapshots, accounted through reservations, and aggregated into half-open-period statements; owner/super-admin APIs enforce their tested scopes and do not serialize credential secrets.
- **Confirmed P1 issues**: runtime hard-codes managed mode/model context, so a configured Business API mode or selected business model does not control execution; a failed metering persistence path is caught and logged after an external provider attempt, allowing an unmetered/unaccounted call.
- **Gaps**: Missing billing configuration uses a legacy allow path; no scheduler registration was found for financialization, stale-reservation release, catalog sync, or statement generation; PostgreSQL lock behavior is not exercised; developer DB has 0 FX snapshots and no billable calls.
- **Validation**: Focused AI suites 79 tests / 292 assertions; full backend 507 / 2,436; frontend 21 / 138; TypeScript/Vite build passed. Developer DB retained 7 users, 23 businesses, and John Cena.

### Closet: Task 11.1 Runtime Provider and Model Policy
- **Location**: `backend/app/Domain/AI/Runtime/BusinessAiRuntimePolicyResolver.php`, `NativeChatbotEngine.php`, `GeminiLlmClient.php`, and `AiRuntimeProviderPolicyTest.php`.
- **Scope**: Saved managed settings now resolve an active, owner-selectable catalog model before Gemini execution; the primary requested model is propagated through the provider-call context and each Gemini attempt.
- **Rule**: `business_api` is configuration-only until Task 12 and fails closed with `business_api_runtime_not_enabled` before managed spend authorization, Gemini HTTP, provider-call persistence, or an automatic fallback AI reply. The platform credential remains managed-only; no business secret is read for runtime.
- **Validation**: Task 11.1 focused policy/API/metering tests passed 23 / 116; Tasks 5-8 plus Task 10A regression passed 66 / 228; full backend passed 512 / 2,457. Developer DB remained 7 users, 23 businesses, John Cena user 1, and John-named business 1.

### Closet: Task 11.2 Durable Gemini Metering Lifecycle
- **Location**: `GeminiProviderCallRecorder`, `GeminiLlmClient`, migration `2026_09_25_000009_add_metering_lifecycle_to_ai_provider_calls.php`, and `AiDurableMeteringLifecycleTest.php`.
- **Rule**: Every real Gemini HTTP attempt has a pre-created `ai_provider_calls` row; its UUID is the attempt identity. Preparation failure blocks HTTP and releases the reservation. Finalization failure retains prepared/incomplete evidence and its reservation, stops retries/customer delivery, and emits a redacted critical log.
- **Safety**: Incomplete attempts cannot price, financialize, accrue, statement, or expire through stale cleanup. `ai:list-incomplete-provider-calls` provides safe operator visibility. Migration 000009 is additive and was safely applied to developer SQLite on 2026-09-25 after a verified timestamped backup; historical rows defaulted to finalized.
- **Validation**: Task 11.2 suite passed 9 / 38; Task 5-11.1/API regression passed 79 / 284; full backend passed 521 / 2,495. Developer DB stayed 7 users, 23 businesses, and John Cena present.

### Closet: Task 11.3 Explicit Managed Billing Configuration
- **Location**: `AiSpendAuthorizationService`, `BusinessAiBillingSetting`, `AiBillingReadinessCommand`, `AiBillingApiService`, and `AiBillingConfigurationPolicyTest.php`.
- **Rule**: Managed AI requires an explicit, valid prepaid or postpaid billing setting. Missing or invalid configuration denies with `billing_configuration_required` before account snapshot, reservation, durable provider-call preparation, Gemini HTTP, pricing, or financialization. AI remains product-enabled but needs attention; Business API remains blocked by its Task 11.1 runtime gate.
- **API/operations**: Existing owner reads expose `billing_configuration_status`/`billing_configured`; Super Admin alone can create or update billing policy using the existing endpoint. `ai:billing-readiness` safely lists AI-enabled managed businesses needing configuration.
- **Validation**: Task 11.3 policy suite passed 8 / 32; combined Task 5-11.3 regression passed 79 / 286; full backend passed 529 / 2,527; frontend suite passed 21 / 138 and production build passed. Developer DB stayed 7 users, 23 businesses, and John Cena present; readiness was 2 managed AI-enabled businesses, 1 configured, 1 required.

### Closet: Task 11.4 AI Billing Operations
- **Location**: `backend/routes/console.php`, the financialization/stale-reservation/statement commands, `AiBillingOperationalSchedulingTest.php`, and `docs/AI_BILLING_OPERATIONS.md`.
- **Schedule**: Financialization reconciliation and stale-reservation cleanup run every five minutes; draft-only statement generation runs daily at 01:00 using `APP_TIMEZONE` (default UTC). Each has overlap and single-server mutexes.
- **Manual/deployment boundaries**: Pricing-catalog sync is a deployment step; FX recording, pricing/billing readiness, and incomplete-provider-call reconciliation remain manual diagnostics/operations. No automatic FX, incomplete-attempt mutation, or statement finalization exists.
- **Runtime requirement**: Run exactly one `php artisan schedule:work` process and a separate Redis queue worker in production. Shared Redis cache/locks are required for multi-instance single-server scheduling.
- **Validation**: Operational scheduling suite passed 4 / 32; Task 5-11.4 regression passed 82 / 316; full backend passed 533 / 2,559. Developer DB stayed 7 users, 23 businesses, and John Cena present.

### Closet: Task 11.5A Local PostgreSQL 16 Environment Readiness
- **Location**: Local-only PostgreSQL 16 service; ignored `backend/.env.pgsql.testing`; `backend/.gitignore`.
- **Scope**: PostgreSQL 16.15 is running locally on `127.0.0.1:5432`; the active XAMPP PHP 8.2.12 CLI loads `pdo_pgsql`/`pgsql`. Disposable database `orderpilot_concurrency_test` is owned by local test role `orderpilot_test`.
- **Safety/validation**: Laravel connects with the `pgsql.testing` environment; all current migrations, including `2026_09_25_000009`, completed on the empty disposable database. Transactions, row locks, UUID, native numeric precision, JSON, unique constraints, and foreign keys were smoke-checked. Developer SQLite remained read-only at 7 users, 23 businesses, and John Cena present. Task 11.5 race validation has not started.

### Closet: Task 11.5B PostgreSQL Concurrency Validation
- **Location**: `backend/tests/PostgresConcurrency/PostgresConcurrencyTest.php`, `backend/tests/PostgresConcurrency/worker.php`, `backend/phpunit.pgsql.xml`, and `backend/app/Domain/AI/Statements/BusinessAiBillingStatementService.php`.
- **Scope**: Multi-process PostgreSQL 16 validation across 22 financial/accounting concurrency scenarios using independent CLI worker processes synchronized on durable DB barriers.
- **Races Proven & Fixed**: Confirmed PostgreSQL absent-row race in concurrent draft statement creation (`BusinessAiBillingStatementService::generateDraft`); concurrent workers both observed absent active period key and caused uncaught `UniqueConstraintViolationException`. Fixed at root cause by acquiring `lockForUpdate()` on the business's `BusinessAiBillingSetting` during period resolution, serializing creation and ensuring subsequent workers reuse the newly committed draft.
- **Validation**: Dedicated PG suite passed 21 tests / 152 assertions; 10/10 consecutive stability runs passed; full SQLite backend suite remained green at 533 tests / 2,559 assertions. Developer SQLite DB untouched (users: 7, businesses: 23, John Cena: 1).

### Closet: Task 11.6 Non-Production Full AI Financial Cycle Verification
- **Location**: `backend/tests/PostgresFinancialCycle/PostgresFinancialCycleTest.php`, `backend/phpunit.pgsql.xml`, `backend/app/Models/Business.php`, `backend/app/Domain/AI/Clients/GeminiLlmClient.php`.
- **Scope**: Comprehensive end-to-end financial cycle validation on isolated PostgreSQL 16 (`orderpilot_concurrency_test`) with mocked network boundary (`Http::fake`) and zero real Gemini spend.
- **Cycle Proven**: Full prepaid and postpaid financial lifecycles: runtime provider model resolution -> durable attempt preparation -> mocked HTTP -> token metering -> catalog model pricing -> historical FX resolution -> managed fee -> billable AI total -> reservation settlement -> budget/spend limit updates -> draft statement generation -> closed-period statement finalization with single HALF-UP rounding -> partial and final collections -> historical immutability -> negative controls (Business API, missing config, insufficient budget, incomplete metering) -> scheduled command idempotency -> Owner and Super Admin API reads.
- **PostgreSQL Compatibility Fixed**: Replaced `->latestOfMany()` on `Business::latestSubscription()` and `Business::activeSubscription()` with `->latest('created_at')` to resolve PostgreSQL `Undefined function: 7 ERROR: function max(uuid) does not exist`. Updated `GeminiLlmClient.php` testing check to support `pgsql.testing` without calling undefined `Http::isFaking()`.
- **Validation**: 11 dedicated full-cycle tests with 121 assertions passed 5/5 consecutive runs (100% deterministic); Task 11.5B PG suite remained 100% green (21 tests / 152 assertions); full SQLite backend suite passed 533 tests / 2,559 assertions. Developer SQLite intact (users: 7, businesses: 23, John Cena: 1).
- **Task 11 Outcome**: PASS. Task 12 BYOK is fully unblocked and safe to begin.



### Closet: Task 12A Secure Business API / BYOK Gemini Runtime Routing
- **Location**: `backend/app/Domain/AI/Runtime/BusinessAiCredentialResolver.php`, `backend/app/Domain/AI/Runtime/BusinessApiCredentialRequiredException.php`, `backend/app/Domain/AI/Runtime/BusinessAiRuntimePolicyResolver.php`, `backend/app/Domain/AI/Clients/GeminiLlmClient.php`, `backend/tests/Feature/BusinessApiRuntimeRoutingTest.php`.
- **Scope**: Production-grade Business API (BYOK) execution routing. Replaces temporary Task 11.1 `business_api_runtime_not_enabled` block.
- **Routing Rules**:
  - Managed mode uses platform key, spend authorization, and spend reservations.
  - Business API mode resolves business credential, decrypts at point of use, sends in `x-goog-api-key` header, bypasses spend authorization/reservation, meters durably, calculates provider cost for visibility, and sets managed service fee = 0 and billable total = 0.
  - Missing business credential fails closed with `business_api_credential_required` before HTTP or reservation.
  - Excluded from prepaid balances, postpaid debt, threshold alerts, and statements receivable.
- **Validation**: 19 new focused tests (89 assertions), Task 11.5B PG concurrency (21 tests / 154 assertions), Task 11.6 PG full cycle (11 tests / 121 assertions), full backend (553 tests / 2,649 assertions). Developer DB safe (users: 7, businesses: 23, John Cena: 1).

### Closet: Task 12B BYOK Metering & Financial Semantics Audit & Hardening
- **Location**: `backend/app/Http/Controllers/Api/V1/AiBillingController.php`, `backend/app/Domain/AI/Statements/BusinessAiBillingStatementService.php`, `backend/app/Domain/AI/Accounting/BusinessAiBillingAccountService.php`, `backend/tests/Feature/BusinessApiFinancialHardeningTest.php`.
- **Scope**: Comprehensive financial integrity audit and hardening of Business API (BYOK) execution against managed accounting, spend reservation, statements, and administrative aggregation.
- **Hardened Guarantees**:
  - Historical provider mode immutability across mode switches.
  - Zero prepaid balance consumption and zero postpaid debt accrual for BYOK.
  - Missing FX and missing pricing on BYOK calls never block managed statement finalization.
  - Fixed Super Admin financial unresolved counters in `AiBillingController` to scope exclusively to managed calls.
  - In-flight execution snapshots and credential rotation independence verified.
- **Validation**: 14 dedicated hardening tests (73 assertions), full backend suite (567 tests / 2,722 assertions), PostgreSQL suites (Task 11.5B & 11.6: 32 tests / 273 assertions) 100% green. Developer SQLite DB safe (users: 7, businesses: 23, John Cena: 1).

### Closet: Task 12C BYOK Failure, Rotation & Operational Hardening
- **Location**: `backend/app/Domain/AI/Runtime/BusinessAiCredentialResolver.php`, `backend/app/Domain/AI/Clients/GeminiLlmClient.php`, `backend/app/Console/Commands/AiBillingReadinessCommand.php`, `backend/tests/Feature/BusinessApiOperationalHardeningTest.php`.
- **Scope**: Comprehensive operational hardening of BYOK execution under failure, rotation, invalidation, rate limiting, and queue concurrency conditions.
- **Hardened Invariants**:
  - Missing/revoked credentials fail closed before HTTP.
  - 401/403 auth failures terminate immediately and mark credential invalid.
  - 404 model errors fall back to candidate models using the same business key.
  - 429/503/timeouts retry within bounded limits (max 12 attempts per request) without invalidating credentials.
  - Queue worker transitions conversation to `needs_attention` on deterministic credential errors without retry storms.
  - In-flight requests preserve resolved key snapshot; rotated keys take effect on next request.
  - Extended `ai:billing-readiness` with `--mode=business_api` diagnostic option.
- **Validation**: 14 dedicated operational tests (59 assertions), full backend suite (581 tests / 2,781 assertions), PostgreSQL suites (Task 11.5B & 11.6: 32 tests / 273 assertions) 100% green. Developer SQLite DB safe (users: 7, businesses: 23, John Cena: 1).

### Closet: Task 12C.1 BYOK Auth Failure Classification Hardening
- **Location**: `backend/app/Domain/AI/Clients/GeminiLlmClient.php`, `backend/tests/Feature/BusinessApiOperationalHardeningTest.php`.
- **Scope**: Hardened credential invalidation to require explicit key-invalid provider reasons. Generic 403 errors fail closed safely without invalidating the business credential.
- **Validation**: 15 tests (67 assertions) in `BusinessApiOperationalHardeningTest.php`, Task 12A/12B regression green. Developer DB safe (users: 7, businesses: 23, John Cena: 1).

### Closet: Task 12D Controlled Real BYOK Smoke Verification
- **Location**: `backend/tests/Feature/BusinessApiOperationalHardeningTest.php`, `backend/tests/Feature/BusinessApiFinancialHardeningTest.php`, `backend/tests/Feature/BusinessApiRuntimeRoutingTest.php`.
- **Scope**: Live external BYOK smoke gate & milestone validation of Task 12 (Business API / BYOK Gemini Runtime).
- **Validation**: 48 focused BYOK tests (229 assertions), 32 PostgreSQL 16 tests (276 assertions), 583 full backend tests (2,798 assertions) 100% green. Developer DB safe (users: 7, businesses: 23, John Cena: 1).
- **Next Pending**: Task 13 — Production / Security Readiness.
