# whatsapp-media-safety Specification

## Purpose
Provides bounded decoding, binary magic-byte content validation, private storage isolation, and prompt webhook acknowledgment for inbound WhatsApp media.

## Requirements

### Requirement: Bounded Media Payload Decoding
The system SHALL enforce strict upper limits on inbound Base64 media payloads prior to decoding (16MB binary for audio, 10MB binary for images, 25MB binary for documents), rejecting oversized payloads without memory exhaustion.

#### Scenario: Inbound audio within size limit
- **WHEN** an inbound audio message has a Base64 payload within the 16MB decoded limit
- **THEN** the system decodes and persists the audio file to private storage.

#### Scenario: Oversized inbound payload rejected
- **WHEN** an inbound media payload exceeds the permitted Base64 length limit
- **THEN** the system skips decoding, logs a warning, and records a media size error in message metadata.

### Requirement: Magic-Byte Content Sniffing and Executable Rejection
The system SHALL inspect the initial bytes of decoded media payloads to verify expected binary signatures and reject executables or script content.

#### Scenario: Valid audio binary signature
- **WHEN** decoded audio bytes match standard audio signatures (such as Ogg, MP3, WAV, AAC, M4A, or AMR)
- **THEN** the media file is accepted and written to private storage.

#### Scenario: Spoofed executable or script rejected
- **WHEN** a media payload contains executable magic bytes (such as MZ or ELF) or script tags
- **THEN** the system rejects the file, prevents disk persistence, and marks the media invalid in metadata.

### Requirement: Private Storage Isolation and Path Traversal Immunity
The system SHALL store inbound WhatsApp media files in tenant-isolated private disk storage using sanitized, opaque filenames without path traversal vulnerability.

#### Scenario: Inbound media file path sanitization
- **WHEN** media is persisted for a business and message
- **THEN** the stored file path is strictly located within `storage/app/private/whatsapp_media/{business_id}/` using a sanitized filename with no relative directory traversal tokens.

### Requirement: Resilient Webhook Processing and Prompt Acknowledgment
The system SHALL acknowledge inbound Meta webhooks promptly with HTTP 200 OK within bounded timeouts, even when external provider media downloads fail or time out.

#### Scenario: Meta media download timeout does not block webhook ACK
- **WHEN** a Meta webhook arrives with a media ID and the provider download times out or fails
- **THEN** the webhook returns HTTP 200 OK promptly
- **AND** the inbound message is persisted with media download failure details recorded.
