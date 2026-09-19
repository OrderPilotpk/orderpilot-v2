# OrderPilot Database Schema

**Database:** PostgreSQL  
**Vector extension:** pgvector  
**Cache/queue:** Redis  
**Design:** Multi-tenant, business-scoped, backend-owned source of truth  
**Naming:** snake_case  
**Primary keys:** UUID recommended  
**Timestamps:** `timestamptz` in UTC  
**Money:** integer minor units preferred (`*_amount_minor`) to avoid floating-point errors

---

# 1. Core Design Rules

1. Every tenant-owned table contains `business_id` or is reachable only through a tenant-owned parent.
2. Foreign keys are enforced.
3. Important business identifiers have unique constraints.
4. WhatsApp message/event identifiers are idempotent.
5. AI state is stored in the backend database (ai_runs, ai_tool_calls, messages), never in an external orchestration service.
6. RAG chunks are business-scoped.
7. Baileys credentials are encrypted at rest.
8. Financial snapshots are stored on orders/order items.
9. Soft deletes only where product requirements justify them; do not add everywhere by default.
10. Index for actual access patterns, especially `business_id + status/date`.

---

# 2. Required Extensions

```sql
CREATE EXTENSION IF NOT EXISTS "pgcrypto";
CREATE EXTENSION IF NOT EXISTS "vector";
```

UUID generation may use framework UUIDs rather than DB defaults.

---

# 3. Identity and Tenancy

## 3.1 `users`

| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| name | varchar(150) | not null |
| email | citext/varchar | unique, not null |
| phone | varchar(32) | nullable |
| password | varchar | not null |
| avatar_url | text | nullable |
| email_verified_at | timestamptz | nullable |
| created_at | timestamptz | not null |
| updated_at | timestamptz | not null |

Indexes:

```text
unique(email)
```

## 3.2 `businesses`

| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| name | varchar(180) | not null |
| slug | varchar(180) | unique, not null |
| vertical | varchar(32) | not null |
| status | varchar(24) | default active |
| city | varchar(120) | nullable |
| area | varchar(120) | nullable |
| address | text | nullable |
| country | varchar(2) | default PK |
| phone | varchar(32) | nullable |
| currency | varchar(3) | default PKR |
| timezone | varchar(64) | default Asia/Karachi |
| ai_enabled | boolean | default true |
| prep_time_minutes | integer | nullable |
| delivery_fee_minor | bigint | default 0 |
| min_order_minor | bigint | default 0 |
| settings | jsonb | default {} |
| created_at | timestamptz | not null |
| updated_at | timestamptz | not null |

Allowed `vertical`:

```text
restaurant
salon
ecommerce
clinic
agency
other
```

Indexes:

```text
unique(slug)
(vertical, status)
```

## 3.3 `business_members`

| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| business_id | uuid | FK businesses cascade |
| user_id | uuid | FK users cascade |
| role | varchar(24) | not null |
| status | varchar(24) | default active |
| created_at | timestamptz | not null |
| updated_at | timestamptz | not null |

Roles:

```text
owner
manager
operator
```

Constraint:

```text
unique(business_id, user_id)
```

Indexes:

```text
(user_id, status)
(business_id, role)
```

---

# 4. Business Settings

## 4.1 `business_hours`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| day_of_week | smallint |
| is_closed | boolean |
| open_time | time nullable |
| close_time | time nullable |
| created_at | timestamptz |
| updated_at | timestamptz |

Constraint:

```text
unique(business_id, day_of_week)
```

## 4.2 `business_capabilities`

Optional if capabilities are computed exclusively by vertical/config.

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| capability | varchar(50) |
| enabled | boolean |
| source | varchar(20) |

Constraint:

```text
unique(business_id, capability)
```

For fastest MVP, capabilities can be computed from vertical in backend code. Add this table when plan/feature overrides are needed.

---

# 5. WhatsApp

## 5.1 `whatsapp_connections`

