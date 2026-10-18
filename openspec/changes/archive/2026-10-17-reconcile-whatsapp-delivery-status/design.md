# Design

## Context

In OrderPilot v2, outbound messages pass through transport gateways (Baileys Node.js gateway or Meta Cloud API) and receive asynchronous delivery status callbacks (`sent`, `delivered`, `read`, `failed`).

Prior to this change:
1. `GatewayEventProcessor.php` and `messageStatusTracker.ts` assigned `failed` an ordinal rank of 4, above `sent: 1`, `delivered: 2`, and `read: 3`. If an initial dispatch failed locally (e.g., socket timeout, gateway worker crash), but the provider successfully delivered the message, subsequent `delivered` or `read` callbacks were rejected as "backward transitions" (`2 <= 4` or `3 <= 4`), leaving the message permanently stuck in `failed`.
2. Status updates in `handleMessageStatusUpdate` executed `Message::where(...)->first()` without row locking. Concurrent `delivered` and `read` callbacks could race, allowing `delivered` to overwrite an already applied `read` status.
3. `WhatsAppOutboundClaim` was not updated during status callbacks, leaving claims in `sending` or `uncertain` while the message became `delivered` or `read`.
4. Lost-ACK sends on Meta Cloud API risked heuristic cross-message correlation attempts.

See `proposal.md` for overall motivation.

## Goals / Non-Goals

**Goals:**
- Authoritative delivery evidence from provider webhooks (`sent`, `delivered`, `read`) safely recovers messages and claims from `failed` or `uncertain` states.
- Monotonic progression guarantees that terminal `read` state never regresses to `delivered`, `sent`, or `failed`.
- Concurrency serialization via `DB::transaction()` and `Message::lockForUpdate()` in `GatewayEventProcessor`.
- Atomic reconciliation of `WhatsAppOutboundClaim` alongside `Message`, scoped by `(business_id, connection_id)`.
- Accurate provider timestamp persistence (`delivered_at`, `read_at`) and audit preservation of initial failure errors (`metadata['recovered_from_failure']`).
- Complete capture of provider error payloads (e.g., Meta Cloud error codes and subcodes) in `metadata`.
- Strict prohibition of heuristic phone-number or timestamp-window matching for uncorrelated Meta Cloud status receipts.
- Node.js gateway `messageStatusTracker.ts` aligned with forward recovery rules.

**Non-Goals:**
- Retrying or resending messages upon failure or status transitions (handled by F02).
- Modifying database schemas or running migrations (existing `messages` and `whatsapp_outbound_claims` columns and JSON `metadata` support all requirements).
- Inbound message parsing or turn sequencing (handled by F01 and conversation turn sequencing).

## Decisions

### Decision 1: State Machine Transition Hierarchy with Forward Recovery and Authoritative Failure Guards
- **Choice**: Structure status progression where provider confirmation (`sent`, `delivered`, `read`) supersedes local failure hypotheses (`failed`, `uncertain`), while strictly preventing downgrade from `read` to `delivered` or `sent`.
- **Precedence Rule**:
  - `read` (rank 3) cannot transition to `delivered` (rank 2), `sent` (rank 1), `queued` (rank 0), `uncertain`, or `failed`.
  - `delivered` (rank 2) can transition to `read`, but cannot downgrade to `sent`, `queued`, `uncertain`, or `failed`.
  - `sent` (rank 1) can transition to `delivered` or `read`. It can transition to `failed` ONLY upon receipt of definitive provider-origin rejection evidence (such as Meta error codes or explicit provider rejection payloads). Local transport timeouts, socket drops, or unverified error payloads are strictly prohibited from downgrading `sent` to `failed`.
  - `uncertain`: Can transition to `sent`, `delivered`, or `read`. Transition to `failed` requires definitive provider-origin rejection evidence.
  - `failed`: Can be recovered by authoritative `sent`, `delivered`, or `read`. When recovered, the prior failure information is preserved in `metadata['recovered_from_failure']`.
