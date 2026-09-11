# OrderPilot Product Requirements Document (PRD)

**Version:** 2.0  
**Status:** Backend implementation handoff  
**Product:** OrderPilot  
**Primary market:** Hyderabad, Sindh, Pakistan  
**Current state:** Business frontend exists and is mock/API-abstraction based. Backend, live WhatsApp transport, and AI runtime are now to be implemented.  
**Architecture decision for this version:** Custom OrderPilot backend is the source of truth. Baileys is used initially as the WhatsApp linked-device gateway. n8n is used initially for AI chatbot/RAG/tool orchestration. The backend must be designed so n8n can later be supplemented or replaced by a native/hybrid AI engine without frontend rewrites.

---

# 1. Product Summary

OrderPilot is a multi-business WhatsApp AI operations platform for SMBs.

A customer messages a business on WhatsApp. OrderPilot receives the message, saves the customer and conversation, allows an AI assistant to answer from trusted business data, and converts conversations into structured business actions such as:

- Restaurant orders
- Salon/barber bookings
- Ecommerce orders
- Clinic appointments
- Agency service inquiries
- Generic service inquiries

The business owner manages all of this from the OrderPilot dashboard.

The core product loop is:

```text
WhatsApp customer
    ↓
OrderPilot receives the message
    ↓
Customer + conversation saved
    ↓
AI handling OR human handling
    ↓
Structured backend tools + RAG knowledge
    ↓
Answer returned to WhatsApp
    ↓
Structured business action created when required
    ↓
Dashboard updates in real time
```

---

# 2. Product Principles

1. **The backend owns truth.** Prices, availability, stock, slots, carts, totals, order status, booking status, and permissions must come from the OrderPilot backend.
2. **The LLM understands language, not business truth.** It may interpret intent and write natural responses, but may not invent exact business facts.
3. **RAG is for knowledge.** FAQs, policies, documents, website information, delivery information, business descriptions, and long-form instructions belong in the knowledge system.
4. **Structured tools are for transactions.** Menu/product/service lookup, availability, cart, totals, order creation, booking, appointment, and inquiry creation must be backend operations.
5. **n8n is an AI orchestration layer, not the system of record.**
6. **Baileys is transport only.** It must not contain business logic or AI logic.
7. **Every tenant is isolated.** A business must never access another business's data, chats, knowledge, or operations.
8. **Every conversation is isolated.** Concurrent chats from the same business must never share memory/state.
9. **Human takeover is explicit.** When a human takes over, automated AI replies stop immediately.
10. **The architecture must support future replacement of Baileys and n8n through adapters.**

---

# 3. Existing Frontend Baseline

The existing frontend is built with:

- React
- TypeScript
- Vite
- Tailwind CSS
- shadcn/Radix UI primitives
- React Router
- TanStack Query
- Zustand
- React Hook Form
- Zod
- Recharts
- dnd-kit
- Lucide React
- date-fns
- Vitest

The frontend already contains six verticals and universal modules.

## 3.1 Existing verticals

| Vertical | Main operation | Catalog |
|---|---|---|
| Restaurant | Orders | Menu |
| Salon / Barber | Bookings | Services |
| Ecommerce | Orders | Products |
| Clinic | Appointments | Services |
| Agency | Inquiries | Services |
| Other | Inquiries | Services |

## 3.2 Existing universal modules

- Authentication screens
- Onboarding
- Dashboard shell
- Customers
- WhatsApp Inbox
- Broadcast
- Knowledge
- Analytics
- Settings

## 3.3 Frontend integration requirement

The backend must replace the existing mock API implementations behind the current API modules and query hooks.

Target migration:

```text
Current:
Page → TanStack Query hook → API module → in-memory mock

Target:
Page → TanStack Query hook → API module → OrderPilot backend
```

The UI should not be rewritten to integrate the backend.

---

# 4. Users and Roles

## 4.1 Business Owner

Can:

- Manage business profile
- Connect WhatsApp
- Manage catalog/services
- View and manage operations
- View customers
- View and reply to conversations
- Take over/return chats to AI
- Manage knowledge
- Send broadcasts
- View analytics
- Manage staff later

## 4.2 Manager

MVP direction:

- Manage operations
- Manage customers
- Manage inbox
- Manage catalog/services
- View analytics

Sensitive account/platform settings can be restricted.

## 4.3 Operator

MVP direction:

- Handle inbox
- Handle orders/bookings/appointments/inquiries
- Limited customer access
- No billing or high-risk settings

## 4.4 Platform Admin / Super Admin

Future/internal role.

Can eventually manage:

