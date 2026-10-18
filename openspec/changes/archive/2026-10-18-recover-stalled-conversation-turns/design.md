# Design: Recover Stalled Conversation Turns

## Architecture

FIFO conversation sequencing enforces that turn $S$ only executes when `last_processed_inbound_sequence == S - 1`. If turn $S - 1$ is permanently lost or crashes repeatedly, all subsequent turns ($S, S+1, \dots$) would stall forever without recovery.

### Stalled Turn Recovery Flow
1. When turn $S$ arrives and sees $S > \text{lastProcessed} + 1$:
   - Look for missing sequence $E = \text{lastProcessed} + 1$.
   - If $E$ exists and is eligible for re-dispatch, dispatch $E$ and defer $S$ with incremented `$deferCount`.
   - If $E$ does not exist in storage or if `$deferCount >= MAX_DEFER_COUNT`:
     - Recognize stalled sequence gap $E$.
     - Log high-priority warning/alert with conversation and sequence metadata.
     - Update `conversation->metadata['stalled_turns']` appending `$E` and reason.
     - Advance `last_processed_inbound_sequence = E` inside a row-locked transaction.
     - Evaluate if $S$ can now be claimed directly or if intermediate gaps remain.
2. Terminal Job Failure (`failed()`):
   - When a job permanently fails, `failed(?Throwable $exception)` is triggered.
   - It acquires row lock on `conversations`, checks if message sequence $> \text{lastProcessed}$, and advances `last_processed_inbound_sequence` to the failed sequence, clearing claim tokens and leases.
3. Timeout Alignment:
   - Worker job `$timeout = 180s`.
   - Queue driver `retry_after = 240s`.
   - Turn lease `TURN_LEASE_SECONDS = 300s`.
   - This strict order ($180 < 240 < 300$) eliminates race conditions where an active worker is duplicated by premature queue redelivery.
