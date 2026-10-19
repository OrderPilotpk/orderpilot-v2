# Spec Delta

## Purpose

Ensure transactional WhatsApp replies are grounded in the tenant-scoped cart or order state that was successfully committed by the system.

## ADDED Requirements

### Requirement: Verified order acknowledgement
The system SHALL state that an order was created or received only when the initiating operation reports success and matching persisted evidence is verifiable for the same business and conversation. A repaired response alone SHALL NOT establish mutation success.

#### Scenario: Persisted order is acknowledged
- **WHEN** a customer gives valid final confirmation and order creation commits an order for that conversation
- **THEN** the reply SHALL use the persisted order's identifier, totals, payment state, and applicable payment instructions

#### Scenario: Order creation has no verifiable persistence result
- **WHEN** an order operation fails, returns an incomplete result, or cannot be matched to a persisted order in the same business and conversation
- **THEN** the reply SHALL not claim that the order was placed, received, or confirmed

### Requirement: Server-authoritative confirmation authorization
The system SHALL authorize an explicit confirmation exactly once through the existing server-side confirmation contract, using the persisted pending snapshot and the actual inbound customer message. It SHALL preserve snapshot, cart fingerprint, cart version, tenant, and message-scoped idempotency checks.

#### Scenario: Explicit approval is delegated
- **WHEN** an awaiting confirmation receives explicit customer approval
- **THEN** the deterministic conversation handler SHALL delegate the inbound message identity and context without pre-authorizing or reconstructing the pending snapshot

#### Scenario: Snapshot or message evidence is invalid
- **WHEN** the persisted pending snapshot, inbound message identity, cart fingerprint, cart version, or tenant scope cannot be validated
- **THEN** the system SHALL fail closed without placing or acknowledging an order

### Requirement: Final confirmation is consumed exactly once
The system SHALL retire an awaiting final-confirmation state after its authorized confirmation successfully creates an order, while retaining the existing idempotent order result for retries of the same initiating message.

#### Scenario: Successful confirmation is followed by another customer message
- **WHEN** an authorized confirmation creates an order and a later inbound message arrives
- **THEN** the later message SHALL not be interpreted as confirmation of the completed checkout

#### Scenario: Retried confirmation delivery
- **WHEN** processing of the same confirmation message is retried after order creation
- **THEN** the system SHALL not create a second order and SHALL not request a new confirmation for the completed checkout

### Requirement: Canonical cart mutation acknowledgement
The system SHALL acknowledge a cart addition, removal, quantity update, or add-on update only from a successful mutation result with canonical post-mutation cart totals. Deterministic validation SHALL receive the authoritative business ID, conversation ID, incoming customer text, and real mutation tool trace; repair alone SHALL NOT establish mutation success.

#### Scenario: Successful cart mutation
- **WHEN** a cart mutation commits successfully
- **THEN** the acknowledgement SHALL identify only the committed item changes and SHALL present the returned canonical cart total

#### Scenario: Failed or clarification-required cart mutation
- **WHEN** a cart mutation fails or requires clarification without committing the requested change
- **THEN** the reply SHALL not state that the requested item was added and SHALL not present an unverified cart total as the result of that request

#### Scenario: Cart read after mutation
- **WHEN** a customer requests the cart after a completed mutation
- **THEN** the response SHALL be derived from the current active cart for the same business and conversation
