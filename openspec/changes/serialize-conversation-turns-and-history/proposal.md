# Proposal

## Why

Conversation locks do not establish a durable turn order, and timestamp-based history can expose later messages to an earlier AI turn.

## What Changes

- Assign a persistent, conversation-local sequence to inbound messages.
- Process and query turns only in sequence order.
- Safely exclude future and operational messages from AI history.

## Capabilities

### New Capabilities

- `conversation-turn-ordering`: Durable FIFO processing and sequence-bounded AI history.

### Modified Capabilities

- None.

## Impact

- Conversations, messages, gateway ingestion, AI runtime, and queue tests.
