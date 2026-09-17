# OrderPilot Technical Requirements Document (TRD)

**Version:** 1.0  
**Purpose:** Engineering implementation source of truth  
**Architecture:** Custom backend + PostgreSQL + Redis + Baileys gateway + n8n AI/RAG + React frontend  
**Important:** Baileys is an intentionally temporary/replaceable WhatsApp transport. n8n is an intentionally replaceable/hybrid AI orchestration implementation.

---

# 1. System Context

OrderPilot consists of five main runtime areas:

```text
┌───────────────────────────────────────────────────────────────┐
│                        ORDERPILOT                             │
├───────────────────────────────────────────────────────────────┤
│ React Frontend                                               │
│   Business dashboard, Inbox, Knowledge, Settings             │
├───────────────────────────────────────────────────────────────┤
│ Laravel Backend                                              │
│   Auth, tenancy, domain logic, API, queues, validation        │
├───────────────────────────────────────────────────────────────┤
│ PostgreSQL + pgvector / Redis                                │
│   Source of truth / vectors / queues / locks                  │
├───────────────────────────────────────────────────────────────┤
│ Node.js TypeScript WhatsApp Gateway                           │
│   Baileys linked-device transport                             │
├───────────────────────────────────────────────────────────────┤
│ n8n                                                          │
│   Initial chatbot/RAG/tool orchestration                      │
└───────────────────────────────────────────────────────────────┘
```

---

# 2. Required Technology

## 2.1 Frontend

Already implemented:

- React 18
- TypeScript
- Vite
- Tailwind
- shadcn/Radix
- React Router
- TanStack Query
- Zustand
- React Hook Form
- Zod
- Recharts
- dnd-kit

## 2.2 Backend

Recommended:

- Laravel, current stable project-compatible version
- PHP 8.3+ or version supported by chosen Laravel release
- PostgreSQL 16+
- pgvector extension
- Redis
- Laravel Queue
- Laravel Scheduler
- Laravel Broadcasting / Reverb
- Object/file storage abstraction

Do not use MySQL for the new implementation if pgvector is part of the planned RAG architecture unless a separate vector database is intentionally selected.

## 2.3 WhatsApp gateway

- Node.js current LTS
- TypeScript
- `@whiskeysockets/baileys`
- Fastify or Express for small internal HTTP API
- Structured logger (Pino recommended)
- Persistent encrypted auth state adapter
- Internal-only network exposure

## 2.4 AI orchestration

- n8n, self-hosted initially
- Gemini/other selected LLM through n8n credentials
- Embedding model with a fixed configured vector dimension
- n8n HTTP/webhook integration with OrderPilot backend
- No direct database credentials for chatbot tool execution

---

# 3. Repository / Service Layout

Recommended:

```text
orderpilot/
├── frontend/                 # existing React app
├── backend/                  # Laravel
├── whatsapp-gateway/         # Node.js + TS + Baileys
├── n8n/
│   ├── workflows/
│   ├── exports/
│   └── README.md
├── infra/
│   ├── docker-compose.yml
│   ├── nginx/
│   └── scripts/
└── docs/
```

If the existing frontend remains in its current repo, backend/gateway can be separate repositories, but service boundaries must remain the same.

---

# 4. Backend Layering

Use clear domain layering.

```text
HTTP Controller
    ↓
Request validation
    ↓
Application Service / Action
    ↓
Domain rules
    ↓
Repository / Eloquent
    ↓
PostgreSQL
```

External systems:

```text
Application Service
    ↓
Interface
    ↓
Adapter
```

Mandatory interfaces:

```text
WhatsAppGateway
ChatbotEngine
KnowledgeIndexer
RealtimePublisher
```

Initial implementations:

```text
WhatsAppGateway
└── BaileysWhatsAppGateway

ChatbotEngine
└── N8nChatbotEngine

KnowledgeIndexer
└── N8nKnowledgeIndexer
```

Future:

```text
WhatsAppGateway
├── BaileysWhatsAppGateway
└── MetaCloudWhatsAppGateway

ChatbotEngine
├── N8nChatbotEngine
└── NativeChatbotEngine
```

---

# 5. Multi-Tenant Resolution

Every authenticated request resolves:

```text
user
→ requested/current business
→ business membership
→ role
→ business vertical
→ capabilities
```

