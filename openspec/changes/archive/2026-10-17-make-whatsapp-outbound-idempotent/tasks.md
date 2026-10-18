# Tasks

## 1. Test-First Failure Reproduction & Scenarios

- [x] 1.1 Write Laravel regression test simulating lost HTTP response / ambiguous timeout after successful gateway dispatch, verifying that subsequent job retry does not call `$gateway->sendMessage()` when the message is already reconciled; verify test fails on baseline.
- [x] 1.2 Write Laravel concurrency test with two parallel queue workers attempting to dispatch the same `client_message_id`, verifying that database claim and worker serialization prevent duplicate gateway invocations; verified on PostgreSQL 16 multi-process CLI harness (`PostgresOutboundIdempotencyConcurrencyTest.php` with `outbound_idempotency_worker.php`) and in `WhatsAppOutboundIdempotencyTest.php`.
- [x] 1.3 Write Baileys gateway test harness verifying that back-to-back and concurrent HTTP POST requests with identical `clientMessageId` call `socket.sendMessage()` exactly once and return the identical provider message ID, and verify completed statuses (`sent -> delivered -> read`) block replay; verified via `OutboundSendLedger` component tests in `test/outboundLedger.test.ts`.
- [x] 1.4 Write gateway fault-injection tests for process crashes before and after socket dispatch, and corrupt journal recovery failing closed without wiping on-disk files, verifying that on-disk journal recovery restores state and classifies expired in-flight attempts as `uncertain` without re-executing socket sends.
- [x] 1.5 Write adapter tests for Meta Cloud API ambiguous acknowledgments (HTTP 500/503/timeout), verifying transition to `uncertain` state and suppression of blind retransmission, verify `GatewayEventProcessor` handles `message.uncertain` and never downgrades `sent`, `delivered`, `read`, or `uncertain` to `failed`, and verify human takeover during retry suppresses send.

## 2. Laravel Database-Backed Claim & Dispatch Hardening

- [x] 2.1 Create additive migration `2026_10_18_000002_create_whatsapp_outbound_claims_table.php` and model `WhatsAppOutboundClaim` with compound unique constraint `(business_id, connection_id, client_message_id)`.
- [x] 2.2 Implement atomic database-backed claim in `SendWhatsAppMessage::handle()`: query claim with full compound identity `(business_id, connection_id, client_message_id)`, return immediately if already `sent`, prohibit resend if `uncertain` or expired lease, wrap `create()` in a nested `DB::transaction(...)` savepoint catching `UniqueConstraintViolationException` (rethrowing if no matching claim exists) to prevent PostgreSQL `25P02` transaction aborts on concurrent insert races, conditionally update claim and message on gateway outcomes using database locks/conditions to prevent stale overwrite during concurrent webhook reconciliation; verify via regression tests in `WhatsAppOutboundIdempotencyTest.php` and PostgreSQL concurrency test 1.2.
- [x] 2.3 Implement short-lived cache lock (`whatsapp:send_worker:{$bizId}:{$clientMsgId}`) in `SendWhatsAppMessage` as supplementary execution serializer using explicit acquisition `if (! $lock->get()) { return; }` and release in `finally`; verify via concurrency test 1.2.
- [x] 2.4 Update `BaileysWhatsAppGateway`, `MetaCloudGateway`, and `GatewayEventProcessor` to classify ambiguous outcomes as `uncertain`, dispatch `message.uncertain`, protect monotonic statuses against downgrade to `failed`, reconcile claims upon `message.sent` webhooks, and preserve human takeover suppression; verify via test 1.5.

## 3. Baileys Gateway Pre-Send Durable Journal

- [x] 3.1 Implement `OutboundSendLedger` in `backend/whatsapp-gateway/src/outboundLedger.ts` supporting in-process claim mutex and atomic disk persistence (`outbound_ledger.json`) in `sessions/{sessionId}/`, keyed on `(sessionId, clientMessageId)` with states `pending`, `sending`, `sent`, `delivered`, `read`, `uncertain`, and `failed`, enforce monotonic completion in `markSent()`, `markUncertain()`, and `markFailed()`, and fail closed via `corruptedSessions` tracking without wiping corrupt disk journals.
- [x] 3.2 Wire `OutboundSendLedger` into `sessionManager.ts` before `s.socket.sendMessage()`: synchronously serialize concurrent claims, write `sending` to disk before socket dispatch, return cached provider message ID if already `sent`, `delivered`, or `read`, and update to `sent` on socket success; verify via gateway test 1.3.
- [x] 3.3 Implement crash recovery in `sessionManager.ts` startup: reload `outbound_ledger.json`, transition interrupted `sending` records older than lease TTL to `uncertain`, and reconcile statuses from incoming socket events (`message.sent`, `messages.update`); verify via crash test 1.4.

## 4. Integration Verification & Compatibility

- [x] 4.1 Run full outbound idempotency test suite across Laravel (15/15 passed in `WhatsAppOutboundIdempotencyTest.php`, 5/5 stability runs in `PostgresOutboundIdempotencyConcurrencyTest.php`) and Node gateway (5/5 suites / 8 ledger tests passed), verifying cross-business and cross-connection isolation.
- [x] 4.2 Verify compatibility with F01 compound unique constraint on `(business_id, whatsapp_message_id)` and conversation turn sequencing on integration candidate `integration/whatsapp-f04-sequencing-f01` (commit `6e6dc711`).
- [x] 4.3 Run `openspec validate make-whatsapp-outbound-idempotent --strict` and `git diff --check`, ensuring all artifacts and specifications pass validation.

## Workflow follow-up

- Obtain code review approval for the proposed design and tasks before merging into the integration candidate.
- Validate staging failure-injection evidence against live Redis and PostgreSQL before production deployment.
