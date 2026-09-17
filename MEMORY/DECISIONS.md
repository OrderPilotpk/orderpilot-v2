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
