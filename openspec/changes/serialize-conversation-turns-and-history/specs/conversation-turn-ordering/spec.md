# Spec Delta

## Purpose

Ensures each conversation is processed in durable FIFO order and AI history never contains future customer turns.

## ADDED Requirements

### Requirement: Conversation turns have durable FIFO order
The system MUST assign each inbound customer message a monotonic conversation-local sequence and process it only after all prior sequences are complete.

#### Scenario: Concurrent workers
- **WHEN** workers receive distinct turns for one conversation out of order
- **THEN** side effects execute in sequence order exactly once

### Requirement: AI history excludes future turns
The system MUST include only messages preceding the current turn sequence in AI history.

#### Scenario: Rapid messages
- **WHEN** later customer messages already exist while an earlier turn runs
- **THEN** the earlier turn cannot observe later content