Preferred business context:

- Header: `X-Business-Id`, or
- Route namespace with business ID

For compatibility with existing frontend contract, `X-Workspace-Id` may be supported as an alias.

Do not trust client-provided business IDs without membership verification.

Internal jobs must carry `business_id` explicitly.

---

# 6. API Conventions

Base path:

```text
/api/v1
```

Internal service paths:

```text
/internal/v1
```

Response success shape:

```json
{
  "data": {},
  "meta": {}
}
```

Error shape:

```json
{
  "error": {
    "code": "VALIDATION_ERROR",
    "message": "The given data was invalid.",
    "fields": {
      "field": ["message"]
    },
    "request_id": "req_..."
  }
}
```

All timestamps:

- ISO-8601
- UTC in storage/API
- Frontend renders using business timezone

Money:

- Store as integer minor units where possible (`65000` paisa for PKR 650.00), or use `numeric(12,2)` consistently.
- Never use floating-point for financial totals.

For fastest migration from existing frontend, API resource transformers may return numeric rupee values to the UI while DB uses minor units.

---

# 7. Authentication

Preferred production design:

- Laravel Sanctum SPA cookie auth when deployment topology allows
- CSRF protection
- HttpOnly cookie
- Secure/SameSite settings

Alternative early-dev:

- Sanctum bearer tokens
- Centralized token storage
- Do not ship long-lived credentials in source

Endpoints:

```text
POST /auth/signup
POST /auth/login
POST /auth/logout
GET  /auth/me
POST /auth/forgot-password
POST /auth/reset-password
```

---

# 8. Authorization

Policies must cover:

- Business membership
- Role
- Capability
- Resource ownership

Examples:

```text
Restaurant endpoint + salon business → 403 CAPABILITY_NOT_AVAILABLE
Business A user + Business B customer → 404/403
Operator + platform settings → 403
```

Frontend guards are UX only.

---

# 9. WhatsApp Gateway Service

## 9.1 Internal API

Gateway is not public.

Minimum endpoints:

```text
POST   /internal/sessions
GET    /internal/sessions/:sessionId
POST   /internal/sessions/:sessionId/reconnect
DELETE /internal/sessions/:sessionId
POST   /internal/sessions/:sessionId/messages
GET    /internal/health
```

## 9.2 Create session

Backend sends:

```json
{
  "connection_id": "uuid",
  "business_id": "uuid",
  "callback_url": "http://backend/internal/v1/whatsapp/events",
  "callback_secret": "short-lived/internal-secret-ref"
}
```

Gateway returns:

```json
{
  "session_id": "wa_sess_...",
  "status": "connecting"
}
```

## 9.3 Gateway events to backend

Normalized event envelope:

```json
{
  "event_id": "evt_...",
  "event_type": "message.received",
  "session_id": "wa_sess_...",
  "occurred_at": "2026-09-10T16:00:00Z",
  "payload": {}
}
```

Event types:

```text
connection.qr
connection.connected
connection.reconnecting
connection.disconnected
connection.logged_out
connection.failed

message.received
message.sent
message.status
message.failed
```

## 9.4 QR event

```json
{
  "event_type": "connection.qr",
  "payload": {
    "qr": "raw-qr-content",
    "expires_at": "..."
  }
}
```

Backend should transmit QR to frontend through realtime event; optionally render QR in frontend.

## 9.5 Incoming text event

```json
{
  "event_type": "message.received",
  "payload": {
    "whatsapp_message_id": "ABC...",
    "remote_jid": "923001234567@s.whatsapp.net",
    "from_phone": "+923001234567",
    "message_type": "text",
    "text": "zinger kitne ka hai?",
    "timestamp": "2026-09-10T16:00:00Z",
    "from_me": false
  }
}
```

## 9.6 Sending

Backend:

```json
{
  "to": "+923001234567",
  "client_message_id": "uuid",
  "type": "text",
  "text": "Zinger Burger Rs 650 ka hai."
}
```

Gateway returns acceptance result and later emits status events.

---

# 10. Baileys Session Persistence

Do not use ephemeral process memory.

Persist:

- Credentials
- Signal/pre-key state
- Device identity
- Session metadata

Storage options:

