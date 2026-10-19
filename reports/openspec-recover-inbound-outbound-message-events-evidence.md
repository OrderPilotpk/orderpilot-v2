# P0-A transport recovery evidence

## Confirmed findings

- P0-01: Confirmed. `GatewayEventProcessor` previously ignored every existing event record, including `failed` records.
- P0-04/P0-05: Confirmed in the outbound path. A non-success gateway result was persisted as terminal `failed`, without throwing for the queue's bounded retry mechanism.

## Implemented

- Added additive recovery fields to `whatsapp_gateway_events`: attempts, lease, finalization time, and last error.
- Failed or expired processing events can be atomically reclaimed within three attempts; completed/exhausted events remain deduplicated.
- Inbound orchestration uses after-commit dispatch.
- Retryable gateway results keep the same outbound message/client identity queued and rethrow for existing queue retry handling.
- Gateway claim ownership is fenced with a per-claim token and checked under row lock before side effects, preventing a stale reclaimed worker from finalizing over a newer owner.
- Inbound dispatch uses an explicit database after-commit callback; rollback regression proves no job or message survives a rolled-back outer transaction.

## Actual test evidence

| Command | Result | Database assertions |
|---|---|---|
| `php artisan test --filter=GatewayEventIngestionTest` | PASS: 7 tests, 23 assertions | failed replay creates one message; processed/exhausted events create none |
| `php artisan test --filter=BotOrchestrationReliabilityPhase3Test` | PASS: 12 tests, 55 assertions | retryable send retains one queued outbound row; human takeover/disconnect tests remain green |
| `php artisan test --filter=MessageStatusHandlingTest` | PASS: 5 tests, 24 assertions | delivered/read progression and backward-state prevention remain green |
| `openspec validate recover-inbound-outbound-message-events --strict` | PASS | OpenSpec artifacts valid |
| `php vendor/bin/phpunit -c phpunit.pgsql.xml --filter=test_real_postgresql_row_lock_blocks_a_second_independent_connection_until_release` | PASS: 1 test, 4 assertions | Disposable PostgreSQL connection and independent row-lock behavior verified |
| `php vendor/bin/phpunit -c phpunit.p0.docker.xml --filter=GatewayEventRecoveryIntegrationTest` | PASS: 1 test, 7 assertions | Two independent PHP workers on isolated pgvector PostgreSQL create exactly one gateway-event row and one inbound message for the same event identity |

## Not yet verified

- Real Redis queue retry-to-success and stale-worker fencing remain unverified. The isolated `orderpilot_p0_test` pgvector/Redis Docker environment is now available; no development/production database was reset or modified.
- Successful after-commit dispatch requires a non-transaction-wrapped queue integration harness. `RefreshDatabase` intentionally holds an outer transaction and cannot truthfully execute that callback during the feature test.
- The non-transaction-wrapped harness was added against the isolated Docker environment but is blocked before enqueue: the current PHP runtime lacks `ext-redis`, and `predis/predis` is not installed. Redis itself responds `PONG`. This blocks real Redis queue execution for OpenSpec tasks 1.3 and 2.1; those tasks remain unchecked.
- Crash after AI completion before outbound persistence (P0-02) and FIFO/history isolation (P0-03).
