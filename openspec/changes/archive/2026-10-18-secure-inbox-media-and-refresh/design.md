# Design

## Context

See `proposal.md` for background and motivation. The OrderPilot dashboard inbox renders WhatsApp audio voice notes, image attachments, and document links. Previously, `resolveMediaUrl` in `frontend/src/features/inbox/WhatsAppInbox.tsx` appended `orderpilot_token` as a URL query parameter `?token=...`, and `backend/app/Http/Controllers/Api/V1/ConversationController.php::showMedia` accepted query parameter personal access tokens. Furthermore, polling ran on fixed intervals regardless of tab visibility, and message threads lacked a visible control to paginate older messages.

## Goals / Non-Goals

**Goals:**
- Eliminate account bearer token exposure in URL query parameters.
- Restrict `showMedia` to standard authenticated headers (Sanctum session cookie or `Authorization: Bearer`), or verified short-lived temporary signatures (`hasValidSignature()`).
- Verify storage path traversal protection and strict tenant isolation on media files.
- Adapt inbox polling in `useInbox.ts` based on document visibility (`visibilityState === 'hidden'`).
- Provide an accessible "Load earlier messages" action in `WhatsAppInbox.tsx` with scroll preservation and deduplication.

**Non-Goals:**
- Rebuilding the entire inbox or switching state management libraries.
- Modifying message or conversation database schemas.
- Changing third-party WhatsApp gateway media download/upload protocols.

## Decisions

### 1. Reject Query String Bearer Tokens on Media Endpoint
- Remove `request->query('token')` personal access token lookup in `ConversationController::showMedia`.
- Requests must authenticate via Sanctum's standard middleware guard (`auth:sanctum` via session cookie or Authorization header).
- Alternatively support Laravel's `request()->hasValidSignature()` for time-limited, tamper-evident direct links when needed.
- Enforce canonical `realpath()` validation to ensure media files stay strictly within `storage_path('app')` boundaries.

### 2. Frontend Clean Media Resolution and Authenticated Blob Streaming
- Remove `?token=` query string appending from `resolveMediaUrl`.
- Render in-app audio voice notes and attachment images securely using session credentials or authenticated requests.
- For audio voice notes and attachments, prevent credential leakage in browser history and server access logs.

### 3. Visibility-Aware Polling in React Query
- In `useInbox.ts`, parameterize `refetchInterval` to inspect `typeof document !== 'undefined' && document.visibilityState === 'hidden' ? false : activeInterval`.
- React Query will pause interval ticks when the tab is hidden and execute a catch-up refetch when the tab returns to active focus (`refetchOnWindowFocus: true`).

### 4. Smooth Older Message Pagination
- In `conversations.api.ts`, ensure `getConversationMessages` accepts page parameters.
- In `WhatsAppInbox.tsx`, maintain pagination state for the active thread.
- Render a "Load earlier messages" button at the top of the chat view when earlier messages exist.
- Prepend older messages into `extraMessages` while using message ID deduplication (`allMessagesMap`) and recording `scrollHeight` difference to preserve the operator's scroll position.

## Risks / Trade-offs

- **[Risk]** Operators with existing browser sessions loading media directly via `<audio>` tag.
  -> **Mitigation**: Modern browsers send ambient session cookies with media requests on same-origin/configured credentials, and the frontend client can stream media blobs via `apiBlob` into `URL.createObjectURL()`.
- **[Risk]** Prepending older messages causes message jump or viewport distortion.
  -> **Mitigation**: Capture `container.scrollHeight` before prepending and adjust `container.scrollTop` by the delta immediately after DOM update.