| Column | Type | Notes |
|---|---|---|
| id | uuid | PK |
| business_id | uuid | FK businesses |
| provider | varchar(32) | `baileys` initially |
| status | varchar(32) | connection state |
| phone | varchar(32) | nullable until connected |
| display_name | varchar(180) | nullable |
| session_external_id | varchar(191) | gateway session ID |
| last_qr_generated_at | timestamptz | nullable |
| connected_at | timestamptz | nullable |
| disconnected_at | timestamptz | nullable |
| last_seen_at | timestamptz | nullable |
| last_error_code | varchar(80) | nullable |
| last_error_message | text | nullable |
| created_at | timestamptz | |
| updated_at | timestamptz | |

Constraint:

```text
unique(business_id, provider)
unique(session_external_id)
```

Indexes:

```text
(status)
(phone)
```

## 5.2 `whatsapp_session_secrets`

Keep separate so normal app queries never fetch credentials.

| Column | Type |
|---|---|
| id | uuid PK |
| whatsapp_connection_id | uuid FK unique |
| encrypted_auth_state | bytea/text |
| encryption_version | smallint |
| updated_at | timestamptz |
| created_at | timestamptz |

Do not return this model through public serializers.

For an alternative gateway-owned secret store, this table can instead hold an opaque secret reference.

## 5.3 `whatsapp_gateway_events`

For idempotency/diagnostics.

| Column | Type |
|---|---|
| id | uuid PK |
| event_id | varchar(191) unique |
| whatsapp_connection_id | uuid FK |
| event_type | varchar(80) |
| occurred_at | timestamptz |
| processed_at | timestamptz nullable |
| payload | jsonb |
| error | text nullable |
| created_at | timestamptz |

Index:

```text
(whatsapp_connection_id, occurred_at desc)
(event_type, occurred_at desc)
```

Retention may be limited later.

---

# 6. Customers and Conversations

## 6.1 `customers`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| name | varchar(180) nullable |
| phone_e164 | varchar(32) not null |
| whatsapp_jid | varchar(191) nullable |
| email | varchar(255) nullable |
| area | varchar(120) nullable |
| address | text nullable |
| is_vip | boolean default false |
| notes | text nullable |
| last_activity_at | timestamptz nullable |
| created_at | timestamptz |
| updated_at | timestamptz |

Constraint:

```text
unique(business_id, phone_e164)
```

Indexes:

```text
(business_id, last_activity_at desc)
(business_id, is_vip)
```

## 6.2 `customer_tags`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| name | varchar(80) |
| created_at | timestamptz |

Constraint:

```text
unique(business_id, name)
```

## 6.3 `customer_tag_assignments`

| Column | Type |
|---|---|
| customer_id | uuid FK |
| customer_tag_id | uuid FK |

Composite PK/unique:

```text
(customer_id, customer_tag_id)
```

Backend verifies both belong to same business.

## 6.4 `conversations`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| customer_id | uuid FK |
| whatsapp_connection_id | uuid FK |
| channel | varchar(24) default whatsapp |
| handling_mode | varchar(16) default ai |
| status | varchar(24) default open |
| unread_count | integer default 0 |
| last_message_preview | text nullable |
| last_message_at | timestamptz nullable |
| ai_status | varchar(24) default idle |
| ai_last_error | text nullable |
| summary | text nullable |
| state | jsonb default {} |
| sequence_number | bigint default 0 |
| created_at | timestamptz |
| updated_at | timestamptz |

Enums/values:

```text
handling_mode: ai | human
status: open | archived
ai_status: idle | queued | processing | failed | needs_attention
```

Suggested constraint for initial product:

```text
unique(business_id, customer_id, channel)
```

If multiple parallel threads per customer become necessary later, replace with active-thread logic.

Indexes:

```text
(business_id, last_message_at desc)
(business_id, handling_mode, last_message_at desc)
(customer_id)
```