- Businesses
- Plans
- Feature flags
- WhatsApp connectivity
- AI usage
- Platform analytics
- Audit logs
- Global settings

Backend authorization must support this even if the Super Admin frontend is implemented later.

---

# 5. Multi-Tenant Model

A business is the tenant boundary.

Every business-owned record must include or resolve to a `business_id`.

Examples:

```text
customers.business_id
conversations.business_id
messages.business_id
menu_items.business_id
orders.business_id
services.business_id
bookings.business_id
appointments.business_id
inquiries.business_id
knowledge_sources.business_id
knowledge_chunks.business_id
broadcasts.business_id
```

The authenticated user may only access businesses where they have membership.

---

# 6. Business Capabilities

The frontend uses capability-driven navigation. Backend authorization must follow the same principle.

Capabilities:

```text
orders
bookings
appointments
inquiries
menu
products
services
customers
inbox
broadcast
knowledge
analytics
```

## 6.1 Capability matrix

### Restaurant
`orders, menu, customers, inbox, broadcast, knowledge, analytics`

### Salon
`bookings, services, customers, inbox, broadcast, knowledge, analytics`

### Ecommerce
`orders, products, customers, inbox, broadcast, knowledge, analytics`

### Clinic
`appointments, services, customers, inbox, broadcast, knowledge, analytics`

### Agency
`inquiries, services, customers, inbox, broadcast, knowledge, analytics`

### Other
`inquiries, services, customers, inbox, broadcast, knowledge, analytics`

Backend endpoints must reject unavailable capabilities even if a frontend route is manipulated.

---

# 7. Authentication Requirements

The backend must provide:

- Signup
- Login
- Logout
- Current authenticated user
- Password reset request
- Password reset completion
- Business membership resolution
- Role resolution

Security preference:

- Prefer secure HttpOnly session/cookie auth for production SPA deployments under compatible domains.
- A bearer-token approach may be used during early development if centrally abstracted, but permanent secrets must never be exposed.
- The frontend must never receive service credentials for n8n, Baileys, Redis, database, or AI providers.

---

# 8. Business / Workspace Requirements

Each business includes:

- ID
- Name
- Slug
- Vertical
- Address
- Area
- City
- Country
- Phone
- WhatsApp phone
- Currency
- Timezone
- Status
- AI enabled state
- Created/updated timestamps

Restaurant-specific workspace settings may include:

- Preparation time
- Delivery fee
- Minimum order
- Delivery enabled
- Pickup enabled

The frontend currently expects a workspace-shaped response. Backend may model this as `businesses` internally while preserving the frontend contract.

---

# 9. WhatsApp Connection Requirements

## 9.1 Current transport choice

For the first working version, use **Baileys** as a linked-device WhatsApp gateway.

The architecture must isolate it behind:

```text
WhatsAppGateway
    └── BaileysWhatsAppGateway
```

so a future official provider can replace it without rewriting domain logic.

## 9.2 Business connection flow

```text
Business owner
    ↓
OrderPilot Settings → WhatsApp
    ↓
Connect WhatsApp
    ↓
Backend creates connection/session
    ↓
Baileys gateway starts session
    ↓
QR generated
    ↓
QR shown in OrderPilot frontend
    ↓
Owner scans through WhatsApp Linked Devices
    ↓
Gateway reports connected
    ↓
Backend persists connection state
    ↓
Frontend shows Connected
```

## 9.3 Connection states

Required states:

- `disconnected`
- `connecting`
- `qr_ready`
- `connected`
- `reconnecting`
- `logged_out`
- `failed`

## 9.4 Session requirements

Baileys session/auth data:

- Must be server-side only
- Must be encrypted at rest
- Must never be returned to the browser
- Must survive process restart
- Must support reconnect
- Must be scoped to one business
- Must be invalidated after explicit logout/disconnect

## 9.5 Transport responsibility

Baileys gateway may:

- Create session
- Emit QR
- Receive message
- Send message
- Receive delivery/read updates where available
- Report connection state
- Reconnect

Baileys gateway may NOT:

- Query menu/catalog
- Calculate prices
- Manage cart
- Run RAG
- Call the LLM directly
- Decide whether AI/human handles a chat
- Write business domain records directly

---

# 10. WhatsApp Inbox Requirements

The existing frontend Inbox must become live.

## 10.1 Incoming message path

