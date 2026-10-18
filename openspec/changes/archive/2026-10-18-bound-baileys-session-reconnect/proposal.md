# Proposal: Bound Baileys Session Reconnection and Eliminate Competing Loops

## Why Now
Audit finding F11 identified that `backend/whatsapp-gateway/src/sessionManager.ts` uses an unmanaged, fixed 3-second auto-retry `setTimeout` alongside manual reconnect and delete methods. Under sustained network outages, disconnection flurries, or simultaneous manual/automatic reconnect triggers, competing sockets and uncancelled timers can be spawned for the same session. Furthermore, if a session is deleted while a 3-second auto-retry timer is pending, the timer fires later and resurrects the deleted session. This leads to leaked sockets, thundering herds, duplicate events, and zombie sessions.

## What Will Change
1. Introduce a dedicated `ReconnectController` managing lifecycle, timers, backoff, and generation fencing per session.
2. Replace the fixed 3-second retry loop with bounded exponential backoff (e.g. 2s base, 2x factor, 60s cap) plus randomized jitter to prevent thundering herd issues.
3. Enforce generation fencing: every session instance and socket lifecycle is tagged with a monotonic generation ID. Any callback, timer, or socket event from a stale generation is discarded immediately.
4. Guarantee cancellation: calling `reconnectSession` or `deleteSession` immediately cancels pending timers, increments the generation, and aborts any in-flight reconnection for that session.
5. Bound retries: cap consecutive auto-reconnect attempts at a configurable maximum (default: 10). If exceeded, mark the session status as `'failed'`, record the error, and dispatch a structured `connection.failed` webhook event to Laravel instead of retrying forever.
6. Reset on success: upon `connection === 'open'`, reset consecutive retry counts and clear pending reconnect state.

## Non-Goals
- Changing Baileys core socket options or protocol implementation.
- Altering Meta Cloud gateway or Laravel provider abstraction interfaces.
- Changing message sending or encryption schemes.

## Impact
- `backend/whatsapp-gateway/src/sessionManager.ts`: Refactored to delegate reconnection scheduling and generation tracking to `ReconnectController`.
- `backend/whatsapp-gateway/src/reconnectController.ts`: New component managing backoff, jitter, timers, and generation fencing.
- Webhook events: Emits `connection.failed` when maximum retries are reached.
