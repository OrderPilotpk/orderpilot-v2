# OrderPilot Backend Architecture & API Schema

**Version:** 1.0  
**Base public API:** `/api/v1`  
**Internal API:** `/internal/v1`  
**Primary goal:** Make the existing frontend operational without rewriting UI while supporting WhatsApp, n8n AI/RAG, multi-tenancy, and future hybrid AI.

---

# 1. Architecture Overview

```text
React
  ↓ HTTPS
Laravel API
  ├── PostgreSQL
  ├── Redis
  ├── Realtime
  ├── Baileys Gateway (internal)
  └── n8n (internal)
        └── calls controlled AI Tool API
```

The Laravel backend is the source of truth.

---

# 2. Suggested Laravel Modules

```text
app/
├── Domain/
│   ├── Auth/
│   ├── Business/
│   ├── Customer/
│   ├── WhatsApp/
│   ├── Conversation/
│   ├── Restaurant/
│   ├── Salon/
│   ├── Ecommerce/
│   ├── Clinic/
│   ├── Inquiry/
│   ├── Knowledge/
│   ├── Broadcast/
│   ├── Analytics/
│   └── AI/
├── Http/
│   ├── Controllers/Api/V1/
│   ├── Controllers/Internal/V1/
│   ├── Middleware/
│   ├── Requests/
│   └── Resources/
├── Jobs/
├── Events/
├── Listeners/
├── Policies/
├── Services/
│   ├── WhatsApp/
│   └── AI/
└── Support/
```

Interfaces:

```php
interface WhatsAppGateway {}
interface ChatbotEngine {}
interface KnowledgeIndexer {}
```

---

# 3. Public API Conventions

## 3.1 Success

```json
{
  "data": {},
  "meta": {}
}
```

For lists:

```json
{
  "data": [],
  "meta": {
    "page": 1,
    "per_page": 50,
    "total": 100
  }
}
```

## 3.2 Error

```json
{
  "error": {
    "code": "RESOURCE_NOT_FOUND",
    "message": "Customer not found.",
    "request_id": "req_uuid"
  }
}
```

Common codes:

```text
UNAUTHENTICATED
FORBIDDEN
BUSINESS_ACCESS_DENIED
CAPABILITY_NOT_AVAILABLE
VALIDATION_ERROR
RESOURCE_NOT_FOUND
STATUS_TRANSITION_INVALID
WHATSAPP_NOT_CONNECTED
WHATSAPP_SEND_FAILED
AI_UNAVAILABLE
AI_RESPONSE_INVALID
KNOWLEDGE_NOT_READY
CONFLICT
RATE_LIMITED
```

---

# 4. Authentication API

## POST `/auth/signup`

Request:

```json
{
  "name": "Ali Raza",
  "email": "ali@example.com",
  "phone": "+923001234567",
  "password": "secret",
  "password_confirmation": "secret"
}
```

Response:

```json
{
  "data": {
    "user": {
      "id": "uuid",
      "name": "Ali Raza",
      "email": "ali@example.com",
      "role": "owner"
    }
  }
}
```

## POST `/auth/login`

```json
{
  "email": "ali@example.com",
  "password": "secret"
}
```

## POST `/auth/logout`

No body.

## GET `/auth/me`

Response includes:

- user
- accessible businesses
- current/default business ID

## POST `/auth/forgot-password`

```json
{"email":"ali@example.com"}
```

## POST `/auth/reset-password`

Framework-compatible reset payload.

---

# 5. Business / Workspace API

All business-scoped requests require authenticated business context.

Support:

```text
X-Business-Id: uuid
```

Optional compatibility alias:

```text
X-Workspace-Id: uuid
```

## GET `/workspace`

Return shape compatible with current frontend:

```json
{
  "data": {
    "id": "uuid",
    "name": "Burger House Hyd",
    "slug": "burger-house-hyd",
    "vertical": "restaurant",
    "city": "Hyderabad",
    "area": "Latifabad Unit 7",
    "address": "...",
    "phone": "+923001234567",
    "whatsappPhone": "+923001234567",
    "whatsappConnected": true,
    "currency": "PKR",
    "timezone": "Asia/Karachi",
    "prepTimeMinutes": 20,
    "deliveryFee": 150,
    "minOrder": 500,
    "capabilities": [
      "orders",
      "menu",
      "customers",
      "inbox",
      "broadcast",
      "knowledge",
      "analytics"
    ]
  }
}
```

## PATCH `/workspace`

Partial settings update.

## GET `/businesses`

For users with multiple memberships.

## POST `/businesses`

Creates business during onboarding.

