# session-reconnection Specification

## Purpose
Provide bounded, safe reconnection management for WhatsApp gateway sessions with exponential backoff, generation fencing, single-timer ownership, and explicit retry limits to prevent reconnect loops and socket exhaustion.

## Requirements

### Requirement: Single Reconnect Controller and Owned Timer
The gateway MUST ensure that each session has at most one scheduled reconnection timer at any time. Scheduling a new reconnection MUST replace or cancel any existing timer for that session.

#### Scenario: Auto-reconnect replaces existing pending timer
- Given a session encounters a network disconnect
- When an auto-reconnect timer is scheduled
- And another disconnect or retry trigger occurs before the timer fires
- Then the existing timer MUST be cancelled and replaced with a single new timer

### Requirement: Generation Fencing
Each session socket lifecycle MUST have a unique monotonic generation identifier. Events and reconnection callbacks from superseded generations MUST be ignored.

#### Scenario: Stale socket close event ignored after manual reconnect
- Given session `sess_1` is running with socket generation 1
- When manual reconnect is triggered, advancing the active generation to 2
- And socket generation 1 emits a `close` event
- Then the `close` event from generation 1 MUST be ignored
- And no duplicate reconnect timer or socket MUST be created

### Requirement: Bounded Exponential Backoff with Jitter
Repeated disconnections MUST use exponential backoff capped at a maximum delay, with randomized jitter to prevent synchronized reconnect storms.

#### Scenario: Successive disconnects increase backoff delay
- Given session `sess_1` fails to connect repeatedly
- Then reconnect attempt 1 delay MUST be approximately 2000ms plus jitter
- And reconnect attempt 2 delay MUST be approximately 4000ms plus jitter
- And reconnect delays MUST NOT exceed 60000ms plus jitter

### Requirement: Bounded Retry Limit
The reconnect controller MUST bound consecutive failed reconnect attempts. When the maximum retry limit is reached, it MUST stop scheduling automatic reconnection and transition the session to a failed state.

#### Scenario: Exceeding max retries marks session failed
- Given the maximum reconnect retries is configured to 3
- When session `sess_1` encounters 3 consecutive failed reconnection attempts
- Then no further automatic reconnect timer MUST be scheduled
- And session status MUST be set to `failed`
- And a `connection.failed` event MUST be dispatched to the backend

### Requirement: Reset Upon Successful Connection
When a session socket successfully connects (`connection === 'open'`), consecutive retry counts MUST be reset to zero.

#### Scenario: Successful connection resets retry counter
- Given session `sess_1` had 2 previous failed reconnect attempts
- When `connection === 'open'` is received for the active generation
- Then the retry count MUST be reset to 0
- And session status MUST be `connected`

### Requirement: Session Deletion Cancels Reconnect
Deleting or logging out a session MUST cancel any pending reconnect timers, increment the generation, and mark the session as terminated so no future auto-reconnect can resurrect it.

#### Scenario: Deleting session clears pending reconnect timer
- Given an auto-reconnect timer is active for session `sess_1`
- When `deleteSession('sess_1')` is invoked
- Then the timer MUST be immediately cleared
- And the session MUST NOT be recreated or reconnected
