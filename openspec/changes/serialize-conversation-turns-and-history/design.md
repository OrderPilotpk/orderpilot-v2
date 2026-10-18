# Design

## Context

Current ordering depends on locks and timestamps, neither of which defines a durable FIFO cursor.

## Goals / Non-Goals

**Goals:** persistent sequence assignment and sequence-bounded execution/history.

**Non-Goals:** rewriting cart or checkout behavior.

## Decisions

Use a conversation-scoped monotonically increasing inbound sequence assigned under a row lock. The worker processes only the next unprocessed sequence; retries preserve sequence and future turns defer. History uses strictly lower sequences.

## Risks / Trade-offs

- [Legacy messages lack sequence] → retain timestamp fallback only for legacy history and assign sequences to new inbound messages.
