# Tasks

## 1. ProcessConversationMessage Hardening

- [x] 1.1 Add `$tries = 3`, `$timeout = 180`, `TURN_LEASE_SECONDS = 300`, and `$deferCount` to `ProcessConversationMessage.php`.
- [x] 1.2 Implement stalled sequence detection and bounded deferral in `claimInboundTurn` and `deferTurn`, auditing skipped gaps into conversation metadata.
- [x] 1.3 Implement terminal `failed(?Throwable $exception)` lifecycle hook to release claims and advance the sequence cursor past permanently failed turns.

## 2. Queue Configuration Alignment

- [x] 2.1 Update `backend/config/queue.php` to set `retry_after = 240` default for database and redis queues.

## 3. Regression Testing and Verification

- [x] 3.1 Add regression tests in `backend/tests/Feature/ConversationTurnOrderingTest.php` verifying missing sequence gap advancement, terminal failure cursor progression, and timeout hierarchy.
- [x] 3.2 Run full test suite across conversation ordering and WhatsApp features to verify zero regressions.