---

# 6. Customers API

## GET `/customers`

Query:

```text
search
tag
page
per_page
```

## GET `/customers/{id}`

Returns customer + summarized vertical context.

## POST `/customers`

Manual create.

## PATCH `/customers/{id}`

Editable:

- name
- email
- area
- address
- notes
- tags

Phone changes should be validated carefully because WhatsApp identity may depend on normalized phone/JID.

---

# 7. WhatsApp Connection API

## GET `/whatsapp/connection`

Response:

```json
{
  "data": {
    "id": "uuid",
    "provider": "baileys",
    "status": "connected",
    "phone": "+923001234567",
    "connected_at": "...",
    "last_seen_at": "...",
    "qr_expires_at": null
  }
}
```

## POST `/whatsapp/connect`

Creates or restarts a connection.

Response:

```json
{
  "data": {
    "connection_id": "uuid",
    "status": "connecting"
  }
}
```

QR arrives through realtime `WhatsAppConnectionUpdated`, or the API may temporarily return current QR status.

## GET `/whatsapp/connection/qr`

Use only if realtime is unavailable.

Response:

```json
{
  "data": {
    "status": "qr_ready",
    "qr": "...",
    "expires_at": "..."
  }
}
```

## POST `/whatsapp/reconnect`

Requests bounded reconnect.

## DELETE `/whatsapp/connection`

Explicit logout/disconnect. Invalidates stored session.

---

# 8. Conversations API

## GET `/conversations`

Query:

```text
status=all|unread|ai_handled|takeover
search
page
per_page
```

Return current frontend-compatible shape plus stable machine timestamps.

## GET `/conversations/{id}`

Includes messages or messages can be separately paginated.

## GET `/conversations/{id}/messages`

Query:

```text
before_id
limit
```

## POST `/conversations/{id}/messages`

Manual operator send.

Request:

```json
{
  "type": "text",
  "text": "Ji sir, order ready hai."
}
```

Behavior:

1. Validate business membership
2. Validate conversation belongs to business
3. Persist outgoing message as queued
4. Send via WhatsAppGateway
5. Update status asynchronously

## POST `/conversations/{id}/takeover`

```json
{"takeover": true}
```

Maps to:

```text
handling_mode = human
```

## POST `/conversations/{id}/return-to-ai`

Maps to:

```text
handling_mode = ai
```

## POST `/conversations/{id}/read`

Marks current user/business unread state as read.

---

# 9. Restaurant API

## GET `/restaurant/orders`

Query:

```text
status
search
startDate
endDate
page
per_page
```

## GET `/restaurant/orders/{id}`

## POST `/restaurant/orders`

Manual order creation.

Backend calculates totals.

## PATCH `/restaurant/orders/{id}/status`

```json
{"status":"confirmed"}
```

Backend validates state machine.

## GET `/restaurant/menu`

Query:

```text
categoryId
search
availability
```

## GET `/restaurant/menu/{id}`

## POST `/restaurant/menu`

Request example:

```json
{
  "name": "Zinger Burger",
  "categoryId": "uuid",
  "price": 650,
  "description": "...",
  "isAvailable": true,
  "aiDetails": {
    "aliases": ["zinger"],
    "ingredients": ["chicken fillet", "lettuce", "mayo"],
    "spiceLevel": "medium",
    "dietaryType": "halal",
    "servingSize": "1 person",
    "prepTimeMinutes": 15,
    "variants": [],
    "addOns": []
  }
}
```

## PATCH `/restaurant/menu/{id}`

## DELETE `/restaurant/menu/{id}`

## GET `/restaurant/menu/categories`

## POST `/restaurant/menu/categories`

## POST `/restaurant/menu/import`

CSV import; return validation result before commit when possible.

---

# 10. Salon API

## GET `/salon/bookings`
## GET `/salon/bookings/{id}`
## POST `/salon/bookings`
## PATCH `/salon/bookings/{id}/status`
## PATCH `/salon/bookings/{id}/reschedule`

Status transition is backend-enforced.

## GET `/salon/services`
## POST `/salon/services`
## PATCH `/salon/services/{id}`
## DELETE `/salon/services/{id}`
## GET `/salon/staff`

Later staff CRUD can be added.

---

# 11. Ecommerce API

## GET `/ecommerce/orders`
## GET `/ecommerce/orders/{id}`
## POST `/ecommerce/orders`
## PATCH `/ecommerce/orders/{id}/status`
## PATCH `/ecommerce/orders/{id}/payment`

