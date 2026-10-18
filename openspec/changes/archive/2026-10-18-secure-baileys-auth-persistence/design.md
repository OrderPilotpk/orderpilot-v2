# Design

## Context

Baileys multi-file authentication state currently persists all session credentials, noise keys, account keys, and pre-keys in plaintext JSON files on the local filesystem. See `proposal.md` for motivation and severity context.

## Goals / Non-Goals

**Goals:**
- Provide application-layer authenticated encryption (AES-256-GCM) for all Baileys auth credentials at rest.
- Provide a drop-in replacement adapter `useEncryptedMultiFileAuthState(sessionPath, secret)` maintaining the exact contract required by Baileys `makeWASocket({ auth: state })`.
- Support seamless, transparent migration of legacy plaintext session files on read without breaking active sessions.
- Prevent file corruption during unexpected crashes using atomic temporary-file writes.
- Fail closed with explicit validation when encountering invalid authentication tags or mismatched keys.

**Non-Goals:**
- Encrypting non-secret diagnostic state (`tracked_outbound.json` or `outbound_ledger.json`).
- Implementing complex PKI or external KMS infrastructure; standard Node `crypto` using `GATEWAY_SESSION_SECRET` or `GATEWAY_SECRET` satisfies tenant isolation and deployment constraints.

## Decisions

### 1. Cryptographic Primitive and On-Disk Envelope
- **Decision**: Use AES-256-GCM authenticated encryption with a fresh 12-byte random initialization vector (IV) and a 16-byte authentication tag per file.
- **On-Disk Format**: `OPENC1:<iv_hex>:<authTag_hex>:<ciphertext_hex>`.
- **Rationale**:
  - GCM mode provides both confidentiality and tamper resistance (authenticated encryption).
  - The `OPENC1:` prefix eliminates ambiguity: files beginning with `OPENC1:` are definitively encrypted; files beginning with `{` or `[` are legacy plaintext JSON.
  - Alternatives considered: JSON envelope (`{"version": 1, "iv": "...", "tag": "...", "data": "..."}`). Rejected because string prefix requires zero intermediate JSON parsing, is smaller on disk, and cannot be confused with Baileys object payloads.

### 2. Key Derivation
- **Decision**: Derive a 32-byte (256-bit) encryption key from `GATEWAY_SESSION_SECRET || GATEWAY_SECRET` using `crypto.createHash('sha256').update(secret).digest()`.
- **Rationale**: SHA-256 uniformly maps any configured UTF-8 secret string to an exact 32-byte key. Node's standard `crypto` module is used with zero added external dependencies.

### 3. Non-Destructive Auto-Migration
- **Decision**: When `readData(file)` loads an on-disk file:
  1. If content starts with `OPENC1:`, extract IV, auth tag, and ciphertext, decrypt via AES-256-GCM, and parse JSON using Baileys `BufferJSON.reviver`.
  2. If content does not start with `OPENC1:`, parse directly with `JSON.parse(content, BufferJSON.reviver)`.
  3. When `writeData(data, file)` or `saveCreds()` is invoked, the data is serialized and written encrypted with a fresh IV.
- **Rationale**: Existing active connections can restart smoothly; credentials are automatically upgraded to encrypted persistence at rest without downtime or manual migration scripts.

### 4. Crash-Resistant Atomic Writes and Concurrency Locking
- **Decision**: All write operations write to a temporary file (`.${fixFileName(file)}.tmp_${Date.now()}_${random}`) in the session directory and atomically rename to the target file. File operations are serialized using per-file async locks.
- **Rationale**: Protects against zero-byte or corrupt files if the process is killed or crashes mid-write.

## Risks / Trade-offs

- **[Risk: Secret lost or changed in environment]** → Mitigation: If the key changes, decryption fails closed throwing an authentication error without wiping or modifying the existing encrypted files.
- **[Risk: Disk full or write permission failure]** → Mitigation: Atomic write to temp file ensures that if disk write fails, the existing valid credential file is not truncated.
- **[Risk: Concurrent access by multiple gateway instances]** → Mitigation: WhatsApp gateway runs as a single service instance per session; file locks serialize internal async operations.
