# Design

## Context

See `proposal.md` for motivation. Currently, `ProcessConversationMessage` contains ~1,500+ lines covering:
1. Turn lease claiming, FIFO ordering validation, sequence gap deferral, and uncommitted turn recovery.
2. Conversation state, tenant AI entitlement, and WhatsApp gateway connection verification.
3. Interactive user intent interceptors (reset commands, address workflows, catalog ambiguities, order confirmation).
4. AI LLM execution, memory buffering, tool grounding, and message sending.

## Goals / Non-Goals

**Goals:**
- Extract coherent `ConversationTurnClaimManager` and `ConversationTurnPreflightValidator` services.
- Keep exact behavior, precedence, error handling, database locking, and log messages identical.
- Make unit and feature testing of turn claiming and preflight validation modular and independently testable.

**Non-Goals:**
- Modifying business logic, ordering rules, or conversational prompts.
- Changing Redis lock lease times or queue configurations.
- Altering database schemas or migrations.

## Decisions

### 1. Dedicated `ConversationTurnClaimManager`
- Encapsulates `claimInboundTurn`, `completeInboundTurnClaim`, `releaseInboundTurnClaim`, `deferTurn`, and `isStaleTurn`.
- Operates inside row-level `DB::transaction()` locks on the `Conversation` model.
- Maintains lease tokens, `inbound_turn_lease_until`, sequence advancing, and crashed-worker gap recovery.

### 2. Dedicated `ConversationTurnPreflightValidator`
- Encapsulates all pre-AI checks:
  1. `conversation->isBlocked()` and `conversation->blocked_at`
  2. `conversation->handling_mode !== 'ai'`
  3. `conversation->business->is_active`
  4. WhatsApp connection resolution, single-connection verification, and `connected` status check
  5. `conversation->business->isAiEnabled()` (fallback reply and system alert dispatch)
  6. Duplicate `AiRun` or answered outbound message check
- Returns `TurnPreflightResult`:
  - `PROCEED`: continue to interceptors and AI execution.
  - `SKIP`: stop processing cleanly without error.
  - `ALERT_FALLBACK`: sent fallback reply and system alert, stop processing.

### 3. Streamlined `ProcessConversationMessage`
- Retains Redis cache lock and job lifecycle hooks (`handle`, `failed`).
- Injects or resolves `ConversationTurnClaimManager` and `ConversationTurnPreflightValidator`.
- Reduces cognitive overhead and improves maintainability while preserving 100% test compatibility.

## Risks / Trade-offs

- **[Risk]** Extracted services introduce subtle behavior changes or missing dependency injections.
  -> **Mitigation**: Run complete feature test suites (`ConversationTurnOrderingTest`, `StalledTurnRecoveryTest`, `AiOrchestrationTest`, `BotCartFactualIntegrityP0Test`) to verify exact parity before and after extraction.
