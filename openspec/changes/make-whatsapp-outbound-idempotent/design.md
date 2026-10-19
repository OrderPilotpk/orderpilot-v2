# Design

## Context

See `proposal.md` and `specs/whatsapp-outbound-idempotency/spec.md`. 

In the inspected codebase, `messages.client_message_id` has a compound unique constraint on `(business_id, client_message_id)`. However, `SendWhatsAppMessage` (as modified by `recover-inbound-outbound-message-events`) throws on retryable gateway errors (`[408, 425, 429, 500, 502, 503, 504]`), triggering up to 3 queue retries without checking if the previous attempt succeeded or was reconciled by an interleaved webhook. In the Node gateway (`sessionManager.ts`), `clientMessageId` is received but never checked before invoking `s.socket.sendMessage()`, resulting in customer-visible duplicate sends whenever retries or network timeouts occur.

## Goals / Non-Goals

**Goals:**
- Establish a durable, database-backed outbound dispatch claim in Laravel keyed by `(business_id, connection_id, client_message_id)`.
- Use `Cache::lock` strictly as a short-lived execution serializer to reduce DB contention, but treat the database claim as the permanent authority.
- Enforce explicit attempt states (`pending`, `sending`, `sent`, `uncertain`, `failed`) and strictly prohibit automatic resend when in `uncertain` state or upon lease expiration.
- In the Baileys gateway, synchronize claims synchronously in-process to block concurrent requests, persist the claim atomically on disk before socket dispatch, and classify crash-window `sending` entries as `uncertain` upon restart.
- Maintain a conservative ambiguous ACK policy for Meta Cloud API where provider-side idempotency keys do not exist.
- Keep the design minimal and backward-compatible with `recover-inbound-outbound-message-events`, F01 (`fix-whatsapp-inbound-idempotency`), and turn sequencing.

**Non-Goals:**
- No replacement of Baileys or Meta Cloud API adapters.
- No introduction of external distributed databases, new services, or heavy queue infrastructure.
- No historical retrofitting of previously sent messages.
- No modification of catalog grounding, conversation turn ordering, or cart rules.

## Decisions

### Decision 1: Database-Backed Outbound Dispatch Claim (`whatsapp_outbound_claims`)

A new, lightweight additive table `whatsapp_outbound_claims` stores each outbound transport attempt:
- Columns: `id` (UUID), `business_id` (UUID), `connection_id` (UUID/string), `message_id` (UUID), `client_message_id` (string), `status` (string), `lease_until` (timestamp), `claim_token` (UUID), `attempts` (smallint), `provider_message_id` (string, nullable), `last_error` (text, nullable), `metadata` (JSON).
- Compound Unique Constraint: `(business_id, connection_id, client_message_id)`.
- **Claim Protocol**:
  1. In `SendWhatsAppMessage::handle()`, run a transaction with row lock (`lockForUpdate()`) on the claim row for `(business_id, connection_id, client_message_id)`.
  2. If the claim is already `sent`, skip the gateway send immediately.
  3. If the claim is `uncertain`, log a warning and return immediately; **automatic blind retransmission is prohibited**.
  4. If the claim is `sending` with an active lease, return or release the job with backoff. An expired lease alone **never** triggers an automatic resend without proof of non-delivery.
  5. Only if the claim is `pending` or newly created does the worker acquire the claim (`status = 'sending'`, active lease, generated `claim_token`) and proceed to call the gateway.
  6. **Nested Savepoint Isolation on PostgreSQL 16**: Claim insertion is wrapped in an inner `DB::transaction(function() { WhatsAppOutboundClaim::create(...); })` savepoint, catching specifically `UniqueConstraintViolationException`. On concurrent insert races, PostgreSQL rolls back only the savepoint, preserving the outer transaction so the racing worker can read the existing claim and skip execution cleanly without triggering `ERROR: 25P02: current transaction is aborted`.
- `Cache::lock` (30s lease) is acquired explicitly via `if (! $lock->get()) { return; }` and released in `finally` to serve as a supplementary execution serializer.

*Alternatives Considered:*
- *Cache::lock only:* Fails permanently if Redis is flushed, restarted, or if leases expire while an HTTP request is in-flight.
- *Overloading `messages` table:* Mixing conversational state with granular transport attempt leases complicates soft-deletes and historical audits.

### Decision 2: Durable Attempt State Machine with Explicit `uncertain` State