## 6.5 `messages`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| conversation_id | uuid FK |
| customer_id | uuid FK nullable |
| whatsapp_connection_id | uuid FK |
| whatsapp_message_id | varchar(191) nullable |
| client_message_id | uuid nullable |
| direction | varchar(16) |
| sender_type | varchar(16) |
| sender_user_id | uuid FK users nullable |
| message_type | varchar(32) default text |
| body | text nullable |
| media_url | text nullable |
| status | varchar(24) |
| error_code | varchar(80) nullable |
| error_message | text nullable |
| whatsapp_timestamp | timestamptz nullable |
| sent_at | timestamptz nullable |
| delivered_at | timestamptz nullable |
| read_at | timestamptz nullable |
| created_at | timestamptz |
| updated_at | timestamptz |

Values:

```text
direction: inbound | outbound
sender_type: customer | ai | operator | system
status: received | queued | sent | delivered | read | failed
message_type: text | image | document | audio | video | location | other
```

Constraints:

```text
unique(whatsapp_connection_id, whatsapp_message_id) WHERE whatsapp_message_id IS NOT NULL
unique(client_message_id) WHERE client_message_id IS NOT NULL
```

Indexes:

```text
(conversation_id, created_at desc)
(business_id, created_at desc)
(status)
```

---

# 7. Restaurant Catalog

## 7.1 `menu_categories`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| name | varchar(120) |
| sort_order | integer default 0 |
| is_active | boolean default true |
| created_at | timestamptz |
| updated_at | timestamptz |

Constraint:

```text
unique(business_id, name)
```

## 7.2 `menu_items`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| category_id | uuid FK nullable |
| name | varchar(180) |
| description | text |
| price_minor | bigint |
| image_url | text nullable |
| is_available | boolean default true |
| aliases | jsonb default [] |
| ingredients | jsonb default [] |
| spice_level | varchar(16) nullable |
| dietary_type | varchar(32) nullable |
| serving_size | varchar(80) nullable |
| prep_time_minutes | integer nullable |
| created_at | timestamptz |
| updated_at | timestamptz |

Indexes:

```text
(business_id, category_id)
(business_id, is_available)
(business_id, name)
```

Optional PostgreSQL trigram index later for fuzzy search.

## 7.3 `menu_item_variants`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| menu_item_id | uuid FK cascade |
| name | varchar(120) |
| price_adjustment_minor | bigint default 0 |
| is_available | boolean default true |
| sort_order | integer default 0 |
| created_at | timestamptz |
| updated_at | timestamptz |

## 7.4 `menu_item_add_ons`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| menu_item_id | uuid FK cascade |
| name | varchar(120) |
| price_minor | bigint default 0 |
| is_available | boolean default true |
| sort_order | integer default 0 |
| created_at | timestamptz |
| updated_at | timestamptz |

---

# 8. Restaurant Orders

## 8.1 `restaurant_orders`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| order_number | varchar(64) |
| customer_id | uuid FK |
| conversation_id | uuid FK nullable |
| status | varchar(24) |
| fulfillment_type | varchar(24) |
| delivery_address | text nullable |
| area | varchar(120) nullable |
| subtotal_minor | bigint |
| delivery_fee_minor | bigint |
| discount_minor | bigint |
| total_minor | bigint |
| payment_method | varchar(32) |
| payment_status | varchar(24) |
| source | varchar(24) |
| notes | text nullable |
| placed_at | timestamptz |
| completed_at | timestamptz nullable |
| created_at | timestamptz |
| updated_at | timestamptz |

Constraint:

```text
unique(business_id, order_number)
```

Indexes:

```text
(business_id, status, created_at desc)
(business_id, created_at desc)
(customer_id, created_at desc)
```

## 8.2 `restaurant_order_items`

| Column | Type |
|---|---|
| id | uuid PK |
| restaurant_order_id | uuid FK cascade |
| menu_item_id | uuid FK nullable |
| item_name_snapshot | varchar(180) |
| unit_price_minor | bigint |
| quantity | integer |
| variant_name_snapshot | varchar(120) nullable |
| variant_price_adjustment_minor | bigint default 0 |
| add_ons_snapshot | jsonb default [] |
| special_instructions | text nullable |
| line_total_minor | bigint |
| created_at | timestamptz |

Historical price/name is snapshotted.

---

