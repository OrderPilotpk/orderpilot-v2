# whatsapp-outbound-idempotency Specification

## Purpose
Ensures outbound WhatsApp message dispatches execute with durable idempotency, preventing duplicate provider sends across worker retries, ambiguous network acknowledgments, and gateway restarts.

## Requirements

### Requirement: Pre-dispatch idempotency check prevents duplicate sends
The system MUST verify whether an outbound message has already been delivered, sent, or assigned a canonical provider message ID before initiating any transport transmission attempt.

#### Scenario: Dispatch skipped for already-sent message
- **GIVEN** an outbound message record has status `sent`, `delivered`, or `read`, or has an assigned provider message ID
- **WHEN** a dispatch worker executes for this message
- **THEN** the worker terminates successfully without invoking the gateway or provider transport

#### Scenario: Interleaved status webhook prevents duplicate send on retry
- **GIVEN** an initial transport attempt timed out but succeeded at the provider
- **AND** a provider status webhook has already reconciled the message record to `sent`
- **WHEN** a retry worker executes for the same logical message
- **THEN** transport dispatch is skipped and no additional message is sent

### Requirement: Database-backed outbound dispatch claim in Laravel
Laravel MUST record an atomic, durable database claim keyed by business, connection, and client message identity before calling the gateway adapter. Cache::lock SHALL NOT serve as the sole idempotency guarantee.

#### Scenario: Database claim blocks duplicate worker dispatch
- **GIVEN** an outbound message with client message identity
- **WHEN** a queue worker initiates dispatch
- **THEN** an atomic database claim is recorded in `sending` state with an active lease before the HTTP gateway request is issued

#### Scenario: Concurrent Laravel workers competing for same message identity
- **GIVEN** an outbound claim is actively in `sending` state within its lease
- **WHEN** a concurrent worker attempts to dispatch the same client message identity
- **THEN** the second worker cannot claim the send and terminates or releases without calling the gateway

#### Scenario: PostgreSQL 16 unique constraint race is isolated by nested savepoint
- **GIVEN** two parallel workers race to insert an outbound claim simultaneously in PostgreSQL
- **WHEN** worker B encounters a `UniqueConstraintViolationException`
- **THEN** an inner savepoint isolates the rollback, preserving the outer transaction so worker B can retrieve the existing claim and skip execution cleanly without a `25P02` aborted transaction error

### Requirement: Explicit attempt lifecycle and non-retry of ambiguous outcomes
The system MUST transition outbound attempts through explicit states (`pending`, `sending`, `sent`, `delivered`, `read`, `uncertain`, and `failed`) and MUST NOT automatically retransmit when an attempt outcome is ambiguous or lease expired. Monotonic status progression MUST NOT downgrade `sent`, `delivered`, `read`, or `uncertain` to `failed`.

#### Scenario: Provider timeout yields uncertain state rather than immediate resend
- **GIVEN** a transport attempt has been dispatched to the provider
- **WHEN** the connection times out or drops before receiving an acknowledgment
- **THEN** the attempt is transitioned to `uncertain` and the system does not automatically dispatch a second message

#### Scenario: GatewayEventProcessor ignores failed events for completed or uncertain messages
- **GIVEN** a message is in `sent`, `delivered`, `read`, or `uncertain` status
- **WHEN** a `message.failed` event arrives from a late socket disconnect
- **THEN** the processor ignores the failed transition and preserves the existing status

#### Scenario: Expired lease prohibits blind retransmission
- **GIVEN** an outbound dispatch claim's lease has expired without confirmation
- **WHEN** a subsequent dispatch cycle evaluates the claim
- **THEN** the system does not automatically retransmit without verified delivery proof

#### Scenario: Definitive provider rejection permits controlled failure
- **GIVEN** a provider rejects a message with a definitive, non-retryable error (such as an invalid recipient format)
- **WHEN** the response is received
- **THEN** the attempt is marked `failed` and the logical message is marked permanently failed without retrying

### Requirement: Baileys gateway serializes claims and recovers crash outcomes
The Baileys gateway MUST serialize concurrent claims synchronously, persist the claim on disk before socket dispatch, classify crash-window outcomes as `uncertain` on restart, and fail closed if the on-disk journal is corrupt without erasing disk data.

#### Scenario: Synchronous claim serialization blocks concurrent socket calls
- **GIVEN** a Baileys session receives two concurrent send requests for the same client message identity
- **WHEN** the requests arrive simultaneously
- **THEN** the gateway serializes the claims atomically so that `socket.sendMessage()` is invoked at most once

#### Scenario: Retry of completed Baileys attempt returns cached provider ID
- **GIVEN** a previous Baileys socket send succeeded and transitioned to `sent`, `delivered`, or `read` with provider message ID `BAE5...`
- **WHEN** a client submits a send request with the same client message identity
- **THEN** the gateway returns success with `BAE5...` without executing a socket send

#### Scenario: Gateway crash recovery handles interrupted sending attempts
- **GIVEN** the gateway process restarted while an attempt was in `sending` state
- **WHEN** the attempt journal is reloaded on startup
- **THEN** interrupted attempts with expired leases are classified as `uncertain` until reconciled with provider status events

#### Scenario: Corrupted journal fails closed safely without overwriting disk
- **GIVEN** a session's `outbound_ledger.json` on disk contains malformed JSON or read error
- **WHEN** the gateway attempts to load or claim for that session
- **THEN** the gateway fails closed with `corrupt_journal_unreadable` (HTTP 500) and refuses to overwrite or erase the on-disk file until repaired

### Requirement: Meta Cloud API ambiguous acknowledgments block blind retries
Because Meta Cloud API does not accept a client-provided idempotency key, the system MUST treat unacknowledged or timed-out Meta sends as ambiguous and require external delivery verification before any retry.

#### Scenario: Meta Graph API connection drop blocks immediate replay
- **GIVEN** an outbound message was submitted via Meta Cloud API
- **WHEN** the HTTP connection drops before a response is received
- **THEN** the system marks the attempt as `uncertain` and suppresses duplicate HTTP POST submissions until delivery status is verified

### Requirement: Human takeover suppresses pending and retried outbound sends
The system MUST re-verify conversation handling mode immediately prior to any transport attempt and suppress queued or retried automated messages if the conversation has been taken over by human staff or blocked.

#### Scenario: Staff takeover during retry backoff cancels send
- **GIVEN** an automated reply failed with a retryable network error and is awaiting queue retry
- **WHEN** staff takes over the conversation before the retry worker runs
- **THEN** the retry worker suppresses the send, marks the message failed with reason `suppressed_human_takeover`, and does not invoke the gateway
