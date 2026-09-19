# OrderPilot Backend Implementation Pack

This pack is intended to be handed directly to a coding agent.

## Files

1. **01_ORDERPILOT_PRD.md**  
   Product behavior, scope, users, verticals, WhatsApp/AI product rules, rollout, acceptance criteria.

2. **02_ORDERPILOT_TRD.md**  
   Technical architecture, service boundaries, queues, Baileys, Native AI/RAG, realtime, security, deployment, testing.

3. **03_ORDERPILOT_BACKEND_API_SCHEMA.md**  
   Public API, internal gateway API, AI tool contracts, frontend migration map.

4. **04_ORDERPILOT_DATABASE_SCHEMA.md**  
   PostgreSQL/pgvector schema, tables, columns, constraints, indexes, Redis keys, migration order.

## Architecture decision

```text
React frontend
      ↓
OrderPilot Laravel backend  ← SOURCE OF TRUTH
      ↓
PostgreSQL + Redis

WhatsApp:
Baileys gateway ← temporary/replaceable transport

AI:
NativeChatbotEngine (Gemini Function Calling, in-process tool execution)
      ↓
AiToolRegistry → native PHP domain services / DB / pgvector RAG

Knowledge:
NativeKnowledgeIndexer (atomic generational ingestion, knowledge queue)

Future:
MetaCloudGateway can replace Baileys
```

## Agent instruction

Do not redesign the existing frontend.

First inspect the current frontend API modules, types, vertical registry, query hooks, and `docs/backend-integration-contract.md`. Implement backend responses so the mock layer can be replaced with minimal frontend changes.

Do not start by implementing every future feature. Follow the implementation sequence in the TRD and get one real restaurant WhatsApp informational chatbot working end to end first.

### Non-negotiable

- NativeChatbotEngine does not own business state
- AI engine does not get raw DB credentials for chatbot tools
- Baileys contains no business/AI logic
- backend calculates prices/totals
- RAG searches are business-scoped
- same-conversation messages are serialized
- different conversations can run in parallel
- human takeover disables AI immediately
- all external integrations sit behind interfaces/adapters