# 9. Ecommerce Catalog

## 9.1 `product_categories`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| name | varchar(120) |
| is_active | boolean |
| sort_order | integer |
| created_at | timestamptz |
| updated_at | timestamptz |

Constraint:

```text
unique(business_id, name)
```

## 9.2 `products`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| category_id | uuid FK nullable |
| name | varchar(180) |
| description | text |
| price_minor | bigint |
| compare_at_price_minor | bigint nullable |
| sku | varchar(120) nullable |
| stock_quantity | integer nullable |
| image_url | text nullable |
| is_active | boolean default true |
| ai_details | jsonb default {} |
| created_at | timestamptz |
| updated_at | timestamptz |

Constraint:

```text
unique(business_id, sku) WHERE sku IS NOT NULL
```

Indexes:

```text
(business_id, category_id)
(business_id, is_active)
```

## 9.3 `product_variants`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| product_id | uuid FK cascade |
| name | varchar(120) |
| value | varchar(120) |
| price_adjustment_minor | bigint default 0 |
| sku | varchar(120) nullable |
| stock_quantity | integer nullable |
| is_available | boolean default true |
| created_at | timestamptz |
| updated_at | timestamptz |

---

# 10. Ecommerce Orders

## 10.1 `ecommerce_orders`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| order_number | varchar(64) |
| customer_id | uuid FK |
| conversation_id | uuid FK nullable |
| status | varchar(24) |
| payment_status | varchar(24) |
| payment_method | varchar(32) |
| fulfillment_type | varchar(24) |
| delivery_address | text nullable |
| area | varchar(120) nullable |
| city | varchar(120) nullable |
| subtotal_minor | bigint |
| delivery_fee_minor | bigint |
| discount_minor | bigint |
| total_minor | bigint |
| tracking_number | varchar(120) nullable |
| notes | text nullable |
| source | varchar(24) |
| created_at | timestamptz |
| updated_at | timestamptz |

Constraint:

```text
unique(business_id, order_number)
```

Indexes:

```text
(business_id, status, created_at desc)
(customer_id, created_at desc)
```

## 10.2 `ecommerce_order_items`

| Column | Type |
|---|---|
| id | uuid PK |
| ecommerce_order_id | uuid FK cascade |
| product_id | uuid FK nullable |
| product_name_snapshot | varchar(180) |
| sku_snapshot | varchar(120) nullable |
| variant_snapshot | varchar(255) nullable |
| unit_price_minor | bigint |
| quantity | integer |
| line_total_minor | bigint |
| image_url_snapshot | text nullable |
| created_at | timestamptz |

---

# 11. Shared Services and Staff

Salon, clinic, agency, and other can share a core service catalog.

## 11.1 `services`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| name | varchar(180) |
| category | varchar(120) nullable |
| description | text |
| price_minor | bigint nullable |
| starting_price_minor | bigint nullable |
| duration_minutes | integer nullable |
| turnaround_time | varchar(120) nullable |
| faq_notes | text nullable |
| is_active | boolean default true |
| created_at | timestamptz |
| updated_at | timestamptz |

Rules:

- salon/clinic generally use `price_minor + duration_minutes`
- agency/other may use `starting_price_minor + turnaround_time`

Index:

```text
(business_id, is_active)
(business_id, category)
```

## 11.2 `staff`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| name | varchar(180) |
| role | varchar(120) nullable |
| phone | varchar(32) nullable |
| rating | numeric(3,2) nullable |
| is_available | boolean default true |
| created_at | timestamptz |
| updated_at | timestamptz |

## 11.3 `service_staff`

| Column | Type |
|---|---|
| service_id | uuid FK |
| staff_id | uuid FK |

Unique:

```text
(service_id, staff_id)
```

---

# 12. Salon Bookings

## 12.1 `salon_bookings`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| booking_number | varchar(64) |
| customer_id | uuid FK |
| conversation_id | uuid FK nullable |
| service_id | uuid FK |
| staff_id | uuid FK nullable |
| date | date |
| start_time | time |
| duration_minutes | integer |
| price_minor | bigint |
| status | varchar(24) |
| notes | text nullable |
| source | varchar(24) |
| created_at | timestamptz |
| updated_at | timestamptz |

