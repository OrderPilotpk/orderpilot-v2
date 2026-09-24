# MemPalace Symbolic Index - OrderPilot v2

This document provides a dense, token-efficient symbolic index of the OrderPilot v2 architecture. LLM agents should scan this layer to locate component boundaries, entity keys, and active invariants.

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

