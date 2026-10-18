# Proposal

## Why

Currently, OrderPilot's status progression ranks `failed` (rank 4) above terminal delivery success states (`read` rank 3, `delivered` rank 2, `sent` rank 1). When a message suffers an initial local transport error, network timeout, or socket drop but is subsequently delivered or read by the customer, the incoming provider status confirmation is rejected as a "backward transition", leaving the message permanently stuck in `failed` in the database and dashboard. Additionally, concurrent status callbacks are processed without row locks allowing `read` to regress to `delivered`, `WhatsAppOutboundClaim` is omitted during status updates, and lost-ACK sends on Meta Cloud API risk erroneous heuristic correlation.

## What Changes

- Redefine status hierarchy so authoritative provider confirmations (`sent`, `delivered`, `read`) recover `failed` and `uncertain` attempt hypotheses, while preserving original failure details in audit metadata (`metadata['recovered_from_failure']`).
- Prevent any regression from `read` to `delivered` or `sent`.
- Wrap `GatewayEventProcessor::handleMessageStatusUpdate` in a transaction with database row locking (`Message::lockForUpdate()`) to serialize concurrent status webhooks.
- Reconcile `WhatsAppOutboundClaim` concurrently with `Message` during delivery and read status updates, scoping queries by verified `(business_id, connection_id)`.
- Capture verified provider event timestamps (`delivered_at`, `read_at`) and Meta failure error payloads without fabricating timestamps.
- Enforce that unresolvable Meta Cloud status receipts with unknown `wamid` remain safely unresolved in `uncertain` state without heuristic or timestamp matching.
- Update Node.js gateway `messageStatusTracker.ts` so `failed -> delivered` and `failed -> read` are recognized as forward recovery progressions and dispatched to Laravel.

## Capabilities

### New Capabilities

- None.

### Modified Capabilities

- `whatsapp-outbound-idempotency`: Extend outbound attempt lifecycle to allow authoritative delivery signals (`sent`, `delivered`, `read`) to recover `failed` and `uncertain` states, require row-locked concurrency serialization for status callbacks, capture verified delivery timestamps, and enforce deterministic-only correlation for lost provider IDs.

## Impact

- Affected backend paths: `backend/app/Services/GatewayEventProcessor.php`, `backend/app/Http/Controllers/Api/V1/MetaWebhookController.php`.
- Affected gateway paths: `backend/whatsapp-gateway/src/messageStatusTracker.ts`, `backend/whatsapp-gateway/src/sessionManager.ts`.
- No database migrations or schema alterations required; audit metadata is stored in existing JSON `metadata` columns on `messages` and `whatsapp_outbound_claims`.
