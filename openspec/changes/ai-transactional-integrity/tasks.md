# Tasks

## 1. Unify final-confirmation completion

- [x] 1.1 Replace the direct completion in `ProcessConversationMessage` with the existing `CreateOrderTool` path, passing the actual inbound message identity and context without pre-authorizing or reconstructing confirmation state; verify existing snapshot, fingerprint/version, tenant, and message-scoped idempotency checks authorize exactly once and create one order.
- [x] 1.2 Gate the deterministic order-created reply on complete validator context and the existing business-and-conversation-scoped persisted-order verification; source order facts, payment status/instructions, and canonical totals from the verified result, and verify repair alone cannot produce an order-success claim.
- [x] 1.3 Remove the superseded pre-authorization, direct service invocation, duplicate idempotency-key construction, and unchecked success-message path after confirming their imports and helpers have no remaining dependency; verify the confirmation interceptor still handles explicit rejection and valid explicit approval without an LLM call.

## 2. Ground deterministic transactional replies

- [x] 2.1 Route deterministic order completion and scoped direct cart-mutation acknowledgements through `CatalogFactualValidator` with the authoritative business ID, conversation ID, incoming customer text, and actual tool/mutation trace; verify missing or unverifiable evidence fails closed and valid replies retain canonical item and total facts.
- [x] 2.2 Ensure each direct cart acknowledgement states addition only when its mutation result itself succeeded and takes totals from the returned refreshed cart receipt; verify failed and clarification-required mutations, including validator-repaired replies, do not claim an addition or a requested-item total.

## 3. Focused regression coverage

- [x] 3.1 Extend `StagingBotConversationP0RegressionTest` to assert that a successful deterministic confirmation clears pending confirmation state, a later confirmation-like message does not restart the prior checkout, and retries still yield one order; run only this feature test.
- [x] 3.2 Extend the existing factual-validator/multi-item ordering tests for deterministic receipts: missing persisted order, failed cart mutation, successful cart receipt, and canonical total; run only the modified test files.

## Workflow follow-up

- Review staging conversation logs identified in the design before expanding scope for any remaining empty-cart or wrong-total symptom.
- Archive the change only after implementation, focused tests, and review are complete.
