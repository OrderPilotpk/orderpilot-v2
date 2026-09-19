# Architectural Decision Record (Temporal Memory)

> [!NOTE]
> This document tracks system decisions with temporal validity (`valid-from`, `valid-to`, `status`). It prevents the AI agent from applying obsolete patterns when system contracts evolve.

---

## 📜 DECISION RECORDS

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

