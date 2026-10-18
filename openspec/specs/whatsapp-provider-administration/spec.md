# whatsapp-provider-administration Specification

## Purpose
Enforces granular lifecycle management for WhatsApp Meta Cloud connections by separating local merchant disconnect and pause/resume from destructive provider administration (webhook unsubscription, phone deregistration, and token revocation), protecting shared WABAs, system tokens, and client phone registrations.

## Requirements

### Requirement: Local-only merchant disconnect preserves credentials and makes zero provider API calls
The system MUST perform a local-only state transition when disconnecting a WhatsApp connection, setting status to `disconnected`, disabling AI dispatch and queued outbound message delivery, while preserving encrypted credentials (`meta_access_token`, `meta_phone_number_id`, `meta_waba_id`, `display_phone_number`) and executing zero external calls to Meta Graph API.

#### Scenario: Merchant disconnects Meta Cloud connection
- **WHEN** an authorized merchant or administrator requests connection disconnect via `DELETE /api/v1/whatsapp/connection`
- **THEN** the connection status transitions to `disconnected`, encrypted credentials and identifiers remain persisted in the database, and zero HTTP calls are made to Meta Graph API.

#### Scenario: Queued outbound send on disconnected connection
- **WHEN** an outbound message job (`SendWhatsAppMessage`) executes for a connection with status `disconnected`
- **THEN** the job marks the message failed with `whatsapp_disconnected` and aborts dispatch without attempting any gateway send.

### Requirement: Non-destructive connection pause and resume
The system MUST provide non-destructive `pause` and `resume` operations. Pausing sets status to `paused`, suppresses automated AI turn dispatch and outbound sends, while continuing inbound message ingestion and real-time broadcasting for operator inbox viewing. Resuming restores status to `connected` and re-enables AI processing.

#### Scenario: Incoming message arrives on paused connection
- **WHEN** an inbound customer message webhook is processed while the connection status is `paused`
- **THEN** the message is saved in the database, the conversation is updated, real-time inbox events are broadcast, but AI turn processing (`ProcessConversationMessage`) is not dispatched.

#### Scenario: Queued outbound send on paused connection
- **WHEN** an outbound message send is attempted while the connection status is `paused`
- **THEN** the dispatch fails closed without transmitting to the provider.

#### Scenario: Resume restores AI dispatch
- **WHEN** an authorized merchant invokes `POST /api/v1/whatsapp/resume` on a paused connection
- **THEN** the connection status returns to `connected` and subsequent customer turns dispatch AI processing.

### Requirement: Explicit administrative provider operations
Destructive provider operations (phone webhook unsubscription, phone deregistration, and access token revocation) MUST only be accessible via separate administrative endpoints requiring explicit confirmation, and MUST NEVER be executed implicitly during routine disconnect or QR generation.

#### Scenario: Authorized phone webhook unsubscription
- **WHEN** an authorized administrator requests phone webhook unsubscription via `POST /api/v1/superadmin/businesses/{id}/whatsapp/meta/unsubscribe-phone`
- **THEN** the system rejects the operation with HTTP 422 error (`META_UNSUBSCRIBE_UNSUPPORTED`), logs the warning, executes zero external HTTP calls, and never modifies WABA-level subscriptions.

#### Scenario: Confirmed phone deregistration
- **WHEN** an authorized administrator submits `POST /api/v1/superadmin/businesses/{id}/whatsapp/meta/deregister` with `confirm_deregister: true`
- **THEN** the system issues `POST /{phone_number_id}/deregister` to Meta Graph API and returns the provider outcome.

#### Scenario: Phone deregistration missing confirmation
- **WHEN** phone deregistration is requested without explicit `confirm_deregister: true`
- **THEN** the system rejects the request with HTTP 422 validation error and makes no external calls.

### Requirement: Shared WABA and system-user token protection
The system MUST protect shared WABA configurations by refusing automatic WABA-level unsubscription (`DELETE /{waba_id}/subscribed_apps`) and MUST protect shared platform credentials by refusing revocation of system-user tokens (`META_SYSTEM_USER_TOKEN`).

#### Scenario: Attempt to revoke platform system-user token
- **WHEN** an administrator requests token revocation for a connection that utilizes the platform system-user token
- **THEN** the system rejects the request with HTTP 422 error (`SYSTEM_TOKEN_PROTECTED`), logs the attempt, and executes zero calls to `DELETE /me/permissions`.

### Requirement: Truthful provider error reporting and credential preservation
The system MUST return truthful HTTP error statuses and diagnostic details when external provider API calls fail (4xx, 5xx, or network timeouts) and MUST NOT scrub local credentials on remote failure.

#### Scenario: Remote error on administrative operation
- **WHEN** an administrative call to Meta Graph API fails with HTTP 500 or timeout
- **THEN** the system reports the provider error truthfully, retains the local credentials for retry or audit, and logs the failure without exposing raw tokens.

### Requirement: Shared WABA routing and tenant isolation
The system MUST route inbound Meta Cloud webhooks by exact `meta_phone_number_id` and fail closed on ambiguous shared-WABA events. Inbound partner removal or app uninstallation events on shared WABAs MUST NOT clear credentials on unrelated connections.

#### Scenario: Inbound message routed across shared WABA
- **WHEN** two businesses share a single WABA and an inbound message arrives for a specific phone number
- **THEN** the webhook processor routes the message exclusively to the business owning that phone number.

#### Scenario: Ambiguous shared-WABA event without phone number
- **WHEN** a webhook event arrives containing a shared WABA ID but no phone number ID, and matches multiple active connections
- **THEN** the processor safely skips processing, logs a warning, and makes no state changes.

### Requirement: Multi-connection dispatch isolation and fail-closed resolution
When multiple WhatsApp connections exist for a business, message dispatch and background processing MUST bind to the explicit connection ID persisted on the message or conversation metadata. If connection identity is ambiguous, outbound dispatch and AI processing MUST fail closed.

#### Scenario: Disconnected or paused connection cannot be bypassed
- **WHEN** a business has both a paused connection and a connected connection, and a message originates from the paused connection
- **THEN** outbound delivery fails closed with `whatsapp_paused` rather than routing through the connected connection.

#### Scenario: Ambiguous multi-connection dispatch fails closed
- **WHEN** an outbound dispatch job runs for a business with multiple active connections but without an explicit target connection ID
- **THEN** the job fails closed with `ambiguous_connection_ownership` and does not transmit to any gateway.

### Requirement: Token revocation exclusive ownership and OAuth provenance verification
The system MUST verify that a Meta access token belongs exclusively to the target connection and exhibits valid OAuth user token provenance before issuing `DELETE /me/permissions`.

#### Scenario: Token shared across multiple connections rejected for revocation
- **WHEN** an administrator requests token revocation for a connection whose token is shared by other connections
- **THEN** the system rejects the request with HTTP 422 (`META_REVOKE_UNSUPPORTED`), logs a warning, and executes zero external calls.

#### Scenario: Non-OAuth token rejected for revocation
- **WHEN** token revocation is requested for a token that does not exhibit OAuth user token provenance
- **THEN** the system rejects the request with HTTP 422 (`META_REVOKE_UNSUPPORTED`) and executes zero external calls.
