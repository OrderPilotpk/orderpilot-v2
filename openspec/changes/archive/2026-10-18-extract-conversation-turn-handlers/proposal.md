# Proposal

## Why

Technical audit finding F14 highlights that `ProcessConversationMessage.php` (~1,500+ LOC) has grown into an overly dense orchestration class mixing concurrent FIFO turn claiming, lease recovery, multi-step turn preflight checks, session resets, order confirmation guards, cart mutations, and AI runtime dispatching. This density increases cognitive overhead and the risk of accidental regressions during bot enhancements. A focused, behavior-preserving refactoring is required to decompose this monolithic job into coherent, single-responsibility handlers while preserving 100% of existing control flow, execution precedence, and transactional side effects.

## What Changes

1. **Extract `ConversationTurnClaimManager`**:
   - Extract `claimInboundTurn`, `completeInboundTurnClaim`, and `releaseInboundTurnClaim` into a dedicated domain service `App\Domain\Chatbot\Services\ConversationTurnClaimManager`.
   - Preserve all transaction boundaries, row-level locking, sequence gap deferral, and crashed-worker recovery logic.

2. **Extract `ConversationTurnPreflightValidator`**:
   - Extract all pre-AI eligibility checks into `App\Domain\Chatbot\Services\ConversationTurnPreflightValidator`.
   - Validate blocked state, handling mode (`ai`), business active/AI entitlement, resolved WhatsApp connection status, and duplicate execution guards (`AiRun` and answered message records).
   - Return strongly-typed `TurnPreflightResult` to clearly signal whether to proceed, skip cleanly, or emit fallback notifications.

3. **Streamline `ProcessConversationMessage`**:
   - Refactor `ProcessConversationMessage::handle()` to delegate turn claiming and preflight validation to the new specialized services.
   - Maintain identical log messages, event dispatches, error codes, and execution order.

## Capabilities

### New Capabilities
- `conversation-turn-orchestration`: Formalizes turn preflight eligibility validation and FIFO turn claim management invariants.

### Modified Capabilities
<!-- None -->

## Impact

- **Backend**:
  - `backend/app/Jobs/ProcessConversationMessage.php`
  - `backend/app/Domain/Chatbot/Services/ConversationTurnClaimManager.php`
  - `backend/app/Domain/Chatbot/Services/ConversationTurnPreflightValidator.php`
  - `backend/app/Domain/Chatbot/DTOs/TurnPreflightResult.php`
- **Tests**:
  - `backend/tests/Feature/ConversationTurnOrderingTest.php`
  - `backend/tests/Feature/StalledTurnRecoveryTest.php`
  - `backend/tests/Feature/ConversationTurnPreflightTest.php`