```text
WhatsApp
    ↓
Baileys gateway
    ↓
OrderPilot internal webhook/event endpoint
    ↓
Normalize event
    ↓
Resolve business from WhatsApp session
    ↓
Find/create customer
    ↓
Find/create conversation
    ↓
Deduplicate by WhatsApp message ID
    ↓
Save message
    ↓
Emit realtime dashboard event
    ↓
If handling_mode = ai, enqueue AI processing
```

## 10.2 Conversation fields

A conversation must track:

- Business
- Customer
- Channel
- Last message
- Last message timestamp
- Unread count
- Handling mode
- Assigned operator later
- AI status
- Last AI error if any
- Active operation/cart reference if required
- Conversation summary/context state

## 10.3 Handling modes

```text
ai
human
```

When `human`:

- Incoming messages still save
- Inbox still updates
- n8n/AI is not called

When returned to `ai`:

- New incoming messages may enter AI pipeline again
- Existing conversation history remains available

## 10.4 Manual operator reply

```text
Frontend
    ↓
POST conversation message
    ↓
Backend validates membership + mode
    ↓
Save outbound message
    ↓
Baileys gateway send
    ↓
Update message status
    ↓
Realtime frontend update
```

---

# 11. Concurrency and Conversation Isolation

The system must support many concurrent customers at one business without state mixing.

Each AI job must be scoped by:

- `business_id`
- `customer_id`
- `conversation_id`
- `message_id`

Never use `business_id` alone as AI memory/session identity.

## 11.1 Same business, different customers

These are safe to process in parallel:

```text
Restaurant A / Conversation 1
Restaurant A / Conversation 2
Restaurant A / Conversation 3
...
```

## 11.2 Same conversation, rapid messages

Messages from one conversation must be processed sequentially.

Example:

```text
"zinger"
"2 krdo"
"delivery qasimabad"
```

must not produce three out-of-order AI writes.

Required mechanism:

- Per-conversation Redis lock or serialized queue
- Message ID deduplication
- Optional short message aggregation/debounce window later

---

# 12. AI Architecture Requirements

## 12.1 Initial architecture

```text
Backend AI job
    ↓
ChatbotEngine interface
    ↓
N8nChatbotEngine
    ↓
n8n workflow
    ↓
LLM + backend tool calls + RAG
    ↓
Strict JSON result
    ↓
Backend validation
    ↓
Save/send response
```

## 12.2 Future architecture

The backend must support:

```text
ChatbotEngine
├── N8nChatbotEngine
└── NativeChatbotEngine
```

Possible future routing:

- n8n for some businesses
- native engine for others
- native structured tools + n8n external automations
- fallback between engines

No frontend changes should be required.

---

# 13. AI Reliability Requirements

The system must prevent the original failure mode where AI invents business information.

## 13.1 Structured backend truth

Backend tools are authoritative for:

- Menu/product/service data
- Current price
- Availability
- Stock
- Variants
- Add-ons
- Cart
- Quantity
- Discounts
- Delivery fee
- Totals
- Order status
- Booking slots
- Appointment slots
- Inquiry state

## 13.2 RAG knowledge

RAG is authoritative for:

- FAQs
- Policies
- Business information
- Delivery areas
- Working hours
- Documents
- Website content
- Additional instructions
- Descriptive/non-transactional information

## 13.3 Missing information

If a tool/RAG source cannot provide a fact:

- AI must not guess
- AI should communicate uncertainty simply
- AI may request clarification
- AI may recommend human takeover when appropriate

## 13.4 Response style

Default:

- Short
- Natural
- Helpful
- Roman Urdu if customer uses Roman Urdu
- English if customer uses English
- No technical AI language
- Typically 1–2 concise messages

---

# 14. n8n Requirements

n8n is initially the chatbot/RAG orchestrator.

## 14.1 n8n must be stateless regarding business-critical state

Do not rely on n8n memory for:

- Cart
- Selected items
- Totals
- Active order
- Booking state
- Appointment state
- Human takeover state
- Tenant identity

The OrderPilot backend/database owns this state.

## 14.2 n8n request contract

Backend provides:

- `request_id`
- `business_id`
- `conversation_id`
- `customer_id`
- `message_id`
- incoming message
- recent conversation history/summary
- language hint
- business type
- signed short-lived `tool_token`

n8n should not receive raw database credentials.

## 14.3 Backend AI tools

Initial read-only tools:

- `search_catalog`
- `get_catalog_item`
- `get_business_info`
- `search_knowledge`
- `get_working_hours`
- `get_delivery_info`

Later write tools:

- `get_cart`
- `add_to_cart`
- `remove_from_cart`
- `update_cart_quantity`
- `create_order`
- `check_booking_slots`
- `create_booking`
- `reschedule_booking`
- `create_appointment`
- `create_inquiry`
- `get_operation_status`

