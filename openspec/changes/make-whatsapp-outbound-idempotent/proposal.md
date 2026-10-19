# Proposal

## Why

When Laravel queue workers or gateway adapters retry outbound WhatsApp sends after network timeouts, HTTP 5xx responses, lost acknowledgments, or gateway crashes, the system can dispatch duplicate messages to the customer's phone. While Laravel enforces logical database message uniqueness via `(business_id, client_message_id)`, neither Laravel before dispatch nor the Baileys/Meta gateway before provider transmission verifies whether an attempt is already in flight, succeeded, or yielded an ambiguous outcome.

Closing this gap ensures that customers never receive duplicate messages, order confirmations, or cart updates across worker retries, process restarts, or provider connection drops, while preserving backward compatibility with `recover-inbound-outbound-message-events`, `serialize-conversation-turns-and-history`, and F01.

## What Changes

- **Laravel Pre-Send Reconciliation & In-Flight Protection**: In `SendWhatsAppMessage`, inspect the authoritative `Message` record before calling any gateway adapter. If the message is already marked `sent`, `delivered`, or `read`, or if a canonical `whatsapp_message_id` is already present (e.g. reconciled by a concurrent webhook or previous worker), terminate the job cleanly as already sent without calling the transport.
- **Short-Lived Worker Serializer & Durable Attempt Record**: Distinguish short-lived concurrent worker serialization (via a bounded cache lock/lease) from permanent durable attempt tracking. A short-lived cache lock prevents parallel worker races, while durable attempt state prevents duplicate sends across expired leases or restarts.
- **Durable Outbound Attempt Identity**: Distinguish the single logical message (`client_message_id`) from individual physical transport attempts. Every dispatch attempt is uniquely identified by `(business_id, connection_id, client_message_id)`.
- **Pre-Dispatch Atomic Claim in Gateway**: Require an atomic durable claim on the attempt before invoking provider sockets (Baileys) or REST endpoints (Meta Cloud). A write executed only *after* socket dispatch leaves a crash window that invites duplicate sends.
- **Explicit Attempt Lifecycle States**: Define strict attempt states: `pending`, `sending`, `sent`, `uncertain`, and `failed`. Transitions must be monotonic: an `uncertain` outcome (such as a timeout where the provider may have delivered) must **never** automatically trigger a blind resend without positive proof that the message was not delivered.
- **Baileys Gateway Idempotency & Persistence**: For the Baileys Node gateway, implement an atomic pre-send journal/ledger keyed on `(sessionId, clientMessageId)`. Record `sending` with lease and payload hash *before* calling `socket.sendMessage()`. On restart or retry, existing records return the previously allocated or confirmed provider message ID without re-executing `socket.sendMessage()`.
- **Meta Cloud API Conservative Ambiguous ACK Policy**: Because Meta's Graph API messages endpoint does not accept a client-provided idempotency key or client message ID, classify Meta connection timeouts and ambiguous 5xx responses as `uncertain`. Block blind retries; await delivery status webhook reconciliation before declaring the attempt failed or permitting retry.
- **Safe Reconnection and Human Takeover Preservation**: Retain send-time human takeover suppression and flyer supersession checks introduced in `recover-inbound-outbound-message-events`.

## Capabilities

### New Capabilities
- `whatsapp-outbound-idempotency`: Durable outbound WhatsApp dispatch and attempt ledger preventing duplicate message transmission under ambiguous provider acknowledgments, network timeouts, worker retries, and gateway crashes.

### Modified Capabilities
<!-- None. Existing canonical specs do not yet cover outbound idempotency. -->

## Impact

- **Affected Backend Paths**:
  - `backend/app/Jobs/SendWhatsAppMessage.php`
  - `backend/app/Domain/WhatsApp/Services/BaileysWhatsAppGateway.php`
  - `backend/app/Domain/WhatsApp/Services/MetaCloudGateway.php`
  - `backend/app/Services/GatewayEventProcessor.php`
  - `backend/app/Models/Message.php`
- **Affected Gateway Paths**:
  - `backend/whatsapp-gateway/src/index.ts`
  - `backend/whatsapp-gateway/src/sessionManager.ts`
  - `backend/whatsapp-gateway/src/messageStatusTracker.ts`
  - `backend/whatsapp-gateway/src/outboundLedger.ts` (new durable attempt ledger)
- **Database / Schema**:
  - Additive migration for outbound attempt audit metadata on `messages` or a dedicated lightweight `whatsapp_outbound_attempts` table.
- **OpenSpec & Integration Compatibility**:
  - Integrates cleanly on top of `recover-inbound-outbound-message-events` (which introduced retryable error throwing and takeover guards).
  - Compatible with integration candidate branch `integration/whatsapp-f04-sequencing-f01` (commit `6e6dc711`).
