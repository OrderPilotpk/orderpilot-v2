# Spec Delta

## MODIFIED Requirements

### Requirement: Explicit attempt lifecycle and non-retry of ambiguous outcomes
The system MUST transition outbound attempts through explicit states (`pending`, `sending`, `sent`, `delivered`, `read`, `uncertain`, `failed`) without automatic resend on ambiguous outcomes or lease expiry. Authoritative provider delivery proofs recover `uncertain` or `failed` attempts. Monotonic progression prohibits downgrading `read` or `delivered`. Transitions from `sent` to `failed` require verified provider rejection.

#### Scenario: Provider timeout yields uncertain state rather than immediate resend
- **GIVEN** a transport attempt has been dispatched to the provider
- **WHEN** the connection times out or drops before receiving an acknowledgment
- **THEN** the attempt is transitioned to `uncertain` and the system does not automatically dispatch a second message

#### Scenario: GatewayEventProcessor ignores failed events for completed or uncertain messages
- **GIVEN** a message is in `sent`, `delivered`, `read`, or `uncertain` status
- **WHEN** a `message.failed` event arrives from a late socket disconnect
- **THEN** the processor ignores the failed transition and preserves the existing status

#### Scenario: Authoritative provider delivery proof recovers locally failed message
- **GIVEN** an outbound message was marked `failed` or `uncertain` after a local transport error or timeout
- **WHEN** a provider status callback delivers authoritative proof with status `sent`, `delivered`, or `read`
- **THEN** the message transitions to the verified provider status and records historical failure diagnostics in audit metadata

#### Scenario: Delivered callback does not downgrade an already read message
- **GIVEN** a message has already been reconciled to `read`
- **WHEN** a delayed or out-of-order `delivered` status event arrives
- **THEN** the message status remains `read` without regressing to `delivered`

#### Scenario: Expired lease prohibits blind retransmission
- **GIVEN** an outbound dispatch claim's lease has expired without confirmation
- **WHEN** a subsequent dispatch cycle evaluates the claim
- **THEN** the system does not automatically retransmit without verified delivery proof

#### Scenario: Definitive provider rejection permits controlled failure
- **GIVEN** a provider rejects a message with a definitive, non-retryable error (such as an invalid recipient format)
- **WHEN** the response is received
- **THEN** the attempt is marked `failed` and the logical message is marked permanently failed without retrying

#### Scenario: Local timeout cannot downgrade sent message to failed
- **GIVEN** a message is in `sent` status
- **WHEN** a status update arrives with status `failed` but contains only a local transport timeout error
- **THEN** the transition is ignored as an illegal downgrade and the message remains `sent`

## ADDED Requirements

### Requirement: Row-locked concurrency serialization for delivery status updates
The system MUST serialize delivery status event processing for any given message inside a database transaction with exclusive row locking, preventing racing concurrent callbacks from interleaving or applying backward status transitions.

#### Scenario: Racing delivered and read status updates serialize safely
- **GIVEN** a sent message receives `delivered` and `read` status callbacks concurrently from parallel webhooks
- **WHEN** both status callbacks execute concurrently
- **THEN** row locking serializes the updates so the message transitions to `read` and does not regress to `delivered`

#### Scenario: Duplicate status callback is idempotent
- **GIVEN** a message has already reached `delivered` status
- **WHEN** a duplicate `delivered` status event is ingested
- **THEN** the event is recognized as identical and acknowledged cleanly without altering message status or corrupting timestamps

### Requirement: Outbound claim reconciliation and connection isolation on delivery status updates
When processing delivery status updates for an outbound message, the system MUST verify connection ownership, reject conflicting message identifiers, reconcile any matching `WhatsAppOutboundClaim` scoped strictly to the verified connection, assign the provider message ID if missing, and release any active dispatch lease.

#### Scenario: Outbound claim transitions to delivered on status callback
- **GIVEN** a message and its associated outbound claim are in `sending` or `sent` status
- **WHEN** a verified `delivered` status callback is processed
- **THEN** the claim status is updated to `delivered` and active lease expiry is cleared

#### Scenario: Cross-connection status mutation is prohibited
- **GIVEN** an outbound claim exists under Connection A
- **WHEN** a status update arrives on Connection B referencing that message or claim
- **THEN** the update is ignored with `connection_mismatch` and neither the message nor claim are modified

#### Scenario: Conflicting identifiers are rejected
- **GIVEN** a status event supplies both `whatsapp_message_id` and `client_message_id`
- **WHEN** the two identifiers point to different messages or conflicting claims
- **THEN** the event is rejected with `conflicting_identifiers` without modifying either message

### Requirement: Delivery audit timestamps must reflect verified provider evidence without fabrication
The system MUST record verified delivery and read timestamps strictly from authoritative provider evidence and MUST NOT fabricate artificial `delivered_at` timestamps using `read_at`. When a message is already in `read` status and delayed `delivered` provider evidence arrives, `delivered_at` MUST be persisted into message metadata while retaining `read` status. When a provider returns an explicit failure payload, failure codes and error messages MUST be persisted in audit metadata.

#### Scenario: Provider delivered timestamp is recorded accurately without fabrication
- **GIVEN** a message receives a `read` status event followed later by a delayed `delivered` event with a provider timestamp
- **WHEN** the `read` event is processed
- **THEN** `read_at` is set, `delivered_at` remains null without fabrication, and when the delayed `delivered` event arrives, `delivered_at` is persisted while status remains `read`

#### Scenario: Provider error payload is captured on failed status
- **GIVEN** Meta Cloud API delivers a status update with status `failed` containing provider error details
- **WHEN** the status callback is processed
- **THEN** the provider error code and message are persisted in message metadata and the message status is updated to `failed`

### Requirement: Uncorrelated provider status receipts must remain safely unresolved
When a status callback referencing an unknown provider message ID arrives for a connection with uncertain outbound dispatches, the system MUST NOT heuristically associate the status receipt by recipient phone number or timestamp window, and MUST retain the uncertain status until deterministic correlation is established.

#### Scenario: Uncorrelated Meta wamid does not overwrite uncertain message
- **GIVEN** an outbound message was dispatched via Meta Cloud API and remains in `uncertain` status without a known provider message ID
- **WHEN** a Meta status callback arrives with an unrecognized `wamid`
- **THEN** the callback is not bound to the uncertain message, the uncertain message remains unchanged, and an observable warning is logged