## GET `/ecommerce/products`
## GET `/ecommerce/products/{id}`
## POST `/ecommerce/products`
## PATCH `/ecommerce/products/{id}`
## DELETE `/ecommerce/products/{id}`
## GET `/ecommerce/categories`
## POST `/ecommerce/products/import`

Backend snapshots canonical item prices when an order is created.

---

# 12. Clinic API

## GET `/clinic/appointments`
## GET `/clinic/appointments/{id}`
## POST `/clinic/appointments`
## PATCH `/clinic/appointments/{id}/status`
## PATCH `/clinic/appointments/{id}/reschedule`

## GET `/clinic/services`
## POST `/clinic/services`
## PATCH `/clinic/services/{id}`
## DELETE `/clinic/services/{id}`
## GET `/clinic/staff`

No medical records endpoints.

---

# 13. Inquiry API (Agency + Other)

## GET `/inquiries`

Query:

```text
status
search
service
```

Business vertical determines agency/other context.

## GET `/inquiries/{id}`

## POST `/inquiries`

## PATCH `/inquiries/{id}/status`

## PATCH `/inquiries/{id}/notes`

## GET `/services`
## POST `/services`
## PATCH `/services/{id}`
## DELETE `/services/{id}`

This generic `/services` route can serve Agency/Other. Salon/Clinic may retain vertical-prefixed routes to match current frontend behavior.

---

# 14. Knowledge API

## GET `/knowledge/faqs`
## POST `/knowledge/faqs`
## PATCH `/knowledge/faqs/{id}`
## DELETE `/knowledge/faqs/{id}`

## GET `/knowledge/files`

## POST `/knowledge/files`

Multipart upload.

Returns source status:

```json
{
  "data": {
    "id": "uuid",
    "filename": "policy.pdf",
    "status": "processing"
  }
}
```

## DELETE `/knowledge/files/{id}`

## POST `/knowledge/website-sync`

```json
{"url":"https://example.com"}
```

## GET `/knowledge/sources/{id}`

Returns indexing status.

## GET `/knowledge/business-info`
## PATCH `/knowledge/business-info`

## GET `/knowledge/instructions`
## PATCH `/knowledge/instructions`

---

# 15. Broadcast API

## GET `/broadcasts`
## POST `/broadcasts`
## GET `/broadcasts/{id}`

Initial request:

```json
{
  "name": "Weekend Offer",
  "messageText": "...",
  "targetAudience": "active_30d"
}
```

Broadcast send should be disabled/feature-flagged until Baileys operational risk is accepted and rate control is implemented.

---

# 16. Analytics API

## GET `/analytics/{vertical}`

Query:

```text
timeframe=today|7days|30days
```

Response shape should match existing frontend analytics components.

---

# 17. Internal WhatsApp Event API

## POST `/internal/v1/whatsapp/events`

Called only by the Baileys gateway.

Authentication:

- mTLS later, or
- HMAC signature / internal service token initially

Headers:

```text
X-OrderPilot-Service: whatsapp-gateway
X-OrderPilot-Timestamp: ...
X-OrderPilot-Signature: ...
```

Body:

```json
{
  "event_id": "evt_uuid",
  "event_type": "message.received",
  "session_id": "wa_sess_uuid",
  "occurred_at": "...",
  "payload": {
    "whatsapp_message_id": "ABC",
    "from_phone": "+923001234567",
    "remote_jid": "923001234567@s.whatsapp.net",
    "message_type": "text",
    "text": "hello"
  }
}
```

Backend stores `event_id` for idempotency.

---

# 18. Internal AI Chatbot Endpoint

This endpoint is not called by the browser.

`N8nChatbotEngine` calls an n8n webhook, not the reverse.

Suggested n8n endpoint:

```text
POST https://automation.orderpilot.pk/webhook/orderpilot-chat
```

Backend payload described in TRD.

n8n returns strict JSON.

---

# 19. Internal AI Tool Endpoints

All require short-lived tool token.

## POST `/internal/v1/ai/tools/catalog/search`

Request:

```json
{"query":"zinger","limit":5}
```

Backend chooses correct domain based on business vertical:

- restaurant → menu
- ecommerce → products
- salon/clinic/agency/other → services

Response:

```json
{
  "data": {
    "items": [
      {
        "id": "uuid",
        "type": "menu_item",
        "name": "Zinger Burger",
        "price": 650,
        "available": true,
        "description": "..."
      }
    ]
  }
}
```

## GET `/internal/v1/ai/tools/catalog/items/{id}`

Canonical detail.

## GET `/internal/v1/ai/tools/business/info`

Returns safe customer-facing business information only.

## POST `/internal/v1/ai/tools/knowledge/search`

