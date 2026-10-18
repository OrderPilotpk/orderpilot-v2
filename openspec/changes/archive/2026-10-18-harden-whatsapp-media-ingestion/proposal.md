# Proposal

## Why

Inbound WhatsApp media handling currently suffers from unbounded Base64 decoding, absent magic-byte content verification, and slow synchronous provider downloads during webhook ingestion (Audit Findings F08 and F09 / Roadmap Stage 1D). Decoded media files are written without binary signature verification, and synchronous Meta Graph API downloads during webhook processing risk timeouts and duplicate webhook retry storms.

Hardening WhatsApp media ingestion with bounded payload limits, magic-byte content sniffing, safe private storage isolation, and bounded timeout handling ensures high media pipeline resilience, database performance, and prompt webhook acknowledgments.

## What Changes

- Enforce strict size bounds on raw Base64 media payloads prior to decoding (16MB for audio, 10MB for images, 25MB for documents), failing safely on oversized inputs.
- Implement magic-byte content sniffing for inbound media: verify valid binary signatures for audio (Ogg/Opus, MP3, WAV, AAC, M4A, AMR), images (JPEG, PNG, GIF, WebP), and documents (PDF), and reject executable or script signatures (`MZ`, `ELF`, PHP, scripts).
- Sanitize storage paths and use deterministic opaque file identifiers to eliminate directory traversal risks in private storage (`storage/app/private/whatsapp_media/{business_id}/`).
- Support on-demand disk audio loading in `NativeChatbotEngine` so AI voice note processing succeeds transparently when `audio_base64` is purged or omitted from database metadata.
- Bound media downloads in `MetaCloudGateway` and `MetaWebhookController` with strict timeouts, handling download failures gracefully without blocking webhook acknowledgments or triggering Meta retry storms.

## Capabilities

### New Capabilities
- `whatsapp-media-safety`: Bounded decoding, magic-byte signature validation, opaque private storage isolation, and resilient ingestion for inbound WhatsApp media.

### Modified Capabilities
*(None - existing spec-level capabilities remain intact)*

## Impact

- `backend/app/Services/GatewayEventProcessor.php`: Bounded Base64 decode, magic-byte content sniffing, sanitized filename generation.
- `backend/app/Domain/WhatsApp/Services/MetaCloudGateway.php`: Bounded timeouts and response size limits for media downloads.
- `backend/app/Http/Controllers/Api/V1/MetaWebhookController.php`: Resilient media download error handling with prompt webhook HTTP 200 responses.
- `backend/app/Domain/AI/Services/NativeChatbotEngine.php`: On-demand private file audio resolution fallback.
- `backend/tests/Feature/WhatsAppMediaIngestionTest.php`: Regression tests verifying size bounds, content sniffing, traversal safety, and prompt ACKs.