Attempts progress through monotonic states:
- `pending`: Registered in Laravel; no provider dispatch initiated yet.
- `sending`: Claimed by gateway worker; socket or API transmission actively in flight (with lease expiration, e.g. 30s).
- `sent`: Confirmed by provider acknowledgment or status webhook; provider message ID permanently recorded.
- `delivered` / `read`: Advanced delivery statuses from provider webhooks. Monotonic guards ensure `sent`, `delivered`, and `read` are never downgraded or re-sent.
- `uncertain`: Provider transmission was initiated, but the connection dropped, timed out, or crashed before acknowledgment. **Blind automated resend is strictly prohibited.** Resolution occurs only via incoming status webhook or manual operator intervention. Late `message.failed` events are ignored if the message is in `sent`, `delivered`, `read`, or `uncertain` status.
- `failed`: Definitive provider or local rejection (e.g., feature disabled, disconnected connection, invalid recipient, human takeover).

*Alternatives Considered:*
- *Automatic blind retry on timeout:* Causes duplicate message delivery when the provider accepted the message but ACK was delayed.
- *Immediate failure on timeout:* Causes false-negative message failure while the customer actually received the message.

### Decision 3: Baileys Gateway Synchronous Claim Mutex & Crash-Safe Journal

In `backend/whatsapp-gateway/src/`:
1. **In-Process Synchronous Mutex**: A synchronous in-memory `Map<string, Promise>` serializes claims per `${sessionId}:${clientMessageId}`. If a concurrent request arrives while a claim is being evaluated or written to disk, it synchronously joins the existing promise rather than initiating a second socket call.
2. **Pre-Dispatch Disk Persistence**: Write `status = 'sending'` to `sessions/{sessionId}/outbound_ledger.json` (using temp file + atomic rename) **before** calling `s.socket.sendMessage()`.
3. **Completed Status Non-Replay**: Claims for messages in `sent`, `delivered`, or `read` state return `{ granted: false, status: existing.status, providerMessageId }` and HTTP 200 with the cached provider message ID without executing a socket send.
4. **Restart Crash Recovery**: On gateway startup, `OutboundSendLedger.load()` inspects all stored entries. Any entries found in `sending` state are automatically classified as `uncertain`. If a retry request arrives for an `uncertain` entry, the gateway refuses to re-send and returns `{ success: false, status: 'uncertain', retryable: false }` until a provider status event reconciles it.
5. **Corrupt Journal Fail-Closed Protection**: If `outbound_ledger.json` on disk is unreadable or contains malformed JSON, the session is tracked in `corruptedSessions`. All subsequent claims fail closed (`status: 'failed', reason: 'corrupt_journal_unreadable'`), and `saveSync()` refuses to overwrite or erase the on-disk file, protecting disk data until manual repair.
- *Post-send tracking only:* Loses in-flight state if the process crashes during socket transmission.

### Decision 4: Conservative Ambiguous ACK Policy for Meta Cloud API

- Meta Cloud API `POST /{phone-number-id}/messages` does not accept a client-provided idempotency key.
- When an HTTP request to Meta times out or returns 500/503:
  - The Laravel adapter transitions the claim to `uncertain`.
  - It records `uncertain_at` and `meta_http_status` in `$claim->metadata` and `$messageModel->metadata`.
  - It does **not** throw for queue retry; the message remains in `uncertain` until Meta's delivery status webhook arrives or operator investigates.

*Alternatives Considered:*
- *Standard retry with exponential backoff on Meta 5xx:* Causes duplicate messages to customers whenever Meta's ingress accepted the message before returning a server error.

## Risks / Trade-offs

- **[Gateway process crash while in `sending` state]** → On restart, the ledger transitions expired `sending` attempts to `uncertain`. When provider events arrive, they reconcile the attempt. Blind retransmission is blocked.
- **[Redis/Cache failure in Laravel]** → The cache lock is an optimization for parallel worker serialization; the database `whatsapp_outbound_claims` record and the gateway's durable journal provide authoritative permanent deduplication.
- **[Journal disk storage growth in Baileys gateway]** → The ledger maintains a rolling window of recent attempts (e.g. 5,000 entries / 7 days), purging settled entries older than the retention period.
- **[Out-of-order webhook delivery]** → Monotonic progression rules in `GatewayEventProcessor` ensure late `sent` events do not overwrite `delivered` or `read` statuses.

## Migration Plan

1. Add additive migration `2026_10_18_000002_create_whatsapp_outbound_claims_table.php`.
2. Deploy the Baileys gateway with `OutboundSendLedger` and synchronous claim mutex.
3. Deploy Laravel updates to `SendWhatsAppMessage`, `GatewayEventProcessor`, and gateway adapters.
4. Verify idempotency using multi-process fault injection and restart tests.
5. Rollback: Additive table is harmless and can be rolled back via `down()`; gateway ledger entries are non-destructive.
