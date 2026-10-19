# OrderPilot WhatsApp Bot — Current-State Architecture

**Status:** AS-IS baseline; not an approved redesign  
**Snapshot inspected:** user-provided backend and frontend source dumps, 16 Oct 2026; updated 17 Oct 2026 with verified implementation state for F04 (`b1c0177c`), turn sequencing (`198e00f0`), F01 (`a0284fcf`), and candidate `integration/whatsapp-f04-sequencing-f01` (`6e6dc711`)  
**Audience:** maintainers, Antigravity coding agents, reviewers  
**Change policy:** documentation only; no source changes authorized by this document

> **Reading rule:** This document records code-visible behavior. It distinguishes the historical 16 Oct 2026 source snapshot from subsequent verified implementation state. Compare with the current Git branch before using line numbers; the supplied snapshot may differ from the working tree.

## 1. System purpose and architectural boundaries

OrderPilot is a multi-tenant WhatsApp business platform. A customer message is delivered by either Baileys linked-device transport or Meta Cloud transport, ingested into Laravel, associated with a tenant/customer/conversation, optionally processed by an AI-enabled conversation job, and returned through the configured gateway. A React dashboard displays inbox state and supports operator takeover.

**Boundaries actually represented in code:**

- **Laravel + relational DB:** canonical businesses, customers, conversations, messages, menus, cart, orders, permissions, AI runs and tool traces.
- **Node/Baileys:** WhatsApp socket/session lifecycle, QR, message transmission, gateway event forwarding and a file-based event outbox. This is a transport adapter, not the canonical order engine.
- **Meta Cloud:** `MetaCloudGateway` outbound/administrative adapter and `MetaWebhookController` inbound webhook; routes differ from the Baileys internal callback path.
- **AI engine:** `ChatbotEngine` resolved to `NativeChatbotEngine`, which prepares scoped conversation context and invokes `AgentRuntime`/LLM clients and server-side tools.
- **Knowledge:** `KnowledgeIndexer` bound to `NativeKnowledgeIndexer`; search through `FaqSearchService` and `VectorSearchService` for descriptive information. Menu price, availability, cart totals and order state belong to structured domain services, not RAG.
- **Frontend:** React/TypeScript inbox reads/writes Laravel APIs; polling is the currently visible inbox refresh strategy.

## 2. Runtime overview

```mermaid
flowchart TD
  WA[Customer WhatsApp] --> G{Provider}
  G -->|Baileys| B[Node sessionManager + webhook dispatcher]
  G -->|Meta Cloud| M[MetaWebhookController]
  B -->|authenticated internal event| I[WhatsAppEventWebhookController]
  I --> P[GatewayEventProcessor]
  M --> P
  P --> DB[(Business / Customer / Conversation / Message)]
  P -->|after database commit| J[ProcessConversationMessage]
  J -->|deterministic paths| H[Reset / Greeting / FAQ / Cart / Checkout handlers]
  J -->|LLM path| E[NativeChatbotEngine]
  E --> R[AgentRuntime + Gemini/Bedrock clients]
  R --> T[AiToolRegistry]
  T --> C[Catalog / Cart / RestaurantOrder services]
  T --> K[FAQ / Knowledge vector search]
  J --> V[CatalogFactualValidator / quality guards]
  H --> O[Outbound Message record]
  V --> O
  O --> SJ[SendWhatsAppMessage job]
  SJ --> GA[WhatsAppGateway adapter: Dual/Baileys/Meta]
  GA --> WA
  DB --> API[Laravel conversation APIs]
  API --> UI[React WhatsAppInbox]
```

**Diagram nuance:** Some deterministic responses bypass the generative engine; guard applicability varies by path. The boxes illustrate responsibilities, not guaranteed one-to-one function calls on every inbound turn.

## 3. Component and entry-point inventory

