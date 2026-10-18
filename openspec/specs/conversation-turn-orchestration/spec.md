# conversation-turn-orchestration Specification

## Purpose
Decomposes and formalizes conversation turn orchestration into dedicated preflight validation and turn claiming domain services while preserving exact execution precedence and state invariants.

## Requirements

### Requirement: Turn preflight validates conversation and connection eligibility
The system SHALL evaluate conversation blocking, handling mode, tenant AI entitlement, and gateway connection status prior to executing AI engine logic. Any ineligible condition SHALL halt AI processing immediately without mutating conversation turns.

#### Scenario: Blocked conversation halts AI turn
- **WHEN** an inbound message is processed for a conversation that is marked blocked
- **THEN** AI processing is aborted with an informational log entry and no outgoing message is dispatched

#### Scenario: Non-AI handling mode halts AI turn
- **WHEN** an inbound message is processed for a conversation whose handling mode is not set to `ai`
- **THEN** AI execution is bypassed and the message remains recorded for staff review

#### Scenario: Inactive or unconfigured business triggers fallback
- **WHEN** an inbound message arrives for a business whose AI capability is unconfigured or disabled
- **THEN** the system sets conversation attention status, sends a deterministic apology reply, and dispatches an alert

### Requirement: Turn claim manager serializes FIFO message execution
The system SHALL claim inbound message turns sequentially using conversation cursor tracking and database transaction locks, deferring out-of-order sequence gaps and releasing expired leases from crashed workers.

#### Scenario: In-sequence turn claimed successfully
- **WHEN** an inbound message sequence matches the expected next turn sequence
- **THEN** the turn is claimed with an active lease and processing proceeds normally

#### Scenario: Out-of-order turn is deferred
- **WHEN** an inbound message sequence has a gap relative to the expected sequence
- **THEN** the turn claim returns a defer status and a deferred job record is scheduled without exhausting worker attempts

#### Scenario: Failed turn advances cursor and releases claim
- **WHEN** a claimed turn encounters an unrecoverable failure
- **THEN** the claim manager releases the lease lock and advances the conversation cursor to unblock subsequent turns
