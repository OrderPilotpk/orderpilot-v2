# Proposal: Fix WhatsApp Inbound Message Idempotency (F01)

## Why

OrderPilot's WhatsApp inbound message ingestion lacks a database-enforced uniqueness constraint on `(business_id, whatsapp_message_id)` in the `messages` table, and the initial deduplication query in `GatewayEventProcessor` executes outside customer and conversation row locks (a Time-of-Check to Time-of-Use window). 

Because transport gateways (e.g., Baileys) generate a distinct random `event_id` on every webhook dispatch, concurrent gateway events bearing the identical WhatsApp provider message ID can pass pre-lock checks simultaneously. They then serialize through customer and conversation row locks, increment `next_inbound_sequence` consecutively, persist duplicate message rows, and dispatch duplicate `ProcessConversationMessage` queue jobs. In conversational commerce, this causes duplicate item additions to customer carts, redundant order confirmation attempts, and repeated customer-facing AI responses.

Fixing this now closes critical audit defect **F01 (P0)**, establishing an authoritative message identity boundary before production ordering workloads are enabled.

## What Changes

- **In-Lock Deduplication Re-Check**: Add an authoritative idempotency check immediately after acquiring the customer row lock in `GatewayEventProcessor::handleInboundMessage()`, querying `Message::withTrashed()` to detect committed messages across active and soft-deleted states.
- **Database Unique Constraint**: Add a migration replacing the non-unique index `messages_biz_wa_msg_id_idx` with a compound unique constraint on `(business_id, whatsapp_message_id)` in the `messages` table, correctly scoped to tenant isolation while supporting nullable IDs for outbound backend messages, SMB coexistence echoes, and status callbacks.
- **Savepoint-Safe Postgres Error Handling**: Wrap both conversation sequence increment and `Message::create()` in a nested transaction savepoint (`DB::transaction()`) to catch `UniqueConstraintViolationException` and atomically roll back any sequence increment without aborting the outer event processing transaction, suppressing duplicates gracefully and returning an idempotent success response to the webhook.
- **Turn Sequence & Queue Suppression**: Ensure suppressed duplicate messages do not increment `next_inbound_sequence`, do not create message rows, do not dispatch `ProcessConversationMessage`, and do not mutate cart or order domain state.
- **Non-Destructive Pre-Flight Migration Audit**: Implement a pre-flight migration check that audits existing records for duplicate provider IDs without destructive truncation or suffix rewriting, ensuring safe deployment across environments.
- **Multi-Process Concurrency Testing**: Introduce a dedicated multi-process PostgreSQL integration test harness that reproduces concurrent gateway deliveries under real row locking and asserts exactly one persisted message and turn sequence.

## Capabilities

### New Capabilities
- `whatsapp-inbound-idempotency`: Authoritative tenant-scoped inbound message deduplication, concurrency-safe row-locked re-checking, PostgreSQL-safe savepoint recovery, and multi-process idempotency verification.

### Modified Capabilities
<!-- None. No existing spec requirements in openspec/specs/ are being altered. -->

## Impact

- **Backend Ingestion**: `GatewayEventProcessor` (`handleInboundMessage`) gains an in-lock check and savepoint-wrapped message creation.
- **Database Schema**: `messages` table index `messages_biz_wa_msg_id_idx` upgraded to unique constraint `messages_biz_wa_msg_id_unique`.
- **Queue & AI Pipeline**: `ProcessConversationMessage` remains serialized; duplicate jobs for the same provider message ID are eliminated at the source.
- **Transport Gateways**: Baileys and Meta Cloud webhook controllers receive clean 200 responses on duplicate deliveries without triggering retry loops.
- **Backward Compatibility**: Outbound messages with `whatsapp_message_id = null`, SMB coexistence echoes, and soft-deleted messages remain fully supported and protected.