1. PostgreSQL encrypted blobs/JSON via a custom auth-state adapter
2. Encrypted filesystem volume for pilot only

Production-direction requirement:

- Credentials encrypted with application-managed encryption
- Backup carefully
- Rotate internal encryption keys with planned migration process
- Never log raw auth state

Session state mapping:

```text
created
→ connecting
→ qr_ready
→ connected

connected
→ reconnecting
→ connected

connected/reconnecting
→ logged_out
```

Bound reconnect attempts with backoff.

---

# 11. Incoming Message Processing

Laravel flow:

```text
Receive normalized gateway event
    ↓
Verify gateway signature/internal auth
    ↓
Event idempotency check
    ↓
Resolve whatsapp_connection/session
    ↓
Resolve business
    ↓
Normalize phone/JID
    ↓
Find/create customer
    ↓
Find/create conversation
    ↓
Unique WhatsApp message ID check
    ↓
Persist inbound message
    ↓
Update conversation summary fields
    ↓
Publish realtime event
    ↓
If AI mode, enqueue ProcessConversationMessage
```

Do not call n8n synchronously inside the gateway callback.

---

# 12. Queues and Concurrency

Redis queues:

Suggested names:

```text
default
whatsapp
ai
knowledge
broadcast
analytics
```

## 12.1 Per-conversation serialization

The AI job must acquire:

```text
lock:conversation:{conversation_id}
```

Only one AI process may modify a conversation/cart at a time.

Different conversations run in parallel.

Suggested job behavior:

- Lock TTL: safely greater than max AI job timeout
- Release in `finally`
- Retry with jitter if lock unavailable
- Never process later message before an earlier queued message in the same conversation

A dedicated conversation sequence number may be stored to guarantee ordering.

---

# 13. AI Request Lifecycle

## 13.1 Laravel job

`ProcessConversationMessage`

1. Load business
2. Load conversation
3. Abort if human mode
4. Load message
5. Load conversation summary/recent N messages
6. Generate tool token
7. Create `ai_run` with `queued/running`
8. Call `ChatbotEngine.respond()`
9. Validate response schema
10. Persist AI message
11. Send via `WhatsAppGateway`
12. Mark AI run completed
13. Publish realtime updates

## 13.2 n8n webhook input

```json
{
  "request_id": "airun_uuid",
  "business": {
    "id": "uuid",
    "vertical": "restaurant",
    "name": "Burger House Hyd"
  },
  "conversation": {
    "id": "uuid",
    "customer_id": "uuid",
    "language_hint": "roman_urdu",
    "summary": null,
    "recent_messages": []
  },
  "message": {
    "id": "uuid",
    "text": "zinger kitne ka hai?"
  },
  "tool_token": "signed-short-lived-token",
  "tool_base_url": "https://api.orderpilot.pk/internal/v1/ai/tools"
}
```

## 13.3 n8n output

Strict JSON only:

```json
{
  "request_id": "airun_uuid",
  "reply": "Zinger Burger Rs 650 ka hai.",
  "handoff_required": false,
  "intent": "catalog_query",
  "confidence": 0.97,
  "used_tools": [
    {
      "name": "search_catalog",
      "success": true
    }
  ]
}
```

Never let free-form output directly execute a backend action.

---

# 14. AI Tool API

All tool calls:

```text
Authorization: Bearer {tool_token}
```

Token claims:

```json
{
  "iss": "orderpilot",
  "aud": "orderpilot-ai-tools",
  "business_id": "uuid",
  "conversation_id": "uuid",
  "allowed_tools": ["search_catalog", "search_knowledge"],
  "exp": 1789050000
}
```

Backend ignores any `business_id` in the body and uses the token claim.

Initial tools:

```text
POST /internal/v1/ai/tools/catalog/search
GET  /internal/v1/ai/tools/catalog/items/:id
GET  /internal/v1/ai/tools/business/info
POST /internal/v1/ai/tools/knowledge/search
```

Later:

```text
GET  /internal/v1/ai/tools/cart
POST /internal/v1/ai/tools/cart/items
PATCH /internal/v1/ai/tools/cart/items/:id
DELETE /internal/v1/ai/tools/cart/items/:id
POST /internal/v1/ai/tools/orders
GET  /internal/v1/ai/tools/orders/:id
POST /internal/v1/ai/tools/bookings/availability
POST /internal/v1/ai/tools/bookings
POST /internal/v1/ai/tools/appointments/availability
POST /internal/v1/ai/tools/appointments
POST /internal/v1/ai/tools/inquiries
```

