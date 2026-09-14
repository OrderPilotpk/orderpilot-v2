# MemPalace Symbolic Index - OrderPilot v2

This document provides a dense, token-efficient symbolic index of the OrderPilot v2 architecture. LLM agents should scan this layer to locate component boundaries, entity keys, and active invariants.

---

## 🦅 WINGS (System Entities)

```
§ W-01/BACKEND   @e orderpilot-laravel ~src=backend ~db=postgresql ~cache=redis ~port=8000
§ W-02/FRONTEND  @e react-inertia-vite ~src=frontend ~style=tailwind ~state=query-hooks
§ W-03/GATEWAY   @e baileys-whatsapp-gateway ~src=backend/services/baileys ~proto=ws ~stateless
§ W-04/CHATBOT   @e n8n-rag-orchestrator ~src=n8n ~tools=http-backend-api ~rag=pgvector
§ W-05/DATABASE  @e postgresql-pgvector ~schema=04_ORDERPILOT_DATABASE_SCHEMA.md
```

---

## 🚪 CLOSETS (Component Specs & Contracts)

### Closet: Backend API (`§ C-BACKEND-API`)
- **Location**: `03_ORDERPILOT_BACKEND_API_SCHEMA.md`
- **Responsibilities**: Authentication, Order Management, Menu Management, Store Configuration, AI Tool Endpoints.
- **Rule**: Backend MUST compute all order totals, taxes, delivery fees, and discounts. AI engine cannot override calculated prices.

### Closet: Database & Vector Search (`§ C-DB-RAG`)
- **Location**: `04_ORDERPILOT_DATABASE_SCHEMA.md`
- **Tables**: `stores`, `menus`, `categories`, `items`, `orders`, `order_items`, `conversations`, `messages`, `embeddings`.
- **Rule**: All vector embeddings and RAG lookups MUST be business-scoped (`store_id` filtered).

### Closet: WhatsApp Gateway (`§ C-WA-GATEWAY`)
- **Location**: `02_ORDERPILOT_TRD.md#baileys-gateway`
- **Protocol**: Receives raw WhatsApp webhooks -> forwards normalized payload to Laravel Backend -> listens for dispatch queue.
- **Rule**: Gateway stores NO state except session auth tokens. Re-connects automatically on disconnect.

### Closet: n8n AI Orchestration (`§ C-N8N-AI`)
- **Location**: `01_ORDERPILOT_PRD.md#ai-chatbot-rules`
- **Tool Protocol**: n8n calls backend HTTP endpoints (`/api/v1/ai/tools/*`) using bearer tokens.
- **Rule**: n8n cannot perform direct SQL queries or bypass backend authorization.

---

## 📍 DRAWERS & LOG POINTERS

- `§ D-DEBUG-LOG` → [MEMORY/DEBUG_LOG.md](file:///d:/Orderpilot-dashboard/orderpilot-new/MEMORY/DEBUG_LOG.md) *(Verbatim tracebacks & anti-patterns)*
- `§ D-DECISIONS` → [MEMORY/DECISIONS.md](file:///d:/Orderpilot-dashboard/orderpilot-new/MEMORY/DECISIONS.md) *(Temporal architectural record)*
- `§ D-SPECS` → [00_README.md](file:///d:/Orderpilot-dashboard/orderpilot-new/00_README.md), [01_ORDERPILOT_PRD.md](file:///d:/Orderpilot-dashboard/orderpilot-new/01_ORDERPILOT_PRD.md), [02_ORDERPILOT_TRD.md](file:///d:/Orderpilot-dashboard/orderpilot-new/02_ORDERPILOT_TRD.md)