| Responsibility | Code entry point / supporting code |
|---|---|
| Internal Baileys HTTP server | `backend/whatsapp-gateway/src/index.ts` |
| Baileys socket, QR, reconnect, send | `backend/whatsapp-gateway/src/sessionManager.ts` |
| Gateway event file outbox and retry | `backend/whatsapp-gateway/src/webhook.ts` |
| Gateway status tracking | `backend/whatsapp-gateway/src/messageStatusTracker.ts` |
| Baileys event endpoint | `backend/app/Http/Controllers/Api/Internal/WhatsAppEventWebhookController.php` |
| Meta event endpoint | `backend/app/Http/Controllers/Api/V1/MetaWebhookController.php` |
| Inbound normalization, event status, data persistence | `backend/app/Services/GatewayEventProcessor.php` |
| Connection lifecycle and abstraction | `backend/app/Services/WhatsAppService.php`, `backend/app/Domain/WhatsApp/Contracts/WhatsAppGateway.php` |
| Provider implementations | `backend/app/Domain/WhatsApp/Services/{BaileysWhatsAppGateway,DualWhatsAppGateway,MetaCloudGateway}.php` |
| Serialized inbound AI turn | `backend/app/Jobs/ProcessConversationMessage.php` |
| Native AI integration | `backend/app/Domain/AI/Services/NativeChatbotEngine.php` |
| Provider-neutral LLM loop | `backend/app/Domain/AI/Runtime/AgentRuntime.php` |
| Tool declaration/execution | `backend/app/Domain/AI/Tools/AiToolRegistry.php`, individual `*Tool.php` files |
| Source-based factual check | `backend/app/Domain/AI/Services/CatalogFactualValidator.php` |
| Conversation/session/choice guards | `ConversationSessionManager.php`, `CustomerChoiceGrounder.php`, `OrderConfirmationGuard.php`, `DeliveryAddressGrounder.php` under `backend/app/Domain/AI/Services/` |
| Restaurant source of truth | `backend/app/Domain/Restaurant/Services/{CatalogSearchService,RestaurantCartService,RestaurantOrderService}.php` |
| Outbound job | `backend/app/Jobs/SendWhatsAppMessage.php` |
| Operator APIs | `backend/app/Http/Controllers/Api/V1/{ConversationController,WhatsAppConnectionController}.php` |
| Inbox UI and hooks | `frontend/src/features/inbox/WhatsAppInbox.tsx`, `frontend/src/hooks/useInbox.ts`, `frontend/src/api/conversations.api.ts` |
| Service bindings | `backend/app/Providers/AppServiceProvider.php` |

## 4. Core flows — what the code does today

### 4.1 Connect or reconnect Baileys

1. Authenticated owner uses the WhatsApp connection API (routes in `backend/routes/api.php`, under the `whatsapp` prefix).
2. `WhatsAppService` resolves the configured adapter and the Node gateway creates/updates a session.
3. Baileys emits QR, connected, reconnecting, disconnected or failed events via `WebhookDispatcher`.
4. `WhatsAppEventWebhookController` authenticates the gateway callback; `GatewayEventProcessor` resolves the connection and stores status/QR updates.
5. Frontend connection UI reads the backend status. Baileys state is currently persisted using `useMultiFileAuthState` (`sessionManager.ts`).

**Known limitation:** fixed-delay reconnect and persistence-hardening concerns are described in the audit; do not assume all authentication state is encrypted by this implementation.

### 4.2 Receive inbound message

1. Node gateway normalizes a personal JID (non-person/group/broadcast rejected) and forwards a normalized event. Meta controller verifies signature and transforms provider payloads.
2. `GatewayEventProcessor::process()` resolves `WhatsAppConnection` and tenant, validates transport entitlement, and claims/handles event identity.
3. `handleInboundMessage()` checks whether `whatsapp_message_id` already exists (including soft-deleted via `Message::withTrashed()`), resolves/creates customer and conversation, and acquires a customer-row lock (`lockForUpdate()`) during conversation and sequence updates.
4. Inside the lock, an in-lock duplicate suppression re-check verifies `Message::withTrashed()`; if already present, the event is marked processed and the existing message is returned without allocating a sequence or enqueuing duplicate jobs.
5. Inbound turn sequence allocation (`next_inbound_sequence`) and `Message::create()` are isolated inside a nested transaction savepoint.
6. A compound database unique constraint on `(business_id, whatsapp_message_id)` (migration `2026_10_18_000001_add_unique_constraint_to_whatsapp_message_id_on_messages.php`) catches any concurrent race via `UniqueConstraintViolationException`. The handler rolls back to the savepoint, queries the winning message (including soft-deleted), marks the event processed, and returns cleanly.
7. Laravel updates conversation metadata/sequence, emits events, and uses `DB::afterCommit()` to enqueue `ProcessConversationMessage` when eligible.

- *Historical snapshot (16 Oct 2026):* Pre-lock check only, no in-lock duplicate re-check, and absence of database unique constraint permitted duplicate ingestion under concurrent arrivals.
- *Verified implementation (17 Oct 2026):* This hardened inbound identity behavior belongs to the integration candidate branch `integration/whatsapp-f04-sequencing-f01` (`6e6dc711b237346263b638e1ad1ee86c7756e66c`), not the unchanged active branch `fix/bot-reliability-p0-transport` or production. Implemented under OpenSpec change `fix-whatsapp-inbound-idempotency` (F01). Verified via multi-process PostgreSQL 16 concurrency tests (`backend/tests/PostgresConcurrency/PostgresInboundIdempotencyConcurrencyTest.php`, four successful runs of the concurrency test) and ingestion regression tests (`GatewayEventIngestionTest`, 12/12 PASS). Archived in OpenSpec and preserved on checkpoint branch `checkpoint/fix-whatsapp-inbound-idempotency` (`a0284fcfdb4f04044a31573f2b3301cf072df456`).