Write tools require stronger validation and idempotency keys.

---

# 15. RAG Architecture

Recommended store:

```text
PostgreSQL + pgvector
```

Do not give n8n arbitrary SQL access.

Option A preferred:

```text
n8n
→ OrderPilot search_knowledge tool
→ backend
→ pgvector
```

Ingestion may be n8n-driven through a controlled indexer callback.

## 15.1 Embedding dimension

Choose one embedding model before creating the vector index.

Example:

```text
embedding vector(768)
```

The actual dimension must match the configured model. Do not mix dimensions in one column/index.

## 15.2 Search

Search function requirements:

- Mandatory `business_id`
- Optional source type/category
- Similarity threshold
- Max result count
- Return source IDs + snippets + similarity
- Never return another tenant's row
- Operating Hours Authority: Structured `business_hours` in backend database is the canonical source of truth for operating status and timings. RAG / Search_Knowledge may contain descriptive or historical details but must NOT override structured `business_hours`.

---

# 16. Knowledge Ingestion

Backend:

```text
POST knowledge source
→ store source
→ status processing
→ enqueue indexing
```

Indexer:

```text
N8nKnowledgeIndexer
→ n8n ingestion webhook
```

n8n may:

- Fetch file through short-lived signed URL
- Extract text
- Normalize
- Chunk
- Create embeddings
- POST chunks back to controlled backend ingestion endpoint

Preferred for DB security:

```text
n8n → backend /internal/v1/knowledge/index-result
```

rather than direct DB insert.

Result includes:

```json
{
  "source_id": "uuid",
  "chunks": [
    {
      "chunk_index": 0,
      "content": "...",
      "embedding": [0.1, 0.2],
      "metadata": {}
    }
  ]
}
```

Backend enforces source/business ownership.

---

# 17. Realtime

Backend emits domain events through Laravel Reverb or equivalent.

Channels:

```text
private-business.{business_id}
private-conversation.{conversation_id}
```

Events:

```text
WhatsAppConnectionUpdated
MessageCreated
MessageStatusUpdated
ConversationUpdated
HandlingModeChanged
OrderUpdated
BookingUpdated
AppointmentUpdated
InquiryUpdated
KnowledgeSourceUpdated
```

Frontend query cache strategy:

- Directly append/update messages where safe
- Invalidate conversations summary after message events
- Invalidate vertical operation queries on operation updates

---

# 18. Domain Status Machines

## Restaurant order

Allowed:

```text
new → confirmed
confirmed → preparing
preparing → ready
ready → completed

new/confirmed/preparing/ready → cancelled
```

## Salon booking

```text
pending → confirmed
confirmed → in_progress
in_progress → completed

pending/confirmed/in_progress → cancelled
```

## Ecommerce order

```text
new → confirmed
confirmed → processing
processing → shipped
shipped → delivered

new/confirmed/processing → cancelled
```

Cancellation after shipment should require explicit business rule if enabled.

## Clinic appointment

```text
pending → confirmed
confirmed → checked_in
checked_in → completed

pending/confirmed → cancelled
```

## Inquiry

```text
new → contacted | lost
contacted → qualified | lost
qualified → closed | lost
closed → new
lost → new
```

These transitions are backend-enforced.

---

# 19. Financial Rules

Never trust totals from frontend or LLM.

For restaurant/ecommerce:

```text
canonical unit price
+ variant price adjustment
+ add-ons
× quantity
= line total

sum line totals
- valid discount
+ delivery fee
= final total
```

Store calculation snapshot on order items so historical order totals do not change when catalog prices later change.

---

# 20. File Storage

Knowledge files/images should use an abstraction.

Pilot options:

- Local persistent volume
- S3-compatible storage

Requirements:

- Private by default
- MIME validation
- Size limit
- Malware scanning later
- Signed short-lived retrieval URL for n8n
- No permanent public upload URLs for private knowledge docs

---

# 21. Logging and Observability

Use a request/correlation ID across:

```text
Baileys event
→ backend request
→ queue job
→ ai_run
→ n8n request
→ tool calls
→ outbound message
```

