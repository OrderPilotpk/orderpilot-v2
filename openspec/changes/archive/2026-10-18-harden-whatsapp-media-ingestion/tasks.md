# Tasks

## 1. Gateway Media Validation and Sniffing

- [x] 1.1 Implement bounded Base64 decoding, magic-byte content sniffing, and sanitized filename generation in `GatewayEventProcessor.php`.
- [x] 1.2 Implement on-demand voice file loading from private storage in `NativeChatbotEngine.php` when `audio_base64` is missing from database metadata.

## 2. Meta Ingress Media Hardening

- [x] 2.1 Update `MetaCloudGateway.php` `downloadMedia` with bounded timeouts (5s lookup, 8s fetch) and binary size checks.
- [x] 2.2 Update `MetaWebhookController.php` to handle media download failures gracefully with prompt HTTP 200 responses.

## 3. Regression Testing and Verification

- [x] 3.1 Create test suite in `backend/tests/Feature/WhatsAppMediaIngestionTest.php` covering bounded size limits, magic byte validation, executable rejection, on-demand audio fallback, and prompt webhook ACKs.
- [x] 3.2 Run full test suite across gateway and Laravel to verify zero regressions.
