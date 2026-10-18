# Tasks

## 1. Local-only disconnect and credential preservation

- [x] 1.1 Update `MetaCloudGateway::disconnect()` to make zero external Meta Graph API calls and preserve credentials (`meta_access_token`, `meta_phone_number_id`, `meta_waba_id`, `display_phone_number`); update `WhatsAppService::disconnect()` to preserve credentials.
- [x] 1.2 Fix connection check in `SendWhatsAppMessage` to strictly require `$connection->status === 'connected'`, ensuring queued sends fail closed with `whatsapp_disconnected` or `whatsapp_paused` when credentials remain stored.

## 2. Non-destructive pause and resume

- [x] 2.1 Implement `pause()` and `resume()` in `WhatsAppService` and `WhatsAppConnectionController`, register routes `POST /api/v1/whatsapp/pause` and `POST /api/v1/whatsapp/resume`, and update `WhatsAppConnectionController::show()` to return connection data when `status === 'paused'`.
- [x] 2.2 In `GatewayEventProcessor::handleInboundMessage()`, guard AI job dispatch (`ProcessConversationMessage`) by requiring `$connection->status === 'connected'`, and in `MetaWebhookController`, preserve `paused` status without overwriting it back to `connected`.

## 3. Explicit administrative provider operations

- [x] 3.1 Implement safe disabled `unsubscribePhoneWebhook()` with truthful unsupported response and zero HTTP calls, `deregisterPhoneNumber()`, and `revokeAccessToken()` in `MetaCloudGateway` with truthful HTTP error reporting, confirmation requirements, and protection for system-user tokens (`META_SYSTEM_USER_TOKEN`).
- [x] 3.2 Expose explicit SuperAdmin endpoints in `SuperAdminController` (`unsubscribe-phone`, `deregister`, `revoke-token`) with required confirmation validation, and register routes in `routes/api.php`.
- [x] 3.3 Enforce shared WABA routing by exact `meta_phone_number_id`, replace unique constraint on `meta_waba_id` with index, and fail closed on ambiguous WABA-only and uninstall events.
- [x] 3.4 Enforce multi-connection routing isolation with explicit `connection_id` propagation and fail-closed resolution across `ProcessConversationMessage`, `SendWhatsAppMessage`, and `WhatsAppService`.
- [x] 3.5 Enforce exclusive token ownership across connections and OAuth provenance verification (`EAA` prefix) before token revocation.

## 4. Verification and regression testing

- [x] 4.1 Add executable regression tests in `MetaCloudGatewayTest.php` and `WhatsAppTransportFeatureTest.php` verifying zero API calls on disconnect, credential preservation, pause/resume AI suppression and inbox visibility, explicit provider administration with confirmation, system token protection, shared WABA routing, multi-connection isolation, and token provenance.
- [x] 4.2 Execute full PHPUnit test suite, multi-process PostgreSQL 16 concurrency suite, Node gateway tests, frontend build, and strict OpenSpec validation.
