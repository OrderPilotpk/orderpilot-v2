# Proposal

## Why

Meta Cloud API disconnect currently conflates four distinct external provider operations (WABA unsubscription, phone webhook unsubscription, Cloud API phone deregistration, and OAuth token revocation) into one routine disconnect call. When any merchant disconnects or an admin resets a connection, OrderPilot blindly attempts to deregister the client's phone number and revoke the token, swallowing API errors and scrubbing local credentials. This risks taking active client WhatsApp numbers permanently offline, breaks shared WABAs across businesses or numbers, and leaves unrecoverable zombie webhook states.

Separating local disconnect, pause/resume, and explicit provider administration makes routine disconnects safe and non-destructive while ensuring destructive provider operations are explicitly authorized, auditable, and truthful.

## What Changes

- **Local-Only Merchant Disconnect**: Standard merchant disconnect (`DELETE /api/v1/whatsapp/connection`) becomes local-only. It sets connection status to `disconnected`, disables AI turn dispatch and queued outbound message sending, but preserves encrypted credentials (`meta_access_token`, `meta_phone_number_id`, `meta_waba_id`, `display_phone_number`) for seamless recovery. Zero destructive Meta API calls are made.
- **Non-Destructive Pause and Resume**: Connection status `paused` allows the merchant to temporarily suspend AI automated replies while keeping webhook ingestion active for human inbox viewing and preserving all credentials.
- **Explicit Administrative Provider Actions**: Phone webhook unsubscription, Cloud API phone deregistration, and OAuth token revocation are extracted into separate, explicitly authorized administrative actions requiring operator confirmation.
- **Shared WABA & System-Token Safeguards**: Because Meta Cloud API manages webhooks exclusively at the WABA level and does not support phone-level unsubscription, the phone-level unsubscription action is safely disabled with an unsupported response and zero HTTP calls to protect shared WABA accounts from destructive deletion. System-level tokens (`META_SYSTEM_USER_TOKEN`) are strictly protected from revocation.
- **Truthful Error Reporting & Credential Safety**: Provider API errors (401, 403, 500, timeout) are truthfully returned rather than swallowed, and local recovery credentials are never scrubbed on remote failure.
- **Shared WABA Routing & Tenant Isolation**: Inbound webhooks route by exact `meta_phone_number_id` with WABA consistency checks, dropping the legacy unique constraint on `meta_waba_id`. Ambiguous WABA-only events and partner uninstall events on shared WABAs fail closed without altering unrelated connections.
- **Multi-Connection Routing Isolation**: Dispatches bind to explicit `connection_id` across messages, conversations, and outbound claims, failing closed if ambiguous and preventing another connected connection from bypassing a paused/disconnected target.
- **Token Ownership & OAuth Provenance**: Access token revocation enforces exclusive ownership and OAuth user token provenance (`EAA` prefix), failing closed with zero API calls if shared or unsupported.
- **Post-Disconnect Traffic Guard**: Queued outbound messages fail closed with `whatsapp_disconnected`, and incoming webhook events for disconnected connections are acknowledged with HTTP 200 to the provider but safely skipped by OrderPilot data-plane processors.

## Capabilities

### New Capabilities

- `whatsapp-provider-administration`: Granular connection lifecycle management (local-only disconnect, pause/resume, and separated explicit administrative provider actions for webhook unsubscription, phone deregistration, and token revocation).

### Modified Capabilities

- None.

## Impact

- **Backend**:
  - `MetaCloudGateway.php`: Replace multi-step destructive `disconnect()` with safe local disconnect and separate methods: `unsubscribePhoneWebhook()`, `deregisterPhoneNumber()`, `revokeAccessToken()`.
  - `WhatsAppService.php`: Support safe local disconnect, pause/resume, and explicit administrative provider operations.
  - `WhatsAppConnectionController.php`: Ensure merchant `DELETE /connection` performs local-only disconnect and add pause/resume endpoints.
  - `SuperAdminController.php`: Clean disconnect uses local-only disconnect; expose explicit provider administrative endpoints with confirmation.
  - `SendWhatsAppMessage.php`: Ensure disconnected or paused connections suppress outbound dispatch.
  - `GatewayEventProcessor.php` & `MetaWebhookController.php`: Ensure disconnected connections safely acknowledge and skip webhook processing.
- **API & Backward Compatibility**:
  - Merchant `DELETE /api/v1/whatsapp/connection` remains 100% backward-compatible (returns HTTP 200).
  - Existing `whatsapp.api.ts` frontend clients continue working with identical response contracts.
