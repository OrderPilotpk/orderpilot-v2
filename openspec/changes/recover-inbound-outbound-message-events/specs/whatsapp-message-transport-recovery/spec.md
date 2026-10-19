# Spec Delta

## Purpose

Ensures WhatsApp gateway events and persisted outbound messages recover safely from transient failures without duplicating customer-visible or transactional side effects.

## ADDED Requirements

### Requirement: Gateway events have an idempotent recovery lifecycle
The system MUST process each business-scoped gateway event at most once successfully, while permitting a failed or expired processing claim to be atomically retried within a bounded attempt policy.

#### Scenario: Retry of a failed inbound event
- **GIVEN** an inbound gateway event has a retryable failed outcome
- **WHEN** the gateway redelivers the same business-scoped event identity
- **THEN** the event is reclaimed and processed without creating a duplicate inbound message

#### Scenario: Duplicate of a completed event
- **GIVEN** a gateway event has completed successfully
- **WHEN** the gateway redelivers the same event identity
- **THEN** the delivery is ignored without repeating persisted side effects

#### Scenario: Expired processing lease
- **GIVEN** a gateway event remains processing beyond its recovery lease
- **WHEN** the same event is delivered again
- **THEN** one delivery may reclaim it and concurrent deliveries do not create duplicate effects

### Requirement: Gateway recovery state is auditable and bounded
The system MUST retain each gateway event's attempt count, processing lease, latest failure reason, and final processing time sufficiently to distinguish a retryable failure from a terminal outcome.

#### Scenario: Retry budget exhausted
- **GIVEN** an event has reached the configured retry limit after retryable failures
- **WHEN** the same event is delivered again
- **THEN** it remains terminal and the response does not start another processing attempt

### Requirement: Inbound orchestration observes committed messages
The system MUST dispatch AI orchestration for an inbound message only after the transaction that persists the message commits.

#### Scenario: Immediate worker execution
- **GIVEN** inbound message processing dispatches an orchestration job
- **WHEN** a queue worker executes the job immediately
- **THEN** the worker can read the committed inbound message and its conversation state

### Requirement: Outbound send failures preserve a recoverable logical message
The system MUST retain the original outbound message identity across retryable transport failures and retry it without creating a second logical outbound message.

#### Scenario: Transient send failure followed by success
- **GIVEN** a queued outbound message receives a retryable gateway failure
- **WHEN** a subsequent job attempt succeeds
- **THEN** the original message reaches sent state with the same client message identity

#### Scenario: Human takeover before retry
- **GIVEN** an AI outbound message is pending retry
- **WHEN** the conversation switches to human or blocked handling before the retry sends
- **THEN** the message is suppressed and no automated gateway send occurs
