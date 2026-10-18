# Tasks

## 1. Backend Media Endpoint Hardening (F13)

- [x] 1.1 Remove query string personal access token acceptance in `ConversationController::showMedia`, enforce strict tenant isolation, and ensure canonical path containment within `storage_path('app')`. Verify with `php artisan test --filter=ConversationMediaAccessTest`.
- [x] 1.2 Add regression tests in `backend/tests/Feature/ConversationMediaAccessTest.php` covering query-string token rejection (401), cross-tenant denial (403), path traversal denial (404), and authenticated header streaming (200). Verify tests pass.

## 2. Frontend Polling & Refresh Optimization (F12)

- [x] 2.1 Update `frontend/src/hooks/useInbox.ts` to make polling intervals visibility-aware by checking `document.visibilityState === 'hidden'`. Verify tab backgrounding pauses polling.
- [x] 2.2 Wire visibility change event listeners to trigger immediate catch-up query execution on tab focus. Verify with frontend type check and tests.

## 3. Frontend Media Security & History Pagination (F13 & F16)

- [x] 3.1 Update `resolveMediaUrl` in `frontend/src/features/inbox/WhatsAppInbox.tsx` to stop appending `orderpilot_token` in query strings and support clean URLs / authenticated streaming. Verify with frontend build.
- [x] 3.2 Implement "Load earlier messages" action at the top of message thread in `WhatsAppInbox.tsx`, fetching page increments and preserving scroll position. Verify smooth pagination and build.

## 4. Verification & Validation

- [x] 4.1 Run full backend WhatsApp and inbox tests (`php artisan test --filter=WhatsAppInboxHardeningTest`, `ConversationMediaAccessTest`). Verify all tests pass.
- [x] 4.2 Run OpenSpec strict validation (`openspec validate secure-inbox-media-and-refresh --strict`). Verify 0 errors.
