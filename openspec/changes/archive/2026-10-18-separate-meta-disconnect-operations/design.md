# Design

## Context

Meta Cloud API disconnect previously conflated four distinct external provider operations (WABA unsubscription, phone webhook unsubscription, Cloud API phone deregistration, and OAuth token revocation) into one routine disconnect call. When any merchant disconnected or an admin generated a QR code, OrderPilot blindly attempted to deregister the client's phone number and revoke the token, swallowing API errors and scrubbing local credentials. This risked taking active client WhatsApp numbers permanently offline, broke shared WABAs across businesses or numbers, and left unrecoverable zombie webhook states.

## Goals / Non-Goals

**Goals:**
- Make routine merchant disconnect (`DELETE /api/v1/whatsapp/connection`) 100% local-only: zero external Meta API calls, preserve credentials, disable AI processing and outbound sends.
- Introduce non-destructive `pause` and `resume`: allow human inbox viewing while suppressing AI turn dispatch and outbound sends.
- Separate destructive provider operations (phone webhook unsubscription, phone deregistration, and token revocation) into dedicated SuperAdmin endpoints requiring explicit confirmation.
- Protect shared WABA integrations and shared system-user tokens (`META_SYSTEM_USER_TOKEN`).
- Report provider errors truthfully (no swallowing 4xx/5xx/timeout errors) and preserve local recovery credentials on remote failure.
- Ensure post-disconnect outbound messages fail closed and incoming webhooks are cleanly skipped.

**Non-Goals:**
- Automatic WABA-level unsubscription (`DELETE /{waba_id}/subscribed_apps`) is explicitly not supported because external integrations or other numbers may share the WABA.
- Modifying Baileys session management beyond matching status semantics.

## Decisions

1. **Local-Only Disconnect Invariant**: `MetaCloudGateway::disconnect()` and `WhatsAppService::disconnect()` update `status = 'disconnected'` and `disconnected_at = now()`, without nulling `meta_access_token`, `meta_phone_number_id`, `meta_waba_id`, or `display_phone_number`. Zero HTTP calls are made to Meta Graph API.
2. **Strict Send Guard in `SendWhatsAppMessage`**: Replace the flawed condition `($connection->status === 'connected' || ($connection->isMetaCloud() && ! empty($connection->meta_phone_number_id)))` with strict `$connection->status === 'connected'`, requiring valid credentials for Meta Cloud. Any send attempted when status is `disconnected` or `paused` fails closed immediately with `whatsapp_disconnected` or `whatsapp_paused`.
3. **Non-Destructive Pause/Resume**: New routes `POST /api/v1/whatsapp/pause` and `POST /api/v1/whatsapp/resume`. Pausing sets `status = 'paused'`. In `GatewayEventProcessor`, inbound messages on paused connections are stored, sequenced, and broadcast to the inbox UI, but `ProcessConversationMessage` AI dispatch is guarded by `$connection->status === 'connected'`. In `MetaWebhookController`, incoming webhooks do not automatically overwrite `status = 'paused'` back to `'connected'`.
4. **Explicit Provider Administration Endpoints**:
   - `POST /api/v1/superadmin/businesses/{id}/whatsapp/meta/unsubscribe-phone`: calls `DELETE /{phone_number_id}/subscribed_apps`.
   - `POST /api/v1/superadmin/businesses/{id}/whatsapp/meta/deregister`: requires `confirm_deregister: true`; calls `POST /{phone_number_id}/deregister`.
   - `POST /api/v1/superadmin/businesses/{id}/whatsapp/meta/revoke-token`: requires `confirm_revoke: true`; verifies token is not `META_SYSTEM_USER_TOKEN` before calling `DELETE /me/permissions`.
5. **Truthful Error Handling & Credential Safety**: If a provider API call fails, the HTTP status and provider error payload are returned truthfully. Local credentials are never scrubbed on failure.
6. **Shared WABA Invariant & Exact Phone Routing**: A WABA account is a container for multiple phone numbers across businesses. Inbound webhooks match on exact `meta_phone_number_id` with WABA consistency check (`meta_waba_id` null or matching). Ambiguous WABA-only events without phone number fail closed. The legacy unique constraint on `meta_waba_id` is replaced with a regular index (`2026_10_18_000003_drop_unique_waba_constraint_on_whatsapp_connections.php`). WABA uninstall / partner removal events fail closed when WABA is shared across multiple connections to prevent wiping credentials for unaffected businesses.
7. **Multi-Connection Routing Isolation & Token Provenance**:
   - `ProcessConversationMessage` and `SendWhatsAppMessage` resolve connection ownership explicitly using message/conversation metadata (`connection_id`). Ambiguous multi-connection scenarios fail closed (`ambiguous_connection_ownership`). Disconnected/paused connections cannot be bypassed by another connected connection.
   - Merchant pause/disconnect and SuperAdmin operations support optional `connection_id` and fail closed when multiple connections exist without target specification.
   - `MetaCloudGateway::revokeAccessToken()` verifies exclusive merchant token ownership across connections and validates OAuth user token provenance (`EAA` prefix). Non-OAuth or shared tokens fail closed with HTTP 422 `META_REVOKE_UNSUPPORTED` with zero external HTTP calls.

## Risks / Trade-offs

- *[Retained credentials might be assumed connected]* → Addressed by enforcing `$connection->status === 'connected'` in `SendWhatsAppMessage`, `GatewayEventProcessor`, and `WhatsAppConnectionController::show()`.
- *[Webhooks unpausing a paused connection]* → Addressed by preventing `MetaWebhookController` from overwriting `status = 'paused'` to `'connected'`.
- *[System-user token revocation breaks multiple tenants]* → Addressed by rejecting token revocation if the token is the system user token.
- *[Cross-connection bleed in multi-connection setups]* → Addressed by propagating and enforcing explicit `connection_id` across metadata, claims, and dispatch, failing closed on ambiguity.
- *[Shared WABA uninstall wiping unrelated businesses]* → Addressed by verifying single connection ownership before clearing credentials on partner uninstall events.
