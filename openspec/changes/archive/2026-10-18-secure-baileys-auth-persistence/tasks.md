# Tasks

## 1. Encrypted Auth State Adapter

- [x] 1.1 Implement `useEncryptedMultiFileAuthState` in `backend/whatsapp-gateway/src/encryptedAuthState.ts` with AES-256-GCM encryption, authenticated `OPENC1:` header prefix, deterministic key derivation, and atomic temp-file write/rename.
- [x] 1.2 Implement transparent backward-compatible parsing of legacy plaintext JSON session files on read with automatic upgrade to encrypted format on write.
- [x] 1.3 Implement fail-closed verification on corrupted ciphertext, invalid authentication tags, or mismatched keys without data loss.

## 2. Session Manager Integration

- [x] 2.1 Integrate `useEncryptedMultiFileAuthState` in `backend/whatsapp-gateway/src/sessionManager.ts`, passing the derived gateway secret.
- [x] 2.2 Wire gateway secret resolution in `backend/whatsapp-gateway/src/index.ts` to support `GATEWAY_SESSION_SECRET` with fallback to `GATEWAY_SECRET`.

## 3. Verification & Regression Testing

- [x] 3.1 Create test suite in `backend/whatsapp-gateway/test/encryptedAuthState.test.ts` verifying encryption at rest, plaintext migration, restart persistence, and corrupted tag rejection, asserting all tests pass with `npm test`.
- [x] 3.2 Run gateway build (`npm run build`) and Laravel feature suites (`MetaCloudGatewayTest`, `WhatsAppTransportFeatureTest`, `WhatsAppOutboundIdempotencyTest`) to verify zero regressions.
