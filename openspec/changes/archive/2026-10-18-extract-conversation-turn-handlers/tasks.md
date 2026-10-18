# Tasks

## 1. Domain Service Extraction

- [x] 1.1 Create `App\Domain\Chatbot\DTOs\TurnPreflightResult` to represent preflight evaluation outcomes (`PROCEED`, `SKIP`, `ALERT_FALLBACK`). Verify unit instantiation.
- [x] 1.2 Create `App\Domain\Chatbot\Services\ConversationTurnPreflightValidator` extracting preflight checks from `ProcessConversationMessage` with identical precedence and log entries. Verify unit instantiation.
- [x] 1.3 Create `App\Domain\Chatbot\Services\ConversationTurnClaimManager` extracting turn claiming, completing, deferral, and release logic from `ProcessConversationMessage`. Verify unit instantiation.

## 2. Refactor ProcessConversationMessage

- [x] 2.1 Refactor `ProcessConversationMessage` to delegate turn claiming and preflight validation to `ConversationTurnClaimManager` and `ConversationTurnPreflightValidator`. Verify no compilation or syntax errors.
- [x] 2.2 Add focused feature tests in `backend/tests/Feature/ConversationTurnPreflightTest.php` covering blocked conversations, handling mode bypass, inactive business fallback, and connection checks. Verify tests pass.

## 3. Verification & Validation

- [x] 3.1 Run characterization test suites (`php artisan test --filter="ConversationTurnOrderingTest|StalledTurnRecoveryTest|ConversationTurnPreflightTest"`). Verify all tests pass.
- [x] 3.2 Run OpenSpec strict validation (`openspec validate extract-conversation-turn-handlers --strict`). Verify 0 errors.
