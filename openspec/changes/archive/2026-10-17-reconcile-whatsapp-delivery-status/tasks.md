# Tasks

## 1. Test Scaffolding and Baseline Reproduction

- [x] 1.1 Add test cases in `WhatsAppOutboundIdempotencyTest.php` verifying that authoritative `delivered` and `read` callbacks recover locally failed messages and that `read` does not regress to `delivered`
- [x] 1.2 Add test cases in `WhatsAppOutboundIdempotencyTest.php` verifying outbound claim reconciliation, provider timestamps, and error payload capture
- [x] 1.3 Add test cases in `WhatsAppOutboundIdempotencyTest.php` verifying that uncorrelated Meta Cloud status callbacks with unknown `wamid` remain safely unresolved
- [x] 1.4 Add unit tests in `backend/whatsapp-gateway/test/messageStatusTracker.test.ts` verifying forward recovery from `failed` to `delivered` and `read`

## 2. Backend Delivery Status Reconciliation Implementation

- [x] 2.1 Update status precedence in `GatewayEventProcessor.php` allowing `sent`, `delivered`, and `read` to recover `failed` and `uncertain`, while preventing `read` from downgrading
- [x] 2.2 Wrap `GatewayEventProcessor::handleMessageStatusUpdate` in `DB::transaction()` with `Message::lockForUpdate()` to serialize concurrent status callbacks
- [x] 2.3 Synchronize `WhatsAppOutboundClaim` status and release dispatch lease during message status updates in `GatewayEventProcessor`
- [x] 2.4 Update `MetaWebhookController.php` to extract provider error payloads and timestamps for delivery status events
- [x] 2.5 Enforce that uncorrelated Meta Cloud status callbacks with unknown provider IDs remain unresolved and log observable diagnostics
- [x] 2.6 Handle metadata-only late delivery timestamps inside row-locked transaction without timestamp fabrication or read status downgrade
- [x] 2.7 Enforce verified connection ownership on status updates and reject conflicting client/provider identifiers
- [x] 2.8 Restrict sent -> failed transitions strictly to authoritative provider-origin rejection evidence with error payloads

## 3. Gateway Status Tracker Forward Recovery Implementation

- [x] 3.1 Update `backend/whatsapp-gateway/src/messageStatusTracker.ts` to recognize `failed -> delivered` and `failed -> read` as valid forward transitions
- [x] 3.2 Verify and build gateway package via `npm test` and `npm run build`

## 4. Concurrency and Integration Verification

- [x] 4.1 Implement PostgreSQL 16 multi-process concurrency test for racing `delivered` and `read` status updates and verify with parallel workers
- [x] 4.2 Run full regression test suites (`WhatsAppOutboundIdempotencyTest`, `PostgresOutboundIdempotencyConcurrencyTest`, `GatewayEventIngestionTest`, `ConversationTurnOrderingTest`, `MetaCloudGatewayTest`)
- [x] 4.3 Validate OpenSpec change strictly with `openspec validate reconcile-whatsapp-delivery-status --strict`
