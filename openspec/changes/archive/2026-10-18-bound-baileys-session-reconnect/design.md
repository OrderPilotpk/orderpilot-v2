# Design: Bounded Baileys Session Reconnection & Generation Fencing

## Architecture & State Machine

Each WhatsApp session in `SessionManager` is assigned a reconnect controller tracking:
- `generation: number`: Monotonically increasing generation number per session. Incremented on socket creation, manual reconnect, and session deletion.
- `retryCount: number`: Consecutive failed reconnection attempts since last successful connection.
- `timer: NodeJS.Timeout | null`: The single active timer scheduled for this session.
- `terminated: boolean`: Set to `true` when a session is explicitly deleted or logged out.

```
       +-----------------------+
       |     Disconnected      |
       +-----------+-----------+
                   | createSession() / generation++
                   v
       +-----------------------+
       |      Connecting       |
       +-----+-----------+-----+
             |           | connection === 'open'
             |           | (reset retryCount = 0)
             |           v
             |     +-----------+
             |     | Connected |
             |     +-----+-----+
             |           |
             | connection === 'close'
             v           v
       +-----------------------+
       |     Reconnecting      |  <-- Scheduled with Exponential Backoff + Jitter
       +-----+-----------+-----+
             |           |
retryCount < MAX     retryCount >= MAX
             |           v
             |     +-----------+
             |     |  Failed   |  <-- Dispatches connection.failed to backend
             |     +-----------+
             |
             v (Timer fires, verifies generation == activeGen)
       +-----------------------+
       |      Connecting       |
       +-----------------------+
```

## Generation Fencing Protocol
1. When `createSession(sessionId)` runs:
   - Acquires next `generationId = reconnectController.nextGeneration(sessionId)`.
   - Attaches `generationId` to the active socket context and session record.
2. In socket event listeners (`connection.update`, `messages.upsert`, `creds.update`, etc.):
   - Guard check: `if (reconnectController.getGeneration(sessionId) !== generationId) return;`
   - If a socket was closed or replaced, any lingering events from that socket are silently discarded.
3. In `manualReconnect(sessionId)`:
   - Explicitly cancels any active timer via `reconnectController.cancel(sessionId)`.
   - Ends the previous socket.
   - Clears retry backoff and triggers `createSession(sessionId)` with a new generation.
4. In `deleteSession(sessionId)`:
   - Calls `reconnectController.terminate(sessionId)` which clears any timer, increments generation, and marks `terminated = true`.
   - Prevents any deferred auto-reconnect from resurrecting the session.

## Backoff and Jitter Calculation
- `delay = Math.min(initialDelayMs * Math.pow(backoffFactor, retryCount), maxDelayMs) + Math.floor(Math.random() * maxJitterMs)`
- Default settings:
  - `initialDelayMs`: 2000 ms
  - `backoffFactor`: 2.0
  - `maxDelayMs`: 60000 ms
  - `maxJitterMs`: 1000 ms
  - `maxRetries`: 10 (configurable via `GATEWAY_MAX_RECONNECT_RETRIES`)
