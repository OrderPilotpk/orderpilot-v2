# whatsapp-inbound-idempotency Specification

## Purpose

Enforces authoritative database uniqueness and concurrency-safe in-lock deduplication for inbound WhatsApp messages across Baileys and Meta Cloud transports.

## Requirements

### Requirement: Inbound Message Deduplication Guarantee
The system SHALL ensure that any incoming WhatsApp message with an already-persisted provider message ID for the same business is deduplicated, resulting in exactly one message record and exactly one inbound turn sequence.

#### Scenario: Sequential duplicate webhook delivery
- **WHEN** a webhook event is received with a provider message ID that already exists for that business
- **THEN** the system ignores the duplicate event and does not persist a second message record

#### Scenario: Concurrent duplicate webhook deliveries with distinct event IDs
- **WHEN** two concurrent webhook deliveries arrive with different event IDs but the identical provider message ID
- **THEN** exactly one message record is created in the database and exactly one turn sequence is assigned

### Requirement: In-Lock Idempotency and Soft-Delete Awareness
The system SHALL verify message non-existence immediately after acquiring the customer row lock, inspecting both active and soft-deleted message records.

#### Scenario: Concurrent delivery serialization via customer lock
- **WHEN** a concurrent gateway event acquires the customer lock after a competing event has committed the message
- **THEN** the in-lock check detects the committed message and halts processing before allocating a sequence

#### Scenario: Redelivery of previously soft-deleted message
- **WHEN** a gateway re-delivers a message whose historical database record was previously soft-deleted
- **THEN** the system detects the soft-deleted message record and suppresses duplicate ingestion

### Requirement: Database-Enforced Uniqueness and Tenant Scoping
The database SHALL enforce a compound unique constraint on business identity and WhatsApp provider message ID on the messages table while allowing nullable provider IDs for outbound messages.

#### Scenario: Duplicate provider message ID insert rejected
- **WHEN** an insertion attempt is made with an existing business ID and WhatsApp provider message ID combination
- **THEN** the database raises a unique constraint violation and rejects the insertion

#### Scenario: Multiple outbound messages with null provider message IDs allowed
- **WHEN** multiple outbound messages are created with null WhatsApp provider message IDs for the same business
- **THEN** the database allows all insertions without constraint violations

#### Scenario: Cross-tenant identical provider message IDs allowed
- **WHEN** two different businesses receive messages with the same provider message ID
- **THEN** the database persists both messages successfully under their respective business IDs

#### Scenario: Status receipt lookup operates on unique provider ID
- **WHEN** a delivery or read status callback is processed for a message
- **THEN** the system resolves exactly one unique message record using the business ID and provider message ID

#### Scenario: SMB coexistence outbound echo deduplication
- **WHEN** an outbound echo event from the merchant mobile app is received with an already-persisted provider message ID
- **THEN** the duplicate echo is suppressed without inserting a second message record or modifying unread counts

### Requirement: PostgreSQL-Safe Savepoint Handling
The system SHALL encapsulate sequence increment and message persistence within a transaction savepoint so that a database unique violation suppresses the duplicate cleanly without burning turn sequences or aborting the outer event transaction.

#### Scenario: Savepoint rollback on unique constraint violation
- **WHEN** a race condition triggers a database unique constraint violation during message persistence
- **THEN** only the nested savepoint rolls back, allowing the outer gateway event transaction to commit successfully

#### Scenario: Sequence rollback on duplicate key violation
- **WHEN** message persistence encounters a unique constraint violation inside the nested savepoint
- **THEN** any increment to `next_inbound_sequence` within the savepoint is rolled back, preventing sequence gaps

#### Scenario: Webhook acknowledgment on suppressed duplicate
- **WHEN** a duplicate message is suppressed via savepoint rollback
- **THEN** the system returns a successful acknowledgment response to the gateway webhook without raising a 500 error

### Requirement: Downstream Pipeline and State Protection
A suppressed duplicate message SHALL NOT increment the conversation inbound sequence, dispatch an asynchronous AI conversation turn job, or mutate cart or order state.

#### Scenario: Turn sequence and queue dispatch suppression
- **WHEN** an inbound message is suppressed as a duplicate
- **THEN** `next_inbound_sequence` remains unchanged and no `ProcessConversationMessage` job is queued

#### Scenario: Cart and order state protection
- **WHEN** a duplicate message arrives containing an ordering or cart action
- **THEN** the customer's cart items, quantities, and order records are not modified a second time
