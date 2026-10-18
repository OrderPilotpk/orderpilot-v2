# Tasks

## 1. Observable persistence and health tracking

- [x] 1.1 Update `saveEventToOutbox()` in `webhook.ts` to return `{ persisted: boolean; error?: string }` and record health telemetry (`durabilityLossCount`, `lastWriteError`).
- [x] 1.2 Update `dispatch()` in `webhook.ts` to include `persisted: boolean` and optional `persistenceError` in the returned contract.
- [x] 1.3 Add `getOutboxHealth()` method to `WebhookDispatcher` exposing health status, pending count, and error telemetry.

## 2. Bounded payload serialization & stale file cleanup

- [x] 2.1 Implement `boundEventForOutbox()` helper in `webhook.ts` to cap large inline binary data (e.g. `audio.base64`, `image.base64`) to 256KB before saving to disk.
- [x] 2.2 Add automatic cleanup of stale `.tmp_*` files older than 5 minutes during `sweepOutbox()`.

## 3. Verification and regression testing

- [x] 3.1 Extend `backend/whatsapp-gateway/test/hardening.test.ts` with tests for:
  - Disk write failure observability (`persisted: false` and error tracking).
  - Bounded payload truncation for oversized Base64 media.
  - Stale `.tmp_*` file pruning.
  - Outbox health reporting.
- [x] 3.2 Run Node gateway test suite (`npm test` in `backend/whatsapp-gateway`), TypeScript compilation (`npm run build`), and verify zero regressions.
