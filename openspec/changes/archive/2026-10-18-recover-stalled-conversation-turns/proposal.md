# Proposal

## Why

Under FIFO conversation turn sequencing (Audit ID F10 / Roadmap Stage 1E), a permanently failed, lost, or dead-lettered message, or an missing sequence gap from an aborted transaction or dropped event, permanently deadlocks all subsequent customer turns. The conversation cursor `last_processed_inbound_sequence` never advances, and later messages are deferred indefinitely in an unbounded loop. Furthermore, default queue worker configurations (`retry_after = 90`) permit job redelivery while an active worker is still executing, risking race conditions and duplicate mutations.

Hardening conversation turn recovery with bounded deferrals, stalled turn detection, safe cursor advancement, terminal failure handling, and strict timeout hierarchy ensures conversation resilience and eliminates deadlock risks.

## What Changes

- Add bounded deferral tracking (`$deferCount`) to `ProcessConversationMessage` with a maximum threshold (`MAX_DEFER_COUNT = 5`).
- Detect missing sequence gaps and dead turns: when an expected turn cannot be resolved from storage or exceeds deferral thresholds, log a structured warning/alert, record the skipped turn in conversation metadata (`stalled_turns`), and safely advance the cursor without executing duplicate mutations.
- Implement terminal failure lifecycle (`failed(?Throwable $exception)`) in `ProcessConversationMessage`: when a message turn permanently fails or exhausts max tries, release its claim and advance `last_processed_inbound_sequence` past the failed turn.
- Align queue timeouts and leases: set `$tries = 3`, `$timeout = 180`, `TURN_LEASE_SECONDS = 300`, and queue `retry_after = 240` ensuring `$timeout < retry_after < TURN_LEASE_SECONDS`.

## Capabilities

### New Capabilities
- `stalled-turn-recovery`: Bounded turn gap deferral, dead-turn cursor advancement, and worker timeout alignment.

### Modified Capabilities
*(None)*

## Impact

- `backend/app/Jobs/ProcessConversationMessage.php`: Deferral bounding, stalled gap skipping, terminal `failed()` cleanup, and timeout configuration.
- `backend/config/queue.php`: Aligned `retry_after` defaults for database and redis connections.
- `backend/tests/Feature/ConversationTurnOrderingTest.php`: Regression tests verifying stalled gap recovery, failed turn unblocking, and bounded deferrals.
