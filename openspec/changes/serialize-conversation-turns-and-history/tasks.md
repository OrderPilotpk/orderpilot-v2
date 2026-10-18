# Tasks

## 1. Durable turn ordering

- [x] 1.1 Add backward-compatible inbound message sequencing and conversation cursor fields; verify migration and PostgreSQL concurrent assignment.
- [x] 1.2 Enforce next-sequence FIFO claim/retry behavior in `ProcessConversationMessage`; verify concurrent workers do not reorder or duplicate side effects.

## 2. History isolation

- [x] 2.1 Bound AI history and stale-turn checks by sequence; verify rapid messages cannot leak future context and legacy rows remain readable.

## 3. Verification

- [x] 3.1 Run Docker PostgreSQL/Redis FIFO regressions, focused feature tests, strict validation, and diff checks.
