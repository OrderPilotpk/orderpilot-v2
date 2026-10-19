# Design

## Context

See proposal.md. The existing `committed_cart_batches` conversation metadata stores only an inbound message ID, while a model turn can validly issue more than one cart mutation.

## Goals / Non-Goals

**Goals:** preserve exact-action retry safety, allow distinct same-message lines, and make every customer-visible success traceable to a committed cart state.

**Non-Goals:** redesign the cart schema, relax catalog/availability guards, or alter checkout/order authorization.

## Decisions

- Derive a normalized action identity from the tenant, conversation, incoming message, action kind, item/variant/add-on line identity, and requested quantity. This is more specific than message-wide deduplication and avoids adding another broad persistence subsystem.
- Store action receipts in the existing conversation metadata under a bounded, backward-compatible key. Existing message-wide markers remain readable only for legacy replay compatibility and are not used to suppress distinct new actions.
- Keep batch policy explicit: successful lines return persisted receipts; failed lines return structured unresolved/rejected receipts. No caller may infer success from prose alone.
- Classify an explicit menu request as browse-only only when no transactional intent is present. Transactional intent continues through the grounded cart path.
- Centralize diagnostic checks before reset/proposal/session writes and retain tool-level guards as defense in depth.

## Risks / Trade-offs

- [Metadata growth] → retain a bounded recent receipt set and use stable IDs for lookup.
- [Legacy message marker] → read it only for exact legacy replay; do not let it block new line identities.
- [Model emits near-duplicate lines] → normalized identity treats semantically identical item/variant/add-on/quantity actions as a replay, while distinct lines remain independent.

## Migration Plan

No destructive migration. New metadata is additive; old conversations remain readable. Rollback keeps existing cart rows and ignores the new receipt metadata.
