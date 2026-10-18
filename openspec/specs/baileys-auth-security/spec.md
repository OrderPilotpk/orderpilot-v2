# baileys-auth-security Specification

## Purpose
Provides application-layer authenticated encryption (AES-256-GCM) at rest for Baileys session authentication state and cryptographic credentials, with zero plaintext leakage and non-destructive migration of existing sessions.

## Requirements

### Requirement: Encrypted Auth State at Rest
The gateway SHALL persist all Baileys authentication credential files and cryptographic keys to disk using AES-256-GCM authenticated encryption with a distinct initialization vector and authentication tag per file.

#### Scenario: Write credentials encrypted
- **WHEN** Baileys saves session credentials or cryptographic keys to disk
- **THEN** the on-disk file begins with the authenticated prefix `OPENC1:` followed by hex-encoded IV, auth tag, and ciphertext
- **AND** zero plaintext private keys, noise keys, or session secrets appear in on-disk storage.

### Requirement: Non-Destructive Plaintext Migration
The gateway SHALL transparently read legacy unencrypted JSON session files on startup and automatically upgrade them to encrypted persistence upon subsequent save operations without invalidating active sessions.

#### Scenario: Startup with legacy plaintext session
- **WHEN** the gateway initializes a session containing unencrypted JSON credential files
- **THEN** the auth state adapter transparently parses the legacy JSON credentials
- **AND** the session connects successfully without error
- **AND** subsequent credential saves write encrypted files.

### Requirement: Tamper Detection and Fail-Closed Decryption
The gateway SHALL verify authentication tags during decryption and fail closed safely upon encountering corrupted ciphertext, invalid tags, or incorrect encryption keys without destroying existing on-disk files.

#### Scenario: Corrupted ciphertext or wrong key
- **WHEN** an encrypted credential file has corrupted ciphertext or an invalid authentication tag
- **THEN** decryption throws a descriptive verification error
- **AND** the system does not overwrite or wipe the corrupted on-disk file.

### Requirement: Deterministic Key Derivation
The gateway SHALL derive an authenticated 256-bit AES-256-GCM encryption key deterministically from configured gateway secrets, requiring a secret to be configured for session persistence.

#### Scenario: Valid gateway secret configured
- **WHEN** the gateway initializes with `GATEWAY_SESSION_SECRET` or `GATEWAY_SECRET` configured
- **THEN** a 256-bit encryption key is deterministically derived via SHA-256 for all session encryption operations.
