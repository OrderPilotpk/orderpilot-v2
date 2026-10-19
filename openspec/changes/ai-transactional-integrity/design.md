# Design

## Context

See `proposal.md` for motivation and `specs/ai-transactional-integrity/spec.md` for the behavioral contract. `RestaurantOrderService` already creates orders atomically, enforces tenant and confirmation authorization, and supplies idempotent results. `CreateOrderTool` already wraps that service, clears confirmation state after success, and returns a tool receipt. `AgentRuntime` sends LLM-generated tool replies through `CatalogFactualValidator`, but `ProcessConversationMessage` has deterministic branches that construct transactional text directly and therefore bypass that boundary.

The final-confirmation interceptor duplicates the order-tool completion path. Its direct service call sends an order-created acknowledgement from an unchecked array result and does not consume `pending_order_confirmation`. The cart tools already return refreshed `RestaurantCartService::formatForAi` data after successful commits; deterministic mutation responses must retain that receipt as their only source of cart facts.

## Goals / Non-Goals

**Goals:**

- Establish one authoritative completion path for final confirmation by reusing existing order-tool and domain-service semantics.
- Make every deterministic transactional acknowledgement prove and use its committed receipt before it is dispatched.
- Preserve current locks, transaction boundaries, idempotency keys, tenant scoping, authorization checks, payment flow, and tool schemas.
- Add focused regressions for the observed conversation failure modes.

**Non-Goals:**

- Changing catalog matching, confirmation language allowlists, pricing rules, checkout policy, or the existing LLM prompt strategy.
- Adding another LLM call, persistence schema, queue, middleware, frontend change, migration, or a new general-purpose orchestration layer.
- Treating unobserved staging symptoms as confirmed defects without trace evidence.

## Decisions

### Replace the duplicate deterministic final-confirmation completion branch

`ProcessConversationMessage` will keep deterministic rejection handling, but delegate explicit approval directly to `CreateOrderTool` with the actual inbound message identity and current conversation context. It will not call `OrderConfirmationGuard::authorize()` first or reconstruct a pending snapshot. This preserves the tool's existing single authorization path, which validates the authoritative server-side snapshot, inbound customer message, cart fingerprint/version, tenant scope, and stable message-scoped idempotency before creation and clears state only after success.

The branch will acknowledge success only after reusing the existing persisted-order verification rule scoped by business and conversation. It will use the verified record/receipt for order number, canonical totals, payment status, and payment instructions; failure, missing context, or unverifiable responses produce the existing safe failure outcome. A validator-repaired response is presentation repair, not evidence that a mutation succeeded. The alternative—adding an additional post-hoc guard beside the direct call—was rejected because it preserves duplicate lifecycle logic and can drift again.

### Use the existing factual validator as the common deterministic response boundary

For deterministic order and cart mutation responses, pass the authoritative business ID, conversation ID, incoming customer text, and actual mutation tool trace to `CatalogFactualValidator` before dispatch. The validator already verifies persisted orders, canonical cart totals, added items, and false transactional claims. Success acknowledgement remains gated by the verified persisted operation; a repaired validator reply cannot turn a failed or unverified mutation into success. This extends an existing boundary to replies that currently bypass it, without introducing another LLM invocation or a parallel validator.

The alternative—creating a new reply/receipt framework—was rejected as an unnecessary layer. The implementation will keep wording and localization behavior where it exists, but replace claimed order/cart facts with validator-backed output.

### Keep cart services authoritative and trace direct mutation callers

`AddToCartTool` and the existing cart domain service remain responsible for commits, locking, idempotency, totals, and refreshed cart formatting. The implementation will inspect all direct deterministic cart-mutation call sites in the scoped job, pass each actual result to the validator, and only state success when `success` is true. It will not infer success from a requested item, a pending plan, or a stale cart instance.

The alternative—recalculating totals in the job—was rejected because `RestaurantCartService` already owns canonical total calculation and delivery-fee rules.

### Removal and replacement plan

After the `CreateOrderTool`-based deterministic confirmation path has equivalent contextual inputs and focused regression coverage, remove the direct confirmation branch's pre-authorization, `RestaurantOrderService` invocation, hand-built idempotency key, and unchecked success-message construction from `ProcessConversationMessage`. Retain the interceptor only as a deterministic router so explicit confirmations do not require an LLM turn.

Before deleting any helpers/imports, confirm no other call site relies on them. Do not remove `RestaurantOrderService`, `OrderConfirmationGuard`, `CatalogFactualValidator`, or cart service behavior; they are reused as authoritative abstractions.

## Risks / Trade-offs

- [Existing tool return shape does not contain every deterministic payment display field] → Use the verified persisted order plus existing payment-method resolver; do not reintroduce direct order creation.
- [Validator repair changes currently asserted message wording] → Keep tests focused on transactional facts and update only assertions that intentionally depended on unsafe wording.
- [Staging total/empty-cart reports originate outside the inspected direct mutation paths] → Add regression cases for confirmed paths and retain staging log correlation as an unresolved dependency rather than guessing a code change.
- [Duplicate delivery of an inbound confirmation] → Preserve the message-derived idempotency key and assert one persisted order.

## Migration Plan

1. Deploy as a backward-compatible backend behavior change with no migration.
2. Monitor structured tool traces, factual-validation violations, pending-confirmation state, and resulting order IDs for staging conversations.
3. If an unexpected reply regression occurs, revert the routing/validation change; the existing domain transaction and persisted order records remain unchanged.

## Open Questions

- Staging conversation IDs, message IDs, tool traces, queue retry history, and outbound delivery statuses are required to determine whether remaining incorrect cart totals or empty-cart reports are caused by a caller outside the inspected paths, stale reads, or delivery/order timing.
