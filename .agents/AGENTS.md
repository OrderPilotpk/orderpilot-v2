# OrderPilot v2 - Agent Rules & MemPalace Anti-Loop Protocol

> [!IMPORTANT]
> This repository uses a **MemPalace-inspired Anti-Loop Memory System & Shared Brain**. All AI coding agents operating on this codebase MUST strictly follow the protocols defined below to prevent infinite repair loops, repetitive bug fixes, and architectural drift.

---

<!-- mempalace-shared-brain:start (canonical source: mempalace repo integrations/shared/coordination-protocol.md — edit there, re-render with `mempalace rules --agent win-antigravity`) -->

## 🧠 MemPalace Shared Brain & Antigravity Integration

You share a MemPalace hub with other agents. Your agent identity is **win-antigravity** — use it as `from_agent`/`created_by` in every MemPalace call.

### Memory (Recall + Writing):
- Before answering about past work, decisions, people, or projects, search the palace (`mempalace search` / `mempalace_search`). Quote results verbatim — never paraphrase stored content. If the palace has nothing, say so; don't guess.
- File durable outcomes (decisions, conclusions, learned facts) with `mempalace_add_drawer` or `MEMORY/DEBUG_LOG.md`. When a fact changes: invalidate the old fact, then add the new one. Don't file secrets or tokens.

<!-- mempalace-shared-brain:end -->

---

## 🛑 ANTI-LOOP PROTOCOL (MANDATORY)

### Rule 1: Pre-Flight Memory Check
Before attempting any non-trivial bug fix, refactoring, or architectural change:
1. Read `MEMORY/DEBUG_LOG.md` to check if a similar error or failed attempt was previously logged.
2. Read `MEMORY/INDEX.md` to verify system boundaries, entity tags, and non-negotiable rules.
3. Read `MEMORY/DECISIONS.md` to ensure proposed changes do not violate active temporal design decisions.

### Rule 2: Prohibition of Duplicate Fix Attempts
- NEVER re-apply a code patch, diff, or configuration change that was previously tried and marked as **[FAILED]** in `MEMORY/DEBUG_LOG.md`.
- If an edit fails, analyze the raw log/traceback to form a NEW, distinct hypothesis before editing any files.

### Rule 3: 2-Attempt Failure Threshold
- If **2 consecutive edit attempts** fail to resolve a bug or build error:
  1. **STOP IMMEDIATELY**. Do not try a 3rd blind edit.
  2. Perform a silent log extraction and inspect full, un-truncated error output.
  3. Log the verbatim error and the two failed attempts into `MEMORY/DEBUG_LOG.md`.
  4. Summarize the exact findings to the user and present a clear root-cause breakdown before proceeding.

### Rule 4: Post-Fix Memory Logging
Whenever a bug or edge-case is encountered and resolved:
- Log the incident in `MEMORY/DEBUG_LOG.md` following the verbatim drawer structure:
  - Timestamp & Component (`@w-backend`, `@w-frontend`, `@w-baileys`, `@w-n8n`, `@w-db`)
  - Verbatim error traceback / symptom description
  - Attempted fixes (marked **[FAILED]** or **[SUCCESS]**)
  - Root cause & anti-pattern to avoid in future work.

---

## 🏛️ NON-NEGOTIABLE ARCHITECTURAL INVARIANTS

As defined in `00_README.md` & `02_ORDERPILOT_TRD.md`:

1. **Laravel Backend is Source of Truth**: Backend handles business logic, total calculation, state, and database interactions.
2. **Native AI Orchestration**: Laravel NativeChatbotEngine (Gemini Function Calling + native in-memory tools) owns AI orchestration. External services do not own business state or receive database credentials.
3. **Baileys Gateway Isolation**: Baileys transport contains NO business logic and NO AI logic. It can be swapped for MetaCloudGateway without breaking backend code.
4. **Message Serialization**: Same-conversation WhatsApp messages MUST be serialized; different conversations can execute in parallel.
5. **Human Takeover**: Switching a conversation to human takeover IMMEDIATELY disables AI auto-replies for that conversation.

---

## 📁 MEMORY DIRECTORY POINTERS

- **Symbolic Index & Entities**: [MEMORY/INDEX.md](file:///d:/Orderpilot-dashboard/orderpilot-new/MEMORY/INDEX.md)
- **Verbatim Error & Failed Attempt Drawer**: [MEMORY/DEBUG_LOG.md](file:///d:/Orderpilot-dashboard/orderpilot-new/MEMORY/DEBUG_LOG.md)
- **Architectural Decision Record**: [MEMORY/DECISIONS.md](file:///d:/Orderpilot-dashboard/orderpilot-new/MEMORY/DECISIONS.md)
- **CLI Memory Helper**: `node MEMORY/mempalace_helper.js` or `python MEMORY/mempalace_helper.py`

---

## ✂️ PONYTAIL PROTOCOL (LAZY SENIOR DEVELOPER - MANDATORY)

> **Core Philosophy**: The best code is the code you never wrote. Write only what the task requires — minimal, clean, safe, and readable.

### The 7-Step Decision Ladder
Before writing any code or introducing a change, evaluate from top to bottom and **stop at the first holding rung**:

1. **YAGNI (Does this need to exist?):** If speculative or unnecessary, skip it completely.
2. **Codebase Reuse:** Is there an existing helper, util, type, or component in this codebase? Reuse it.
3. **Standard Library:** Can built-in stdlib functions solve it? Use them.
4. **Native Platform Feature:** Can browser `<input>`, native HTML5/CSS, or database constraints handle it?
5. **Installed Dependency:** Can an already-installed package handle it? Never add new dependencies when a few lines or installed libraries suffice.
6. **One Line:** Can it be solved cleanly in one line? Keep it to one line.
7. **Minimum Code That Works:** Only write custom code as the absolute last resort, keeping diffs as small as possible.

### Non-Negotiable Invariants
- **Root-Cause Fixes Only:** Fix bugs once at the single entry point/shared guard rather than patching multiple call sites.
- **No Over-Engineering:** No single-use interfaces, unused wrappers, or speculative boilerplate.
- **Security & Safety Non-Negotiable:** Input validation, error handling, database integrity, and security must NEVER be compromised.

---

## 🔒 CREDENTIAL & TOKEN SECURITY PROTOCOL (MANDATORY)

- **NEVER** run `git credential fill` or any credential extractor commands.
- **NEVER** print, echo, log, save, or paste GitHub OAuth/PAT tokens, API keys, or credentials into code, logs, or scratch files.
- **NEVER** use raw Authorization headers containing tokens in terminal commands or script files.
- **ALWAYS** use standard authenticated GitHub tooling or native git commands without exposing credential material.