### 4.3 Process AI-enabled conversation turn

1. `ProcessConversationMessage::handle()` obtains a per-conversation cache lock with a 600-second lease (`TURN_LEASE_SECONDS = 600`).
2. `claimInboundTurn()` locks the conversation row and strictly enforces FIFO turn sequencing using `last_processed_inbound_sequence` (backed by migrations `2026_10_15_000002_add_inbound_turn_sequences.php` and `2026_10_15_000003_add_inbound_turn_processing_cursor.php` from `serialize-conversation-turns-and-history`).
3. Out-of-order turns (`turn_sequence !== last_processed_inbound_sequence + 1`) are deferred (`deferTurn()`) and requeued with exponential release delay; already-processed turns (`turn_sequence <= last_processed_inbound_sequence`) are discarded safely.
4. Before AI generation, the job checks conversation block/handling mode and business active/AI-enabled state.
5. Job-level deterministic routes can handle resets, greetings, menu flyers, FAQs, cart clarification, checkout and payment interactions; not every incoming message requires an LLM call.
6. Remaining turns invoke `ChatbotEngine` (`NativeChatbotEngine`), which derives business profile, capabilities, permitted tools, recent conversation history (strictly bounded by `turn_sequence < current->turn_sequence` to prevent uncommitted future turn leakage) and current message modality.
7. `AgentRuntime` calls the configured Gemini/Bedrock client, executes allowed tools via `AiToolRegistry` within bounded turns, and returns a candidate reply plus tool traces.
8. Reply is sanitized/quality-checked and—in job paths that call it—checked by `CatalogFactualValidator`. Stored reply is enqueued for delivery, and the conversation's `last_processed_inbound_sequence` cursor is advanced.

- *Prerequisite implementation:* Turn sequencing implementation belongs to integration candidate commit `6e6dc711` (and checkpoint `checkpoint/serialize-conversation-turns-and-history`, `198e00f04ccda352d2e1f97e84b2c6c96e454c20`), not the unchanged active branch or production. Implemented under OpenSpec change `serialize-conversation-turns-and-history`, verified in `ConversationTurnOrderingTest` (4/4 PASS). Its OpenSpec change remains active (not archived).

### 4.4 Catalog, RAG and restaurant orders

- **Catalog:** `CatalogSearchService` uses business-scoped SQL text/alias/add-on matching and a fuzzy fallback, then returns structured items/variants/add-ons. Canonical menu claims should derive from structured records.
- **RAG:** FAQ and vector retrieval provide descriptive knowledge; embeddings should not determine current prices or stock.
- **Cart:** `RestaurantCartService` owns persisted cart state; tools like `AddToCartTool`, `UpdateQuantityTool`, `GetCartTool` mediate AI-initiated changes.
- **Guard:** `CatalogFactualValidator` uses response text, incoming text, tool traces and tenant catalog evidence.
  - *Historical snapshot (16 Oct 2026):* An `isMenuRelevant()` classification bypass allowed unsupported dish names and prices to bypass validation when outside hardcoded keyword whitelists or in mixed inquiries.
  - *Current verified implementation (17 Oct 2026):* Under OpenSpec change `enforce-catalog-factual-grounding` (F04), the validator was overhauled to inspect candidate reply assertions, support mixed queries (grounding menu claims while bypassing pure amenities like WiFi/parking), parse compound 4-word dishes, enforce variant-specific pricing, support multi-addon pricing totals, segment multi-entity clauses to prevent cross-item and cross-sentence negation shielding, and treat database catalog records as authoritative without requiring executed catalog tools.
  - *Branch state:* This implementation is verified in `CatalogFactualValidatorRegressionTest` (18 tests, 163 assertions), OpenSpec-archived, preserved on isolated checkpoint branch `checkpoint/enforce-catalog-factual-grounding` (`b1c0177c0082e39f695af8ec190f1d60bf66afb8`), and merged into local candidate branch `integration/whatsapp-f04-sequencing-f01` (`6e6dc711b237346263b638e1ad1ee86c7756e66c`). It is **not yet integrated** into active branch `fix/bot-reliability-p0-transport`.

### 4.5 Send outbound message

1. Backend creates a `Message` and queues `SendWhatsAppMessage` with business, destination, content and options including `client_message_id`.
2. Send job checks test-message protection, connection/features and mode for queued AI messages; then routes through `WhatsAppGateway`.
3. For Baileys, internal `/internal/sessions/:sessionId/messages` forwards to `SessionManager::sendMessage()` and `socket.sendMessage()`; emits `message.sent` or `message.failed`.
4. `GatewayEventProcessor` reconciles provider message IDs and delivery/read/failure state.
5. React inbox presents persisted messages and statuses.