- **Alternatives Considered**: Keeping `failed` as terminal. Rejected because real-world cellular/socket network timeouts frequently result in local errors while the message is successfully delivered to the recipient.

### Decision 2: Row-Level Database Locking for Status Callbacks
- **Choice**: Enclose `handleMessageStatusUpdate` within `DB::transaction(function() { ... })` and select the target message using `Message::where(...)->lockForUpdate()->first()`.
- **Rationale**: Eliminates race conditions between closely spaced webhook callbacks (such as rapid `delivered` followed immediately by `read`). The second callback waits for the first to commit, reads the fresh database status, and respects monotonic progression.
- **Alternatives Considered**: Application-level Redis lock. Rejected because database row locks provide guaranteed ACID consistency with zero lock-staleness or network split-brain risks.

### Decision 3: Compound Scoping, Connection Isolation, and Conflicting Identifier Validation
- **Choice**: Validate that incoming status events do not provide conflicting `whatsapp_message_id` and `client_message_id` values (rejecting conflicts with `conflicting_identifiers`). Enforce verified connection ownership on both pre-check and transactional lookup (rejecting mismatched connection events with `connection_mismatch`). Synchronously query and update `WhatsAppOutboundClaim` within the same transaction, scoped strictly by `business_id` and `connection_id` matching the verified connection.
- **Rationale**: Prevents cross-connection status mutation under multi-connection business setups and ensures the idempotency claim table reflects the true delivery state (`delivered` or `read`) and releases any active dispatch leases.

### Decision 4: Deterministic Correlation for Meta Cloud Lost-ACKs
- **Choice**: When Meta Cloud API returns status receipts with unknown `wamid`, do not attempt fuzzy or heuristic matching against recipient phone numbers or timestamp windows. Log an observable warning and retain `uncertain` state.
- **Rationale**: WhatsApp recipients may receive multiple messages within short timeframes (e.g., conversational turns or automated notifications). Heuristic binding risks incorrectly updating the wrong message and masking delivery failure.

### Decision 5: Non-Fabrication of Timestamps and Late Delivery Handling
- **Choice**: A `read` event must NOT fabricate an exact `delivered_at` timestamp using `read_at`. Only `read_at` is set on `read` events. When a delayed `delivered` callback arrives later for an already-read message, `delivered_at` is recorded in metadata inside the row-locked transaction while strictly retaining `status = 'read'`.
- **Rationale**: Prevents data corruption and maintains forensic integrity for delivery latency metrics while strictly adhering to monotonic status progression.

### Decision 6: Aligned Node.js Gateway Status Tracker
- **Choice**: Update `isBackwardTransition` in `backend/whatsapp-gateway/src/messageStatusTracker.ts` so that `failed -> delivered` and `failed -> read` are considered forward recoveries and emitted via HTTP webhooks to Laravel.
- **Rationale**: The gateway must not swallow legitimate provider delivery receipts when an earlier socket transmission failed or timed out.

## Risks / Trade-offs

- **[Risk]** Out-of-order provider callbacks (`read` webhook arriving before `delivered` webhook).
  → **Mitigation**: The state machine ignores status downgrade from `read` to `delivered`. When `read` arrives first, it sets status to `read` and records `read_at`. When a delayed `delivered` callback arrives later, it persists `delivered_at` in metadata while retaining `status = 'read'`.
- **[Risk]** Ambiguous Meta Cloud messages remain in `uncertain` indefinitely if provider acknowledgment is lost.
  → **Mitigation**: Preserves architectural safety invariant. Ambiguous messages must not be blindly retransmitted or falsely confirmed. Operators can inspect unresolved claims via existing diagnostics.
- **[Risk]** Database lock contention under high status event volume.
  → **Mitigation**: Status update transactions touch only the target message row and claim row by primary/compound keys, completing within 5-10ms with minimal row lock duration.
