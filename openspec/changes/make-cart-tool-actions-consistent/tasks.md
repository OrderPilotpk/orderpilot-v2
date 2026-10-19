# Tasks

## 1. Cart action identity and truthful receipts

- [x] 1.1 Replace message-wide cart deduplication with a bounded line-scoped action receipt identity, preserving exact replay compatibility; verify distinct sibling lines and duplicate retries with focused database assertions.
- [x] 1.2 Make batch, variant, and proposal outcomes return persisted cart state plus explicit unresolved/rejected line receipts; verify no customer-visible added result exists without a committed cart mutation.

## 2. Conversation entrypoint safety

- [x] 2.1 Restrict flyer handling to browse-only turns and preserve mixed menu/cart requests; verify browse-only, add-from-menu, and multi-item scenarios through `ProcessConversationMessage` regressions.
- [x] 2.2 Enforce diagnostic read-only behavior before reset, proposal, and session writes; verify unchanged conversation/cart/order records for diagnostic turns.

## 3. Integration verification

- [x] 3.1 Run isolated PostgreSQL/Redis cart action integration coverage plus focused cart/order feature regressions; verify actual cart rows, quantities, totals, tool receipts, and truthful outbound messages.
- [x] 3.2 Run strict OpenSpec validation and diff checks, update the evidence report, and mark only executed acceptance cases complete.

## Workflow follow-up

- Archive only after owner review and explicit approval.
