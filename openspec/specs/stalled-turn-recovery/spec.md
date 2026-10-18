# stalled-turn-recovery Specification

## Purpose
Enforces bounded gap deferral, dead-turn cursor advancement, terminal failure cleanup, and aligned worker timeouts for conversation turns.

## Requirements

### Requirement: Bounded Sequence Gap Deferral and Stalled Gap Skipping
The system SHALL limit out-of-order turn deferral attempts (`MAX_DEFER_COUNT = 5`). If an expected sequence does not exist in storage or remains unclaimable after the deferral limit, the system SHALL log a structured alert, audit the skipped sequence in conversation metadata, and advance `last_processed_inbound_sequence` so subsequent turns proceed without duplicate mutations.

#### Scenario: Sequence gap with missing message advances cursor
- **WHEN** an inbound turn with sequence $N+2$ is received while the conversation cursor is at $N$, and sequence $N+1$ does not exist in the database and exceeds bounded deferrals
- **THEN** the system logs an alert, advances `last_processed_inbound_sequence` to $N+1$, and claims and processes turn $N+2$.

#### Scenario: Bounded deferral prevents infinite retry loops
- **WHEN** an out-of-order turn is deferred
- **THEN** each deferral increments `$deferCount` up to `MAX_DEFER_COUNT`, after which stalled recovery activates rather than continuing indefinite redispatch.

### Requirement: Terminal Job Failure Unblocks Subsequent Turns
The system SHALL implement a terminal `failed()` lifecycle hook on `ProcessConversationMessage` that releases active turn claims and advances the conversation cursor past the permanently failed sequence.

#### Scenario: Failed message turn unblocks later messages
- **WHEN** processing for a message turn exhausts all attempts or fails fatally
- **THEN** the system releases the active claim token
- **AND** advances `last_processed_inbound_sequence` to the failed turn's sequence so subsequent queued turns can be processed.

### Requirement: Safe Lease and Timeout Hierarchy
The system SHALL configure queue and worker parameters such that worker execution timeout is strictly less than queue retry-after duration, which is strictly less than turn claim lease duration (`$timeout < retry_after < TURN_LEASE_SECONDS`).

#### Scenario: Long-running provider call does not trigger concurrent duplicate execution
- **WHEN** an AI turn executes near its maximum permitted duration
- **THEN** the queue does not redeliver the job to another worker before the active worker is cleanly timed out and terminated.
