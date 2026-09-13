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