## 14.4 Tool security

A tool token must be:

- Short lived
- Signed by OrderPilot
- Scoped to one business
- Scoped to one conversation where relevant
- Limited to an allowlist of tools
- Rejected after expiry

Backend derives `business_id` from the token. n8n must not be allowed to override tenant identity in tool requests.

---

# 15. Knowledge/RAG Requirements

## 15.1 Knowledge sources

Supported source types:

- Business information
- FAQ
- Additional instructions
- File
- Website

## 15.2 Ingestion flow

```text
Business saves/upload source
    ↓
Backend stores original source
    ↓
Source status = processing
    ↓
Backend triggers n8n ingestion workflow
    ↓
Extract text
    ↓
Clean
    ↓
Chunk
    ↓
Generate embeddings
    ↓
Store business-scoped vectors
    ↓
Source status = ready
```

## 15.3 Vector isolation

Every knowledge chunk must include `business_id`.

Every similarity search must apply `business_id` filtering before returning context.

## 15.4 Structured catalog exclusion

Do not use embeddings as the canonical source for:

- Price
- Availability
- Stock
- Variant price
- Add-on price
- Current operational status

---

# 16. Restaurant Requirements

Existing frontend behavior must be preserved.

## 16.1 Orders

Lifecycle:

```text
new
→ confirmed
→ preparing
→ ready
→ completed

active state
→ cancelled
```

Restaurant keeps a Kanban view for active status.

Backend calculates:

- Item price
- Variant adjustments
- Add-on totals
- Subtotal
- Discount
- Delivery fee
- Final total

The LLM never calculates these values.

## 16.2 Menu

Fields include:

- Name
- Category
- Price
- Description
- Image
- Availability

Optional AI-support fields:

- Aliases
- Ingredients
- Spice level
- Dietary type
- Serving size
- Prep time
- Variants
- Add-ons

---

# 17. Salon Requirements

Bookings:

```text
pending
→ confirmed
→ in_progress
→ completed

active
→ cancelled
```

Support:

- Customer
- Service
- Staff
- Date
- Time
- Duration
- Price
- Notes
- Source

Services support staff assignment.

---

# 18. Ecommerce Requirements

Order lifecycle:

```text
new
→ confirmed
→ processing
→ shipped
→ delivered

active
→ cancelled
```

Products include:

- Name
- Description
- Category
- Price
- Compare-at price
- SKU
- Stock
- Image
- Active state
- Variants
- AI details

Ecommerce keeps table/list order UI rather than restaurant Kanban.

---

# 19. Clinic Requirements

Clinic is appointment/service management only.

Appointment lifecycle:

```text
pending
→ confirmed
→ checked_in
→ completed

active
→ cancelled
```

Explicitly out of scope:

- Diagnosis
- Medical records
- Prescriptions
- Lab results
- Patient charts
- Clinical history

---

# 20. Agency and Other Requirements

Both share an inquiry domain.

Lifecycle:

```text
new
→ contacted
→ qualified
→ closed

new/contacted/qualified
→ lost

closed/lost
→ new (reopen)
```

The MVP is not a full CRM.

---

# 21. Customers Requirements

Universal customer record includes:

- Name
- Phone
- Email
- Area
- Address
- Tags
- Notes
- Aggregate activity
- Total value/spend where applicable
- Last activity

Customer context adapts by vertical.

---

# 22. Broadcast Requirements

Initial product:

- Audience selection
- Message composition
- Recipient estimate/count
- Send
- History
- Delivery/read metrics where available

Because Baileys is unofficial, broad/bulk automated messaging presents operational risk. For the first pilot, broadcasts should be feature-flagged or disabled until rate/risk behavior is tested.

---

# 23. Analytics Requirements

Backend must eventually serve timeframe-based analytics:

- today
- 7days
- 30days

Metrics vary by vertical but include:

- Operational count
- Revenue where applicable
- Customer count
- Top products/services/items
- AI conversations
- AI handled %
- Human takeover %

Analytics can be computed from transactional tables first; dedicated aggregates can be added later.

---

# 24. Realtime Requirements

Inbox should update without full-page refresh.

Realtime events should cover:

- `message.received`
- `message.sent`
- `message.delivered`
- `message.read`
- `conversation.updated`
- `conversation.handling_changed`
- `whatsapp.connection_updated`
- `operation.created`
- `operation.updated`

Recommended backend mechanism: Laravel broadcasting/Reverb or compatible WebSocket service.

TanStack Query caches should be invalidated/updated when events arrive.

