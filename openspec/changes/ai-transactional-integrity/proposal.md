# Proposal

## Why

Staging WhatsApp conversations show that customer-facing transactional statements can diverge from committed cart and order state. The current deterministic confirmation path duplicates part of the tool path, bypassing the runtime's factual validation and leaving confirmation state behind after a successful order.

## What Changes

- Make the final-confirmation path acknowledge an order only after `RestaurantOrderService` returns a verifiable persisted order for the same business and conversation.
- Consume the pending confirmation state after a successful deterministic order creation, so later customer messages are not reinterpreted as approval for the prior checkout.
- Route deterministic cart/order acknowledgements through authoritative mutation receipts or an equivalent shared response boundary, so acknowledgement, item list, and totals reflect the committed cart/order—not requested or stale values.
- Consolidate duplicated final-confirmation completion logic around the existing `CreateOrderTool`, `RestaurantOrderService`, `OrderConfirmationGuard`, and `CatalogFactualValidator`; remove the superseded direct completion branch only after its dependencies are migrated.
- Preserve current tenant scoping, confirmation authorization, idempotency, tool calling, payment semantics, and domain-service transactions. No new LLM call is introduced.

## Capabilities

### New Capabilities

- `ai-transactional-integrity`: Ensures AI and deterministic conversation replies make cart and order claims only from the tenant-scoped, persisted mutation result that caused them.

### Modified Capabilities

- None.

## Impact

- Affected backend paths: `ProcessConversationMessage`, `CreateOrderTool`, `OrderConfirmationGuard`, `AgentRuntime`, and `CatalogFactualValidator`, with existing cart/order domain services remaining authoritative.
- Expected test focus: staging conversation regression coverage plus the existing multi-item cart and factual-validator tests; no frontend, migration, infrastructure, API-contract, or prompt-content rewrite is planned.
