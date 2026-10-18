# Proposal

## Why

Technical audit findings F12, F13, and F16 identify security, server efficiency, and usability vulnerabilities in the OrderPilot WhatsApp inbox:
1. **F13 (Credential Exposure)**: Reusable account bearer tokens (`orderpilot_token`) were being appended to media URLs in query parameters (`?token=...`), causing long-lived credentials to leak into server access logs, network proxies, browser history, and referrers.
2. **F12 (Unbounded Background Polling)**: Fixed-interval polling (4s, 5s, 8s, 10s) ran continuously in inactive/hidden browser tabs, scaling query load linearly with open tabs without regard to operator visibility.
3. **F16 (Incomplete Conversation Navigation)**: Thread message history was restricted to the first 50 messages without clear older-message pagination in normal chat browsing, hiding earlier context in high-volume conversations.

## What Changes

1. **Secure Media Access (F13)**:
   - Deprecate and reject reusable account bearer tokens in query parameters (`?token=...`, `?api_token=...`) on `ConversationController::showMedia`.
   - Restrict media streaming to authenticated requests carrying standard session/bearer headers or verified short-lived temporary signatures.
   - Enforce strict business tenant scoping and canonical storage directory path containment on all media file resolution.
   - Update frontend media resolution to fetch private media via authenticated blob requests or clean URLs without query-string bearer tokens.

2. **Adaptive Visibility-Aware Refresh (F12)**:
   - Configure React Query polling intervals in `useInbox.ts` to pause or back off when the browser tab is hidden (`document.visibilityState === 'hidden'`).
   - Trigger immediate catch-up refetch upon tab re-activation (`visibilitychange`).

3. **Message History Browsing Pagination (F16)**:
   - Support incremental older message retrieval in `conversations.api.ts` and `useInbox.ts`.
   - Provide an accessible "Load earlier messages" action at the top of the message list in `WhatsAppInbox.tsx` that smoothly prepends historical messages without disrupting scroll position.

## Capabilities

### New Capabilities
- `inbox-media-and-realtime`: Secure tenant-scoped media streaming, adaptive visibility-aware inbox polling, and smooth historical message pagination.

### Modified Capabilities
<!-- None -->

## Impact

- **Backend**: `backend/app/Http/Controllers/Api/V1/ConversationController.php`
- **Frontend**: `frontend/src/features/inbox/WhatsAppInbox.tsx`, `frontend/src/hooks/useInbox.ts`, `frontend/src/api/conversations.api.ts`
- **Tests**: `backend/tests/Feature/ConversationMediaAccessTest.php`, relevant frontend tests