Constraint:

```text
unique(business_id, booking_number)
```

Indexes:

```text
(business_id, date, status)
(staff_id, date, start_time)
(customer_id, date desc)
```

Slot collision validation must occur in a transaction/lock when booking via AI.

---

# 13. Clinic Appointments

## 13.1 `clinic_appointments`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| appointment_number | varchar(64) |
| customer_id | uuid FK |
| conversation_id | uuid FK nullable |
| service_id | uuid FK |
| staff_id | uuid FK nullable |
| date | date |
| start_time | time |
| duration_minutes | integer |
| price_minor | bigint nullable |
| status | varchar(24) |
| notes | text nullable |
| source | varchar(24) |
| created_at | timestamptz |
| updated_at | timestamptz |

Constraint:

```text
unique(business_id, appointment_number)
```

Indexes:

```text
(business_id, date, status)
(staff_id, date, start_time)
(customer_id, date desc)
```

No medical record tables in MVP.

---

# 14. Agency / Other Inquiries

## 14.1 `inquiries`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| inquiry_number | varchar(64) |
| customer_id | uuid FK |
| conversation_id | uuid FK nullable |
| service_id | uuid FK nullable |
| customer_email_snapshot | varchar(255) nullable |
| message_summary | text |
| status | varchar(24) |
| source | varchar(24) |
| notes | text nullable |
| last_contact_at | timestamptz nullable |
| created_at | timestamptz |
| updated_at | timestamptz |

Constraint:

```text
unique(business_id, inquiry_number)
```

Indexes:

```text
(business_id, status, created_at desc)
(customer_id, created_at desc)
(service_id, status)
```

---

# 15. Cart — Phase 2

To support transactional restaurant/ecommerce AI.

## 15.1 `carts`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| conversation_id | uuid FK |
| customer_id | uuid FK |
| cart_type | varchar(24) |
| status | varchar(24) |
| subtotal_minor | bigint default 0 |
| discount_minor | bigint default 0 |
| delivery_fee_minor | bigint default 0 |
| total_minor | bigint default 0 |
| version | integer default 1 |
| expires_at | timestamptz nullable |
| created_at | timestamptz |
| updated_at | timestamptz |

Values:

```text
cart_type: restaurant | ecommerce
status: active | converted | abandoned
```

Recommended constraint:

```text
one active cart per conversation/cart_type
```

Can be enforced with partial unique index.

## 15.2 `cart_items`

Generic snapshot-style representation:

| Column | Type |
|---|---|
| id | uuid PK |
| cart_id | uuid FK cascade |
| catalog_type | varchar(24) |
| catalog_item_id | uuid |
| name_snapshot | varchar(180) |
| unit_price_minor | bigint |
| quantity | integer |
| variant_data | jsonb |
| add_ons_data | jsonb |
| special_instructions | text nullable |
| line_total_minor | bigint |
| created_at | timestamptz |
| updated_at | timestamptz |

Backend validates `catalog_item_id` against correct business/catalog before insert.

---

# 16. Knowledge and RAG

## 16.1 `knowledge_sources`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| source_type | varchar(32) |
| title | varchar(255) |
| raw_text | text nullable |
| source_url | text nullable |
| storage_path | text nullable |
| file_name | varchar(255) nullable |
| file_size_bytes | bigint nullable |
| mime_type | varchar(120) nullable |
| status | varchar(24) |
| indexing_version | integer default 1 |
| error_message | text nullable |
| last_indexed_at | timestamptz nullable |
| created_at | timestamptz |
| updated_at | timestamptz |

Source types:

```text
business_info
faq
instruction
file
website
```

Statuses:

```text
draft
processing
ready
failed
```

Indexes:

```text
(business_id, source_type, status)
```

## 16.2 `knowledge_faqs`

