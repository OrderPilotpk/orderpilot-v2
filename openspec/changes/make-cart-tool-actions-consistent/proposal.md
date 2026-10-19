# Proposal

## Why

Cart mutations currently use an inbound-message-wide idempotency marker. A single customer message can request multiple distinct lines, so the first valid `Add_To_Cart` operation can suppress a legitimate sibling line. The menu interceptor and diagnostic path also require end-to-end, database-backed verification before ordering behavior can be considered reliable.

## What Changes

- Replace message-wide cart mutation deduplication with stable action/line identities that replay an exact action but permit distinct requested lines.
- Ensure mixed menu-and-order messages are not consumed by the browse-only flyer route.
- Make proposal, variant clarification, and batch outcomes expose persisted cart state and unresolved lines truthfully.
- Enforce diagnostic read-only behavior across proposal and session-reset paths.
- Add PostgreSQL/Redis-backed and focused regressions for cart mutation receipts and no-false-success replies.

## Capabilities

### New Capabilities

- `cart-action-reliability`: Idempotent, tenant-scoped cart actions and truthful mutation outcomes for conversational ordering.

### Modified Capabilities

- None.

## Impact

`AddToCartTool`, proposal/grounding services, `ProcessConversationMessage`, cart persistence, AI tool traces, and bot regression tests. No production data migration or deployment is included.
