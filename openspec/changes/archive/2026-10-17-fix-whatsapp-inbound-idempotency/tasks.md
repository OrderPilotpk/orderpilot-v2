# Tasks: Inbound WhatsApp Message Idempotency (F01)

## 1. Concurrency Reproduction Harness

- [x] 1.1 Create reproduction CLI worker script in `backend/tests/PostgresConcurrency/inbound_idempotency_worker.php` with database synchronization barriers, and verify syntax with `php -l`.
- [x] 1.2 Implement multi-process concurrency reproduction test in `backend/tests/PostgresConcurrency/PostgresInboundIdempotencyConcurrencyTest.php` targeting PostgreSQL 16 (`orderpilot_concurrency_test`), and verify that concurrent deliveries of distinct `event_id`s with identical `whatsapp_message_id` reproduce duplicate message insertions and sequence increments prior to the fix.

## 2. Database Schema & Migration

- [x] 2.1 Author migration `backend/database/migrations/2026_10_18_000001_add_unique_constraint_to_whatsapp_message_id_on_messages.php` with a non-destructive pre-flight duplicate audit query that reports duplicates without modifying provider IDs or appending suffixes.
- [x] 2.2 Add schema upgrade to replace non-unique index `messages_biz_wa_msg_id_idx` with compound unique constraint `messages_biz_wa_msg_id_unique` on `(business_id, whatsapp_message_id)`.
- [x] 2.3 Implement reversible rollback in the migration `down()` method, and verify bidirectional migration apply and rollback on both SQLite and PostgreSQL 16.

## 3. In-Lock Deduplication & Savepoint Handling

- [x] 3.1 Update `GatewayEventProcessor::handleInboundMessage()` to perform an in-lock idempotency check using `Message::withTrashed()` immediately following the customer row lock acquisition, and verify syntax with `php -l`.
- [x] 3.2 Wrap both conversation sequence increment and `Message::create()` inside a single `DB::transaction()` savepoint within `handleInboundMessage()`, catching `UniqueConstraintViolationException` and rolling back any sequence increment without aborting the outer event transaction.
- [x] 3.3 Verify that suppressed duplicates do not increment `next_inbound_sequence`, do not dispatch `ProcessConversationMessage` queue jobs, and return HTTP 200 `{ status: 'processed' }` to the webhook caller.

## 4. Verification & Regression Testing

- [x] 4.1 Execute multi-process PostgreSQL concurrency test `PostgresInboundIdempotencyConcurrencyTest.php` across 10 consecutive runs, verifying exactly one message row and one turn sequence under real parallel workers.
- [x] 4.2 Add sequential duplicate and soft-delete replay tests to `backend/tests/Feature/GatewayEventIngestionTest.php`, verifying that redelivered and soft-deleted messages are cleanly ignored.
- [x] 4.3 Add multi-tenant isolation, SMB coexistence echo deduplication, receipt lookup, and nullable outbound tests to `GatewayEventIngestionTest.php`, verifying that cross-tenant identical IDs, echoes, and null outbound IDs succeed without constraint violations.
- [x] 4.4 Run full regression across `GatewayEventIngestionTest` and `ConversationTurnOrderingTest`, verifying 100% passing tests and zero regressions against baseline.
