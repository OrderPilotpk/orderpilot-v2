# Design

## Context

See `proposal.md` and the transport-recovery spec. Existing gateway events use a unique business/event identity but are immediately treated as duplicates regardless of status. Inbound dispatch occurs inside the persistence transaction. Outbound messages already have a stable `client_message_id`, but the job currently converts a gateway failure directly to `failed` and relies on queue exceptions that are not raised for unsuccessful gateway results.

## Goals / Non-Goals

**Goals:**

- Reuse existing durable event and message rows as the idempotency records.
- Make recovery state explicit, bounded, and safe under duplicate delivery.
- Preserve one outbound row and client identity across transport retries.

**Non-Goals:**

- No automatic replay of historical failures, provider-level exactly-once claim, queue infrastructure rewrite, or destructive data repair.
- No changes to cart/order mutation semantics beyond ensuring inbound work starts after commit.

## Decisions

### Claim event rows atomically and store recovery metadata

Add nullable lease/finalization/failure fields and a bounded attempt counter to the existing gateway-event record. New delivery first creates a claim; a unique-key race fetches and conditionally reclaims only retryable `failed` or expired `processing` rows. `processed` and exhausted/invalid failures remain no-ops. This keeps the current event identity and avoids a parallel event/outbox table.

### Dispatch inbound jobs after database commit

Use Laravel's after-commit dispatch semantics from the transaction that creates the inbound message. This prevents a fast worker from observing a non-committed row. It is preferred to retrying reads in the worker because it preserves the transaction as the durability boundary.

### Retry only explicitly transient outbound failures

When a gateway result is unsuccessful, classify known retryable conditions and throw to let the existing queue retry policy reuse the same job/options and message row. Persist an attempt/failure audit in message metadata. Disabled transport, disconnected configuration, human takeover, and permanent provider rejection stay visible terminal failures. This avoids claiming provider-level exactly-once delivery while preserving the stable `client_message_id` supplied on every attempt.

## Risks / Trade-offs

- [Legacy rows lack recovery fields] → nullable/default migration keeps them readable; only new processing paths populate metadata.
- [A timed-out provider request may already have delivered] → retain stable client identity and classify ambiguous outcomes as explicit failed/unknown rather than fabricate delivery success.
- [Lease duration mismatches worker timeout] → use a conservative lease aligned with the current job timeout and bounded retry count; document it in code constants.

## Migration Plan

1. Apply an additive, backward-compatible migration.
2. Deploy code that reads null recovery fields safely and writes them for new events.
3. Verify event attempts, leases, and outbound retry metadata in staging with a fake gateway.
4. Roll back application code if needed; added columns are harmless and no historical events are replayed automatically.
