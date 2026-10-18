# Design

## Context

Baileys WhatsApp Gateway emits asynchronous webhooks to Laravel for inbound customer messages, presence updates, connection states, and delivery status updates. To tolerate backend reboots and network blips, `WebhookDispatcher` buffers pending events to disk at `./sessions/.outbox/<event_id>.json`.

Technical audit finding F06 identified that `saveEventToOutbox()` catches write errors and swallows them silently. If disk write fails and subsequent HTTP delivery also fails, durability is lost without any alert or signal. Unbounded Base64 media stored in event JSON files also risks filling disks, and interrupted atomic rename operations leave `.tmp_*` files behind.

## Goals / Non-Goals

**Goals:**
- Make disk persistence failures observable: `saveEventToOutbox()` returns boolean success/failure and captures error details; `dispatch()` returns `{ success, eventId, persisted, error }`.
- Log an explicit `FATAL`/`ERROR` durability loss alarm whenever an event cannot be saved to disk.
- Expose `getOutboxHealth()` tracking whether outbox is healthy, pending event count, and any write errors.
- Bound outbox payload sizes by capping inline media strings to 256KB with `[truncated_for_outbox_durability]`, protecting disk quotas while retaining message envelope identifiers.
- Prune abandoned `.tmp_*` files older than 5 minutes during outbox sweep.
- Maintain existing exponential backoff, in-memory retry timers, and exact `event_id` preservation on disk.

**Non-Goals:**
- Replacing local filesystem outbox with an external broker (Redis/RabbitMQ/Kafka) — preserving lightweight embedded single-process Baileys architecture.
- Altering the Laravel webhook event schema or HTTP authentication header (`X-Gateway-Secret`).

## Decisions

1. **Observable Persistence Contract**: `saveEventToOutbox(event: GatewayEvent): { persisted: boolean; error?: string }`. If write or atomic rename throws:
   - Captures `err.message`, logs `logger.error({ eventId, err }, 'CRITICAL: Failed to write event to durable outbox - durability compromised')`.
   - Increments `durabilityLossCount` and records `lastWriteError`.
   - `dispatch()` returns `{ success, eventId, persisted: boolean, error?: string }`.
2. **Payload Bounding Guard**: Before serializing to disk, `boundEventPayload(event)` inspects payload fields. If any string field (such as `audio.base64`, `image.base64`, or `raw_media`) exceeds 256KB, it truncates the string to 256KB and appends `... [truncated_for_outbox_durability]`. Envelope metadata (`message_id`, `from_phone`, `remote_jid`, `timestamp`, `mimetype`) is preserved intact.
3. **Stale Temp File Cleanup**: During `sweepOutbox()`, inspect files matching `*.tmp_*`. If the file was created or modified > 300,000ms (5 minutes) ago, unlink it with a debug log.
4. **Outbox Health Status**: Add `getOutboxHealth(): { healthy: boolean; outboxDir: string; pendingEvents: number; durabilityLossCount: number; lastWriteError?: string }`.

## Risks / Trade-offs

- *[Truncated media in outbox cannot deliver full binary if replayed from disk]* → Addressed because media messages are primarily processed through media URLs and Laravel downloaded storage; inline Base64 is supplementary. Even if replayed from outbox, turn text and message metadata remain 100% valid.
- *[Temporary write errors in outbox]* → If disk write fails but HTTP POST succeeds, the event is delivered normally with `persisted: false`. If both fail, `persisted: false` is returned to caller and in-memory timer continues to retry as best-effort.
