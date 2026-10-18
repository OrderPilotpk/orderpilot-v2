# Proposal

## Why

Technical audit finding F06 revealed that `backend/whatsapp-gateway/src/webhook.ts` catches and swallows disk-write errors in `saveEventToOutbox()`. If a disk error (such as ENOSPC, EACCES, or filesystem read-only) occurs and the subsequent HTTP delivery to Laravel also fails, the event is lost forever with zero durability or replayability. Furthermore, storing unbounded raw binary media (Base64 audio/images) in event JSON files risks exhausting disk quotas, and abandoned `.tmp_*` files from failed atomic writes can leak disk storage over time.

Hardening the event outbox ensures disk failures are observable and produce an explicit failure mode, outbox payloads are bounded against disk exhaustion, stale temporary files are cleaned up, and gateway event durability is reliably verifiable.

## What Changes

- **Observable Disk Persistence**: Make disk persistence errors observable. `saveEventToOutbox()` surfaces errors and `dispatch()` returns `{ success, eventId, persisted, error }` so callers know whether durability was achieved.
- **Durability Loss Alarm & Health State**: Explicitly log critical alerts and track outbox health state (`getOutboxHealth()`) when persistence fails, allowing operational monitoring to detect degraded disk storage.
- **Bounded Event Payloads**: Bound retained outbox payload sizes by stripping or truncating large inline binary media (e.g. `audio_base64`, large image base64) to a safe ceiling (256KB) while preserving envelope metadata (`mimetype`, `url`, `file_path`, message IDs, timestamps) with `[truncated_for_outbox_durability]`.
- **Atomic File Cleanup**: Automatically clean up stale `.tmp_*` files during outbox sweep to prevent disk leaks after interrupted process writes.
- **Durable Replay Verification**: Maintain exponential backoff retries and guarantee identical `event_id` preservation across gateway restarts and sweep deliveries.

## Capabilities

### New Capabilities

- `baileys-event-outbox`: Durable, bounded, and observable filesystem event outbox for Baileys WhatsApp Gateway.

### Modified Capabilities

- None.

## Impact

- **Gateway**: `backend/whatsapp-gateway/src/webhook.ts` updated with observable persistence, health tracking, payload bounding, and temp cleanup; `backend/whatsapp-gateway/src/sessionManager.ts` updated to check dispatch durability.
- **Tests**: `backend/whatsapp-gateway/test/hardening.test.ts` extended with fault-injection disk write failure, payload bounding, and temp cleanup tests.