Log structured fields:

- request_id
- business_id
- conversation_id
- message_id
- ai_run_id
- session_id
- duration_ms
- status

Never log:

- Baileys auth secrets
- Database password
- Redis password
- LLM API keys
- n8n credentials
- Full access/tool tokens

---

# 22. Retry Policies

## Gateway callback
Gateway may retry if backend unavailable.

Backend event endpoint is idempotent by `event_id`.

## Outbound WhatsApp
Retry transient errors with exponential backoff.
Do not retry permanent invalid-recipient errors indefinitely.

## AI
Recommended initial:

- Max 1 automatic retry for transient n8n/LLM failures
- Total wall-clock timeout bounded
- After repeated failure: mark `needs_attention`, optionally human takeover

## Knowledge
Retry transient ingestion failures.
Keep source status `failed` with readable error.

---

# 23. Rate Limiting

Public API:

- Login/signup/password endpoints
- Manual send endpoint
- Knowledge upload
- Broadcast
- Heavy analytics

Internal AI tools:

- Token-scoped
- Request-per-run bounds
- Max tool calls per run
- Max retrieved chunks
- Max prompt size

AI must not be able to loop indefinitely through tools.

---

# 24. Deployment

Fastest pilot deployment:

```text
Frontend:
Vercel

VPS / Docker Compose:
├── nginx
├── backend (php-fpm)
├── queue-worker
├── scheduler
├── whatsapp-gateway
├── n8n
├── postgres + pgvector
└── redis
```

Suggested DNS:

```text
orderpilot.pk             → frontend
api.orderpilot.pk         → backend
automation.orderpilot.pk  → n8n (protected)
```

WhatsApp gateway should be Docker-internal unless an operational endpoint must be exposed through authenticated backend proxy.

---

# 25. Health Checks

Backend:

```text
GET /health/live
GET /health/ready
```

Gateway:

```text
GET /internal/health
```

Readiness should check:

- PostgreSQL
- Redis
- queue availability
- optionally n8n reachability (degraded, not always hard-fail)
- gateway reachability

Do not report sensitive configuration.

---

# 26. Testing Requirements

## Unit

- Status transitions
- Total calculations
- Capability logic
- Tenant scoping helpers
- AI response schema validation
- Tool token validation
- Phone normalization

## Feature/API

- Auth
- Cross-tenant access denial
- Customers CRUD
- Menu/products/services
- Conversation takeover
- Send message
- Gateway events
- Duplicate inbound message
- AI job dispatch
- Tool endpoints
- Knowledge search

## Integration

- Backend ↔ gateway
- Backend ↔ n8n
- Backend ↔ pgvector
- Realtime frontend channel

## Concurrency

Simulate:

- 50 different conversations at one business
- 3–5 rapid messages in one conversation
- duplicate Baileys event
- n8n timeout
- gateway disconnect/reconnect

Acceptance:
No cross-conversation context mixing and no duplicate business actions.

---

# 27. Implementation Sequence

1. Create Laravel backend and PostgreSQL/Redis containers
2. Add auth/business/membership
3. Implement common API conventions and tenant middleware
4. Implement catalog/services/customer APIs matching frontend
5. Build Baileys gateway
6. Implement WhatsApp connection/session APIs
7. Implement conversations/messages
8. Add realtime
9. Connect existing Inbox frontend
10. Add Redis AI queue/locks
11. Add ChatbotEngine abstraction
12. Implement N8nChatbotEngine
13. Implement read-only AI tools
14. Add knowledge sources
15. Enable pgvector
16. Implement N8nKnowledgeIndexer
17. Implement business-scoped RAG
18. Pilot grounded informational chatbot
19. Add restaurant cart/order tools
20. Add remaining vertical transactional tools
21. Add operational hardening
22. Add native/hybrid AI later

---

# 28. Non-Negotiable Engineering Rules

- No n8n direct business DB access for chatbot tools
- No business logic in Baileys gateway
- No LLM-calculated financial totals
- No unscoped vector search
- No global/shared conversation memory
- No AI processing when `handling_mode=human`
- No raw Baileys credentials in frontend/logs
- No write tool without backend validation/idempotency
- No frontend-only authorization assumption
- No coupling controllers directly to n8n or Baileys implementations