---

# 25. Failure Handling

## 25.1 AI timeout

If n8n/LLM fails:

- Log AI run as failed
- Retry according to policy
- Do not send invented fallback content
- Optionally move conversation to human mode after repeated failure
- Surface attention state in inbox

## 25.2 WhatsApp send failure

- Message stays in DB with `failed`
- Retry if failure is transient
- Do not duplicate the outgoing message
- Surface failed state in Inbox

## 25.3 Duplicate inbound event

`whatsapp_message_id` must be unique per connection/business.

Duplicate event:

```text
already saved → acknowledge/ignore
```

## 25.4 Disconnected WhatsApp

- Set connection status
- Attempt bounded reconnect
- Notify frontend
- Prevent unlimited reconnect loop

---

# 26. Security Requirements

- All public APIs authenticate users
- Tenant membership checked server-side
- Capability checked server-side
- Internal n8n and Baileys endpoints authenticated
- Baileys auth/session data encrypted
- LLM keys stored only server-side/n8n credential store
- Database not publicly exposed
- Redis not publicly exposed
- n8n editor protected
- File uploads validated
- Request bodies validated
- Rate limiting on auth and high-cost endpoints
- Audit sensitive admin actions
- Logs must redact secrets/session material

---

# 27. MVP Rollout Order

## Phase 1 — Backend foundation
- Auth
- Business/workspace
- Memberships
- PostgreSQL
- Redis
- API response conventions
- Existing frontend integration foundation

## Phase 2 — WhatsApp connection
- Baileys gateway
- QR connection
- Persisted sessions
- Reconnect
- Connection UI

## Phase 3 — Live inbox
- Customers
- Conversations
- Messages
- Manual send
- Realtime
- AI/human mode

## Phase 4 — Initial AI
- n8n ChatbotEngine
- Gemini/LLM
- Read-only catalog tools
- Business info
- Strict response contract

## Phase 5 — RAG
- Knowledge sources
- Uploads
- n8n ingestion
- pgvector
- Business-scoped retrieval

## Phase 6 — Restaurant transactional AI
- Cart
- Add/remove/update items
- Backend totals
- Create order
- Order status

## Phase 7 — Remaining vertical AI
- Salon bookings
- Ecommerce orders
- Clinic appointments
- Agency/Other inquiries

## Phase 8 — Hardening
- Concurrency
- Retry
- Rate limits
- Observability
- Backups
- Security review

## Phase 9 — Hybrid AI
- NativeChatbotEngine
- Engine routing
- n8n retained for useful workflows/integrations

---

# 28. First Working Milestone

The first production-like milestone is:

```text
1 real restaurant
→ owner logs in
→ menu exists in backend
→ knowledge exists in backend
→ owner scans QR and connects WhatsApp
→ customer sends a real message
→ message appears in OrderPilot Inbox
→ backend invokes n8n
→ n8n calls OrderPilot catalog/RAG tools
→ AI produces grounded response
→ backend saves response
→ Baileys sends response
→ response appears in Inbox
→ owner can Take Over
→ owner can manually reply
→ owner can Return to AI
```

Do not block this milestone on cart/order creation.

---

# 29. Acceptance Criteria

Backend MVP is acceptable when:

- A user can authenticate
- A user can access only their businesses
- Business vertical/capabilities drive API access
- WhatsApp can connect through QR
- Session persists across restart
- Incoming messages create/update customer and conversation
- Messages appear in Inbox
- Manual replies reach WhatsApp
- AI mode invokes n8n
- Human mode suppresses AI
- Different conversations cannot mix
- Rapid messages in one conversation remain ordered
- Catalog price/availability comes from backend tools
- RAG is business-scoped
- n8n has no raw DB access
- AI response is persisted before/with send lifecycle
- Failed messages/runs are observable
- Existing frontend can consume real APIs with minimal changes
- The backend is ready for a future NativeChatbotEngine and MetaCloudGateway

---

# 30. Out of Scope for Initial Backend Milestone

- Official Meta Cloud API migration
- Native AI engine
- Complex Super Admin billing
- Full CRM
- ERP
- Full inventory/warehouse system
- Medical records
- Advanced broadcast automation
- Voice AI
- Omnichannel messaging
- Visual workflow builder
- Multi-agent framework
- Kafka/microservices architecture
- Premature horizontal scaling

---

# 31. Product Definition

OrderPilot is complete as an MVP when a WhatsApp conversation can reliably become a grounded AI-assisted business interaction, appear in the business dashboard, be taken over by a human, and later become the correct structured business action without the AI owning business truth.
