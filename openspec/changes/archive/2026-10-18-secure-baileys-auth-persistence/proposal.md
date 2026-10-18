# Proposal

## Why

Baileys multi-file authentication state currently writes sensitive cryptographic private keys, noise keys, registration identities, and pre-keys in plaintext JSON directly to disk (`sessionManager.ts`). A compromise of host disk backups or unauthorized local filesystem access exposes active WhatsApp sessions and cryptographic credentials (Audit Finding F05 / Roadmap Stage 1C).

Hardening Baileys authentication persistence with application-layer authenticated encryption (AES-256-GCM) ensures zero plaintext credential leakage on disk while guaranteeing seamless, non-destructive migration of existing plaintext sessions.

## What Changes

- Introduce an encrypted multi-file auth state adapter (`useEncryptedMultiFileAuthState`) wrapping Baileys file read/write operations with AES-256-GCM authenticated encryption.
- Encrypt all credential writes (`creds.json`, `app-state-sync-key-*.json`, `pre-key-*.json`, `sender-key-*.json`, `session-*.json`) using unique 12-byte initialization vectors and 16-byte authentication tags with format prefix `OPENC1:`.
- Ensure non-destructive backward compatibility: transparently parse legacy plaintext JSON files on startup and upgrade them to encrypted persistence on write.
- Fail closed without crashing or corrupting data when encountering corrupted ciphertext or authentication tag validation errors.
- Derive a 256-bit encryption key deterministically via SHA-256 from `GATEWAY_SESSION_SECRET` or fallback `GATEWAY_SECRET`.

## Capabilities

### New Capabilities
- `baileys-auth-security`: Application-layer authenticated encryption at rest and seamless migration for Baileys session authentication credentials.

### Modified Capabilities
*(None - existing spec-level capabilities remain intact)*

## Impact

- `backend/whatsapp-gateway/src/encryptedAuthState.ts`: New module providing `useEncryptedMultiFileAuthState` and cryptographic primitives.
- `backend/whatsapp-gateway/src/sessionManager.ts`: Swapped from Baileys default `useMultiFileAuthState` to `useEncryptedMultiFileAuthState`.
- `backend/whatsapp-gateway/test/encryptedAuthState.test.ts`: Dedicated test suite verifying encryption at rest, plaintext migration, corrupt data handling, and restart resilience.
- Zero database migrations, zero external API changes, zero breaking changes to existing active WhatsApp connections.