Optional normalized FAQ table if CRUD/UI needs structured FAQs.

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| knowledge_source_id | uuid FK nullable |
| category | varchar(120) nullable |
| question | text |
| answer | text |
| is_active | boolean |
| ai_usage_count | bigint default 0 |
| created_at | timestamptz |
| updated_at | timestamptz |

FAQ save/update should trigger source reindex.

## 16.3 `knowledge_chunks`

Example assumes a 768-dimension embedding configuration.

```sql
embedding vector(768)
```

If the selected model uses another dimension, change this before migration/index creation.

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| knowledge_source_id | uuid FK cascade |
| chunk_index | integer |
| content | text |
| content_hash | varchar(64) |
| metadata | jsonb default {} |
| embedding | vector(768) |
| created_at | timestamptz |

Constraint:

```text
unique(knowledge_source_id, chunk_index)
```

Indexes:

```text
(business_id, knowledge_source_id)
```

Vector index example after sufficient data:

```sql
CREATE INDEX knowledge_chunks_embedding_hnsw
ON knowledge_chunks
USING hnsw (embedding vector_cosine_ops);
```

Tenant filtering must still be applied in queries.

For small pilot data, exact vector search may be adequate before adding HNSW.

---

# 17. AI Observability

## 17.1 `ai_runs`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| conversation_id | uuid FK |
| message_id | uuid FK |
| engine | varchar(32) |
| status | varchar(24) |
| intent | varchar(80) nullable |
| language | varchar(32) nullable |
| input_tokens | integer nullable |
| output_tokens | integer nullable |
| estimated_cost_minor | bigint nullable |
| latency_ms | integer nullable |
| response_text | text nullable |
| handoff_required | boolean default false |
| error_code | varchar(80) nullable |
| error_message | text nullable |
| started_at | timestamptz nullable |
| completed_at | timestamptz nullable |
| created_at | timestamptz |

Engine:

```text
native
```

Status:

```text
queued
running
completed
failed
cancelled
```

Indexes:

```text
(business_id, created_at desc)
(conversation_id, created_at desc)
(status, created_at)
```

## 17.2 `ai_tool_calls`

| Column | Type |
|---|---|
| id | uuid PK |
| ai_run_id | uuid FK cascade |
| business_id | uuid FK |
| conversation_id | uuid FK |
| tool_name | varchar(100) |
| request_payload | jsonb |
| response_payload | jsonb nullable |
| status | varchar(24) |
| latency_ms | integer nullable |
| error_message | text nullable |
| created_at | timestamptz |

Sensitive values must be redacted before persistence.

Indexes:

```text
(ai_run_id, created_at)
(business_id, tool_name, created_at desc)
```

---

# 18. Broadcasts

## 18.1 `broadcast_campaigns`

| Column | Type |
|---|---|
| id | uuid PK |
| business_id | uuid FK |
| name | varchar(180) |
| message_text | text |
| target_audience | varchar(32) |
| status | varchar(24) |
| recipient_count | integer default 0 |
| delivered_count | integer default 0 |
| read_count | integer default 0 |
| sent_at | timestamptz nullable |
| created_by | uuid FK users |
| created_at | timestamptz |
| updated_at | timestamptz |

Status:

```text
draft
scheduled
sending
completed
failed
cancelled
```

Sending implementation should be feature-flagged initially.

## 18.2 `broadcast_recipients`

Add when actual sending is implemented.

| Column | Type |
|---|---|
| id | uuid PK |
| broadcast_campaign_id | uuid FK |
| customer_id | uuid FK |
| message_id | uuid FK nullable |
| status | varchar(24) |
| error_message | text nullable |
| created_at | timestamptz |
| updated_at | timestamptz |

Constraint:

```text
unique(broadcast_campaign_id, customer_id)
```

---

# 19. Platform/Admin Foundation

Can be created later but reserve concepts.

## 19.1 `plans`

- id
- name
- price_minor
- currency
- is_active
- limits jsonb
- created_at
- updated_at

## 19.2 `feature_flags`

- id
- key unique
- name
- global_enabled
- created_at
- updated_at

## 19.3 `business_feature_overrides`

