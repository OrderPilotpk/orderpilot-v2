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