**Important:** The gateway accepts `clientMessageId` for correlation, but does not durably suppress replay of an already executed provider send in this snapshot.

### 4.6 Human takeover

`ConversationController` exposes takeover/return-to-AI and pause/resume endpoints. Incoming messages remain recordable in human mode. The AI job and outbound job recheck whether AI is allowed; however, a final check and provider socket send are not a single atomic action, so an in-flight message remains a race to investigate if strict instant suppression is required.

### 4.7 Media and customer inbox

- Inbound voice/media may be decoded and written to private storage; some voice paths also persist `audio_base64` inside message metadata.
- Meta webhook's media fetch currently occurs during HTTP processing, rather than a fully durable post-ACK worker path.
- `ConversationController` serves protected media; current frontend helper can append `orderpilot_token` to a media URL in bearer-token mode.
- Inbox polling intervals visible in `frontend/src/hooks/useInbox.ts`: conversations 5s, messages 4s, active order 8s, other query 10s. Backend events exist; subscription wiring is not apparent in this inbox module.

## 5. State ownership and invariants

| State / invariant | Authoritative owner | Must not be delegated to |
|---|---|---|
| Tenant identity and feature availability | Laravel + DB | Gateway payload or LLM |
| Customer and conversation identity | Laravel + DB | Model session memory |
| Inbound event identity and turn sequence | DB-backed ingestion/turn machinery | Event timestamp or queue arrival order |
| Menu, variants, price, availability | Restaurant domain + DB | LLM prose or RAG embeddings |
| Cart contents and totals | RestaurantCartService + DB | LLM arithmetic |
| Checkout confirmation and order creation | Confirmation guard + order service | Model interpretation without server authorization |
| AI/human mode and blocking | Conversation row + backend guards | Frontend-only switch |
| Outbound attempt identity and delivery lifecycle | **Needs stronger durable boundary** (see audit F02/F03) | Blind queue retry |
| Session auth/pre-keys | Gateway secure session store | Browser, logs, public URLs |
| Knowledge retrieval | Tenant-scoped knowledge services | Globally shared retrieval result |

## 6. Cross-cutting concerns

**Tenancy and RBAC:** Public inbox APIs are capability gated (`capability:inbox`), with role limits on connection and destructive actions. Verify individual resource ownership at every controller/tool endpoint; a route-level guard alone is insufficient.

**Concurrency:** Conversation locks plus durable message sequences are useful foundations. Retry semantics, missing-turn recovery, and cache/DB lifetimes must be proven together under parallel workers.

**Security:** Meta signature and gateway shared-secret checks are present. Additional environment verification is required for private gateway networking, TLS, backup encryption, session key rotation and media retention.

**Observability:** Source includes WhatsApp gateway events, AI runs/tool calls and status fields. Correlate provider event ID, WhatsApp message ID, client message ID, conversation ID, turn sequence, AI run ID and order idempotency key; avoid logging raw credentials/media.

## 7. What this document does NOT prove

- Which source revision is running in production (the active working branch `fix/bot-reliability-p0-transport` remains at `edf673d3291e5acaea9d8bb7a41dcc92d28656c1`; the integration candidate branch `integration/whatsapp-f04-sequencing-f01` has not been merged, pushed, or deployed).
- Full production deployment verification under live WhatsApp traffic and webhooks (though local PostgreSQL 16 multi-process concurrency, ordering, and regression suites pass in the rehearsal environment).
- The exact live queue worker timeout, concurrency and retry configuration in production deployments.
- Meta/Baileys live behavior when third-party provider APIs time out, drop sockets, or deliver out-of-order callbacks.
- Actual production PostgreSQL database schema state across all customer environments (e.g. pending execution of migration `2026_10_18_000001_add_unique_constraint_to_whatsapp_message_id_on_messages.php`).
- Real-world hallucination, order completion, message loss, and delivery rates.
- Full frontend build correctness or live websocket authorization.

## 8. Navigation and related material

- `02-whatsapp-technical-audit.md`: defects, evidence/confidence and tests.
- `03-whatsapp-improvement-roadmap.md`: proposed OpenSpec changes, prioritization and acceptance gates.
- Existing documents: `backend/docs/01_ORDERPILOT_PRD.md`, `02_ORDERPILOT_TRD.md`, `03_ORDERPILOT_BACKEND_API_SCHEMA.md`, `04_ORDERPILOT_DATABASE_SCHEMA.md` (and frontend duplicates). Treat their requirements as intent until checked against implementation.

**Maintenance:** Update this AS-IS document only after implemented changes are reviewed and verified; proposed behavior belongs to OpenSpec change specs until merged.