```json
{
  "query": "Qasimabad delivery",
  "limit": 4
}
```

Response:

```json
{
  "data": {
    "results": [
      {
        "source_id": "uuid",
        "content": "Delivery is available in Qasimabad...",
        "similarity": 0.86
      }
    ]
  }
}
```

Business is derived from token.

---

# 20. Transactional AI Tools — Phase 2

## GET `/internal/v1/ai/tools/cart`

Returns backend cart state.

## POST `/internal/v1/ai/tools/cart/items`

```json
{
  "catalog_item_id": "uuid",
  "quantity": 2,
  "variant_id": null,
  "add_on_ids": []
}
```

Backend validates:

- item belongs to business
- available
- quantity
- variant
- add-ons
- price snapshot

## PATCH `/internal/v1/ai/tools/cart/items/{id}`

## DELETE `/internal/v1/ai/tools/cart/items/{id}`

## POST `/internal/v1/ai/tools/orders`

Requires idempotency key:

```text
Idempotency-Key: ai_action_uuid
```

Backend creates order from canonical cart, not LLM-provided totals.

## GET `/internal/v1/ai/tools/orders/{id}`

Only conversation/business-authorized order.

---

# 21. Booking/Appointment Tools

## POST `/internal/v1/ai/tools/bookings/availability`

```json
{
  "service_id": "uuid",
  "date": "2026-09-15",
  "staff_id": null
}
```

Backend returns actual available slots.

## POST `/internal/v1/ai/tools/bookings`

Backend validates slot atomically.

## POST `/internal/v1/ai/tools/appointments/availability`

## POST `/internal/v1/ai/tools/appointments`

Clinic scope only; no medical data.

---

# 22. Inquiry Tool

## POST `/internal/v1/ai/tools/inquiries`

```json
{
  "service_id": "uuid",
  "message_summary": "Needs website redesign",
  "customer_email": "optional@example.com"
}
```

Backend creates inquiry for current conversation/customer.

---

# 23. Realtime Event Payloads

## MessageCreated

```json
{
  "event": "message.created",
  "conversation_id": "uuid",
  "message": {
    "id": "uuid",
    "sender": "customer",
    "content": "hello",
    "created_at": "..."
  }
}
```

## WhatsAppConnectionUpdated

```json
{
  "event": "whatsapp.connection_updated",
  "connection": {
    "status": "qr_ready",
    "phone": null,
    "qr": "...",
    "qr_expires_at": "..."
  }
}
```

QR should only be published to authorized business members.

---

# 24. Idempotency

Required unique keys:

- gateway `event_id`
- inbound WhatsApp message ID
- outbound `client_message_id`
- AI action idempotency key
- optional AI run `request_id`

Write tools must use idempotency.

Example duplicate order create request:

```text
same Idempotency-Key
→ return original result
→ do not create second order
```

---

# 25. Pagination

Do not return entire histories/catalogs indefinitely.

Suggested:

```text
Customers: 50
Conversations: 30
Messages: 50 newest page
Orders: 50
Knowledge files: 25
Broadcasts: 25
```

Use cursor pagination for messages when possible.

---

# 26. Frontend Migration Map

Existing frontend modules should switch internals:

```text
workspaceApi      → /workspace
customersApi      → /customers
conversationsApi  → /conversations
ordersApi         → /restaurant/orders
catalogApi        → /restaurant/menu
salonApi          → /salon/*
ecommerceApi       → /ecommerce/*
clinicApi          → /clinic/*
agency/other       → /inquiries + /services
knowledgeApi       → /knowledge/*
broadcastsApi      → /broadcasts
analyticsApi       → /analytics/*
```

Do not make pages directly call `fetch()`; keep API modules/hooks.

---

# 27. Backend Agent Build Order

The coding agent should implement in this order:

1. Infrastructure and environment
2. Migrations from DB schema document
3. Models and relationships
4. Tenant middleware + policies
5. Authentication
6. Workspace
7. Customers
8. Catalog/services vertical APIs
9. WhatsApp connection model/API
10. Baileys gateway
11. Gateway callback ingestion
12. Conversations/messages
13. Manual send + realtime
14. Takeover/return to AI
15. Redis queue + conversation locking
16. ChatbotEngine abstraction
17. n8n integration
18. Read-only AI tool API
19. Knowledge sources
20. pgvector search
21. n8n knowledge ingestion
22. Restaurant transactional tools
23. Other vertical actions
24. Analytics/broadcasts
25. Hardening/tests/deployment

Do not implement all AI transactional tools before the live informational chatbot works end to end.
