# Proposal

## Why

Gateway event deduplication currently suppresses replay of a failed event, and outbound WhatsApp send failures become terminal without a durable, deduplicated recovery path. Either failure can permanently lose a customer message or a truthful reply despite committed cart or order state.

## What Changes

- Add a durable gateway-event claim lifecycle so completed events remain deduplicated while retryable failed or expired-processing events can be atomically reclaimed within bounded attempts.
- Record retry/audit metadata required to safely distinguish retryable processing failures from terminal invalid events.
- Make inbound AI dispatch commit-safe so workers cannot read an uncommitted inbound message.
- Preserve each persisted outbound message as the stable send identity and make transient send failures retryable without creating another logical outbound message.
- Keep human takeover suppression, tenant boundaries, existing status monotonicity, and test-transport behavior intact.

## Capabilities

### New Capabilities

- `whatsapp-message-transport-recovery`: Durable inbound gateway-event and outbound message-delivery recovery with idempotent processing and auditable terminal states.

### Modified Capabilities

- None.

## Impact

- Affected backend paths: `GatewayEventProcessor`, `SendWhatsAppMessage`, inbound dispatch, `WhatsAppGatewayEvent`, and related migrations/tests.
- Adds backward-compatible audit metadata only; no external API contract, destructive migration, deployment, or historical replay is included.
