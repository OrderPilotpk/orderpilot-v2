# Design

## Context

Inbound WhatsApp media (voice notes, images, documents) enters through `GatewayEventProcessor` (Baileys/internal) and `MetaWebhookController` (Meta Cloud API). Currently, Base64 decoding has no pre-decode size bounds, content validation does not check binary magic bytes, and Meta media downloads happen synchronously inside the webhook request.

## Goals / Non-Goals

**Goals:**
- Enforce strict Base64 length bounds prior to decoding (16MB audio, 10MB images, 25MB documents).
- Implement robust binary magic-byte sniffing to validate media types and reject executables or scripts.
- Ensure sanitized, path-traversal-immune private file paths for all media attachments.
- Enable on-demand audio file reading in `NativeChatbotEngine` when `audio_base64` is omitted from database metadata.
- Bound Meta media download timeouts to ensure prompt webhook HTTP 200 responses.

**Non-Goals:**
- Transcoding or re-encoding media formats.
- External S3/Cloud Storage architectural refactoring.

## Decisions

### 1. Pre-Decode Size Bounds
- **Decision**: Validate raw Base64 string length before calling `base64_decode()`:
  - Audio: Max 16MB binary -> Max 22MB Base64.
  - Image: Max 10MB binary -> Max 14MB Base64.
  - Document: Max 25MB binary -> Max 34MB Base64.
- **Rationale**: Prevents memory spikes and DOS from maliciously large Base64 inputs before memory allocation.

### 2. Magic-Byte Content Sniffing
- **Decision**: Inspect the leading bytes of decoded binary data against allowed media signatures:
  - Audio: `OggS` (Ogg/Opus), `ID3` or `\xFF[\xFB\xF3\xF2]` (MP3), `RIFF....WAVE` (WAV), `ftyp` (M4A), `#!AMR` (AMR), `\xFF[\xF1\xF9]` (AAC).
  - Image: `\xFF\xD8\xFF` (JPEG), `\x89PNG\r\n\x1a\n` (PNG), `GIF87a`/`GIF89a` (GIF), `RIFF....WEBP` (WebP).
  - Document: `%PDF` (PDF).
  - Reject dangerous signatures: `MZ` (PE executable), `\x7fELF` (ELF binary), `<?php`, `<script`, `#!/bin` (scripts).
- **Rationale**: Prevents file extension spoofing and blocks executable/script uploads.

### 3. On-Demand Audio Loading in NativeChatbotEngine
- **Decision**: In `NativeChatbotEngine`, if `audio_base64` is empty in message metadata, check `voice_file_path` or `media_path` in private storage, read the binary on demand, and base64-encode for Gemini.
- **Rationale**: Eliminates the requirement that large Base64 strings remain permanently duplicated in database JSONB columns while ensuring voice note transcription and understanding works flawlessly.

### 4. Bounded Meta Download Timeouts & Resilient Webhook Ingress
- **Decision**: Bound `MetaCloudGateway::downloadMedia` URL lookup to 5s and binary fetch to 8s. In `MetaWebhookController`, catch download errors or timeouts, record `media_status = download_failed`, and return HTTP 200 OK promptly.
- **Rationale**: Prevents webhook timeouts and duplicate webhook retries from Meta.

## Risks / Trade-offs

- **[Risk: Legitimate unusual audio codec rejected]** → Mitigation: Whitelist all major container formats supported by WhatsApp and Android/iOS voice recorders.
- **[Risk: Missing voice file on disk]** → Mitigation: Fail closed gracefully with descriptive error rather than crashing the AI engine.
