# baileys-event-outbox Specification

## Purpose
Ensures Baileys WhatsApp Gateway webhook events are persisted with observable durability, bounded disk usage, automatic cleanup, and reliable replay semantics across network failures and process restarts.

## Requirements

### Requirement: Observable disk persistence and explicit durability signaling
The gateway outbox dispatcher MUST explicitly detect and signal filesystem write failures when saving events to disk, returning persistence status to callers and emitting an observable warning rather than silently swallowing errors.

#### Scenario: Disk write failure is observable
- **WHEN** the outbox dispatcher encounters a disk write error (e.g. disk full, permission denied) during event dispatch
- **THEN** the dispatch result reports `persisted: false` with the error reason, an outbox durability loss warning is logged, and outbox health is marked degraded.

#### Scenario: Successful disk persistence
- **WHEN** an event is successfully written to the durable outbox directory
- **THEN** the dispatch result reports `persisted: true` and the event file remains available for replay until 2xx acknowledgment.

### Requirement: Payload bounding against disk exhaustion
The outbox dispatcher MUST enforce a ceiling on persisted event payload sizes, truncating or stripping large inline binary media strings (Base64) exceeding 256KB while preserving message envelope identifiers and routing metadata.

#### Scenario: Oversized inline media truncated for outbox persistence
- **WHEN** an inbound message containing large inline audio or image base64 is queued for outbox persistence
- **THEN** the payload is saved with inline binary data bounded to 256KB and marked with a truncation indicator, while preserving all message IDs, phones, timestamps, and mime types.

### Requirement: Stale temporary file garbage collection
The outbox sweep worker MUST discover and delete abandoned temporary files (`.tmp_*`) older than a configurable threshold (e.g. 5 minutes) during routine sweep cycles, preventing filesystem leaks from interrupted writes.

#### Scenario: Abandoned temp file pruned during sweep
- **WHEN** an outbox sweep executes and finds `.tmp_*` files older than 5 minutes
- **THEN** the stale temp files are unlinked from the outbox directory without affecting valid event files.

### Requirement: Durable event replay and ID preservation
The outbox MUST preserve the original `event_id` and retry tracking metadata across retries, process restarts, and sweep executions, removing the event from disk only upon receiving an explicit 2xx HTTP response from the backend webhook receiver.

#### Scenario: Process restart retains pending events with unchanged event_id
- **WHEN** the gateway process restarts with unacknowledged events in the outbox
- **THEN** the events are loaded from disk, maintaining their original `event_id`, and redelivered during outbox sweep.