- id
- business_id
- feature_flag_id
- enabled nullable
- config jsonb
- unique(business_id, feature_flag_id)

## 19.4 `audit_logs`

| Column | Type |
|---|---|
| id | uuid PK |
| actor_user_id | uuid nullable |
| business_id | uuid nullable |
| action | varchar(120) |
| target_type | varchar(120) nullable |
| target_id | uuid nullable |
| before | jsonb nullable |
| after | jsonb nullable |
| ip_address | inet nullable |
| user_agent | text nullable |
| created_at | timestamptz |

---

# 20. Idempotency

## 20.1 `idempotency_keys`

Useful for write tools and public POST retries.

| Column | Type |
|---|---|
| id | uuid PK |
| scope | varchar(80) |
| key | varchar(191) |
| business_id | uuid nullable |
| request_hash | varchar(64) |
| response_status | integer nullable |
| response_body | jsonb nullable |
| expires_at | timestamptz |
| created_at | timestamptz |

Constraint:

```text
unique(scope, key)
```

---

# 21. Suggested Foreign-Key Deletion Rules

- Business deletion: do not immediately cascade in production; use account closure/archive workflow.
- Pilot/dev may cascade in test databases.
- Menu category deletion: set item category null or prevent if items exist.
- Menu/product/service deletion after historical order usage: prefer soft delete/archive rather than breaking snapshots.
- Knowledge source deletion: cascade chunks.
- Conversation deletion: generally archive, not delete.
- Customer deletion: privacy workflow must account for dependent operations.

---

# 22. Redis Key Design

Examples:

```text
lock:conversation:{conversation_id}
lock:booking:{business_id}:{staff_id}:{date}
rate:ai:{business_id}
rate:send:{whatsapp_connection_id}
cache:business:{business_id}
```

Queues:

```text
whatsapp
ai
knowledge
broadcast
default
```

Redis is not the source of truth.

---

# 23. Migration Order

Implement migrations in dependency order:

1. extensions
2. users
3. businesses
4. business_members
5. business_hours
6. whatsapp_connections
7. whatsapp_session_secrets
8. whatsapp_gateway_events
9. customers
10. customer_tags
11. customer_tag_assignments
12. conversations
13. messages
14. menu_categories
15. menu_items
16. menu_item_variants
17. menu_item_add_ons
18. restaurant_orders
19. restaurant_order_items
20. product_categories
21. products
22. product_variants
23. ecommerce_orders
24. ecommerce_order_items
25. services
26. staff
27. service_staff
28. salon_bookings
29. clinic_appointments
30. inquiries
31. carts
32. cart_items
33. knowledge_sources
34. knowledge_faqs
35. knowledge_chunks
36. ai_runs
37. ai_tool_calls
38. broadcast_campaigns
39. broadcast_recipients
40. idempotency_keys
41. plans/features/audit tables later

The agent should not create every future table in the first sprint if it slows down the live WhatsApp milestone. Core tables through conversations/messages/catalog/knowledge/AI are the priority.

---

# 24. Initial Minimal Migration Set

For the fastest working WhatsApp AI pilot, implement first:

```text
users
businesses
business_members
whatsapp_connections
whatsapp_session_secrets
whatsapp_gateway_events
customers
conversations
messages
menu_categories
menu_items
menu_item_variants
menu_item_add_ons
knowledge_sources
knowledge_faqs
knowledge_chunks
ai_runs
ai_tool_calls
```

Then integrate the frontend Inbox + Menu + Knowledge.

Only after this works end to end, add transactional order/cart and remaining vertical operation tables.

---

# 25. Critical Database Tests

The implementation agent must test:

- User cannot query another business's data through API
- `whatsapp_message_id` duplicate does not create second message
- One customer phone may exist in different businesses independently
- Conversation history is isolated by business/customer
- Vector search always scopes by business
- Menu item from Business B cannot be used in Business A cart
- Order totals remain unchanged if menu price changes later
- Rapid writes to one cart are serialized/version-checked
- Booking/appointment slot creation prevents collision
- AI tool token business scope cannot be overridden
