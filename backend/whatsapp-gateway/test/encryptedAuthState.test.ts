import assert from 'assert';
import fs from 'fs';
import path from 'path';
import {
  deriveEncryptionKey,
  encryptPayload,
  decryptPayload,
  useEncryptedMultiFileAuthState,
  migratePlaintextSessionFolder,
  ENCRYPTED_PREFIX,
} from '../src/encryptedAuthState';

async function runTests() {
  console.log('Running Encrypted Auth State Tests...');

  const tempBaseDir = path.resolve(__dirname, '../sessions_test_auth_' + Date.now());
  fs.mkdirSync(tempBaseDir, { recursive: true });

  const testSecret = 'super-secret-gateway-encryption-key-for-testing-12345';
  const derivedKey = deriveEncryptionKey(testSecret);

  try {
    // =========================================================================
    // 1. Key Derivation & Validation
    // =========================================================================
    assert.strictEqual(derivedKey.length, 32, 'Derived key must be exactly 32 bytes (256-bit)');
    const key2 = deriveEncryptionKey(testSecret);
    assert.strictEqual(derivedKey.toString('hex'), key2.toString('hex'), 'Key derivation must be deterministic');

    assert.throws(
      () => deriveEncryptionKey(''),
      /Secret must be at least 16 characters/,
      'Must reject empty secret'
    );
    assert.throws(
      () => deriveEncryptionKey('short-key-123'),
      /Secret must be at least 16 characters/,
      'Must reject secret with insufficient entropy (< 16 chars)'
    );
    console.log('✓ 1. Key derivation is deterministic and validates input');

    // =========================================================================
    // 2. Cryptographic Roundtrip & Authenticated Encryption Integrity
    // =========================================================================
    const samplePlaintext = JSON.stringify({
      creds: {
        registrationId: 987654,
        noiseKey: { private: 'deadbeef01020304', public: 'cafebabe05060708' },
        pairingEphemeralKeyPair: { private: 'private_key_xyz', public: 'public_key_abc' },
        accountSettings: { unarchiveChats: false },
      },
    });

    const encrypted = encryptPayload(samplePlaintext, derivedKey);
    assert.ok(encrypted.startsWith(ENCRYPTED_PREFIX), 'Encrypted output must start with OPENC1: prefix');
    assert.strictEqual(encrypted.includes('registrationId'), false, 'Plaintext keys must not appear in encrypted payload');
    assert.strictEqual(encrypted.includes('deadbeef'), false, 'Private keys must not appear in encrypted payload');

    const decrypted = decryptPayload(encrypted, derivedKey);
    assert.strictEqual(decrypted, samplePlaintext, 'Decrypted plaintext must match original payload exactly');

    // IV randomness: two encryptions of identical plaintext must produce different ciphertexts
    const encrypted2 = encryptPayload(samplePlaintext, derivedKey);
    assert.notStrictEqual(encrypted, encrypted2, 'Two encryptions must have different random IVs and distinct ciphertexts');

    // Tamper detection: modifying ciphertext or tag must cause decryption to fail
    const parts = encrypted.slice(ENCRYPTED_PREFIX.length).split(':');
    const tamperedCiphertext = parts[2].slice(0, -1) + (parts[2].endsWith('a') ? 'b' : 'a');
    const tamperedPayload = `${ENCRYPTED_PREFIX}${parts[0]}:${parts[1]}:${tamperedCiphertext}`;
    assert.throws(
      () => decryptPayload(tamperedPayload, derivedKey),
      /unable to authenticate|Unsupported state/i,
      'Tampered ciphertext must fail authentication'
    );

    // Wrong key rejection
    const wrongKey = deriveEncryptionKey('different-secret-key-999');
    assert.throws(
      () => decryptPayload(encrypted, wrongKey),
      /unable to authenticate|Unsupported state/i,
      'Decrypting with wrong key must fail authentication'
    );
    console.log('✓ 2. AES-256-GCM encryption roundtrip, IV randomness, and tamper detection verified');

    // =========================================================================
    // 3. Encrypted MultiFileAuthState at Rest
    // =========================================================================
    const sessionDir = path.join(tempBaseDir, 'session_encrypted_1');
    const authState = await useEncryptedMultiFileAuthState(sessionDir, testSecret);

    assert.ok(authState.state.creds, 'Must initialize creds');
    assert.ok(authState.state.creds.registrationId, 'Must have a registration ID');

    // Save creds to disk
    await authState.saveCreds();

    const credsPath = path.join(sessionDir, 'creds.json');
    assert.ok(fs.existsSync(credsPath), 'creds.json must exist on disk');

    const credsFileContent = fs.readFileSync(credsPath, 'utf8');
    assert.ok(credsFileContent.startsWith(ENCRYPTED_PREFIX), 'creds.json must be encrypted with OPENC1: header');
    assert.strictEqual(credsFileContent.includes('registrationId'), false, 'creds.json must not leak plaintext keys');

    // Save a key
    await authState.state.keys.set({
      'pre-key': {
        '1': {
          public: Buffer.from('public_key_bytes_123'),
          private: Buffer.from('private_key_bytes_456'),
        },
      },
    });

    const preKeyPath = path.join(sessionDir, 'pre-key-1.json');
    assert.ok(fs.existsSync(preKeyPath), 'pre-key-1.json must exist on disk');
    const preKeyContent = fs.readFileSync(preKeyPath, 'utf8');
    assert.ok(preKeyContent.startsWith(ENCRYPTED_PREFIX), 'pre-key-1.json must be encrypted with OPENC1: header');
    assert.strictEqual(preKeyContent.includes('private_key_bytes'), false, 'pre-key-1.json must not leak private keys');

    // Retrieve the key
    const retrievedKeys = await authState.state.keys.get('pre-key', ['1']);
    assert.ok(retrievedKeys['1'], 'Must retrieve key 1');
    assert.strictEqual(retrievedKeys['1']!.public.toString(), 'public_key_bytes_123');
    console.log('✓ 3. useEncryptedMultiFileAuthState persists creds and keys encrypted at rest');

    // =========================================================================
    // 4. Session Persistence & Restart Cleanly from Encrypted Disk
    // =========================================================================
    const originalRegId = authState.state.creds.registrationId;
    // Re-initialize session from same disk path
    const reloadedAuthState = await useEncryptedMultiFileAuthState(sessionDir, testSecret);
    assert.strictEqual(
      reloadedAuthState.state.creds.registrationId,
      originalRegId,
      'Reloaded registration ID must match across gateway restart'
    );

    const reloadedKeys = await reloadedAuthState.state.keys.get('pre-key', ['1']);
    assert.ok(reloadedKeys['1'], 'Reloaded pre-key must exist');
    assert.strictEqual(reloadedKeys['1']!.public.toString(), 'public_key_bytes_123');
    console.log('✓ 4. Restarting from encrypted files restores state cleanly and identically');

    // =========================================================================
    // 5. Non-Destructive Plaintext Migration
    // =========================================================================
    const legacySessionDir = path.join(tempBaseDir, 'session_legacy_plaintext');
    fs.mkdirSync(legacySessionDir, { recursive: true });

    // Write a mock legacy plaintext creds.json and prekey
    const legacyCreds = {
      registrationId: 11223344,
      noiseKey: {
        private: { type: 'Buffer', data: [1, 2, 3, 4] },
        public: { type: 'Buffer', data: [5, 6, 7, 8] },
      },
      pairingEphemeralKeyPair: {
        private: { type: 'Buffer', data: [9, 10] },
        public: { type: 'Buffer', data: [11, 12] },
      },
      advSecretKey: 'mock_adv_secret_key',
      processedHistoryMessages: [],
    };
    fs.writeFileSync(path.join(legacySessionDir, 'creds.json'), JSON.stringify(legacyCreds), 'utf8');

    const legacyPreKey = {
      public: { type: 'Buffer', data: [20, 21, 22] },
      private: { type: 'Buffer', data: [30, 31, 32] },
    };
    fs.writeFileSync(path.join(legacySessionDir, 'pre-key-99.json'), JSON.stringify(legacyPreKey), 'utf8');

    // Open legacy session with useEncryptedMultiFileAuthState
    const migratedState = await useEncryptedMultiFileAuthState(legacySessionDir, testSecret);
    assert.strictEqual(
      migratedState.state.creds.registrationId,
      11223344,
      'Legacy plaintext creds must be parsed transparently on read'
    );
    assert.strictEqual(
      (migratedState.state.creds as any).advSecretKey,
      'mock_adv_secret_key',
      'Legacy plaintext fields preserved'
    );

    const retrievedLegacyKey = await migratedState.state.keys.get('pre-key', ['99']);
    assert.ok(retrievedLegacyKey['99'], 'Legacy pre-key must be retrieved');
    assert.deepStrictEqual(Buffer.from(retrievedLegacyKey['99']!.public), Buffer.from([20, 21, 22]));

    // Now saveCreds and modify keys -> must upgrade disk to encrypted!
    await migratedState.saveCreds();

    const upgradedCredsContent = fs.readFileSync(path.join(legacySessionDir, 'creds.json'), 'utf8');
    assert.ok(
      upgradedCredsContent.startsWith(ENCRYPTED_PREFIX),
      'Legacy creds.json must be upgraded to encrypted OPENC1: on save'
    );
    assert.strictEqual(
      upgradedCredsContent.includes('mock_adv_secret_key'),
      false,
      'Upgraded creds must no longer contain plaintext secrets'
    );
    console.log('✓ 5. Transparent legacy plaintext migration on read and automatic upgrade on write verified');

    // =========================================================================
    // 6. Fail-Closed on Corrupted Auth File Without Overwriting
    // =========================================================================
    const corruptSessionDir = path.join(tempBaseDir, 'session_corrupt');
    fs.mkdirSync(corruptSessionDir, { recursive: true });

    // Write a corrupted encrypted creds.json
    const corruptContent = `${ENCRYPTED_PREFIX}0102030405060708090a0b0c:11223344556677889900aabbccddeeff:badciphertext1234567890`;
    const corruptCredsPath = path.join(corruptSessionDir, 'creds.json');
    fs.writeFileSync(corruptCredsPath, corruptContent, 'utf8');

    let thrownError: any = null;
    try {
      await useEncryptedMultiFileAuthState(corruptSessionDir, testSecret);
    } catch (err: any) {
      thrownError = err;
    }
    assert.ok(thrownError, 'Must fail closed when encountering corrupted encrypted file');

    // Crucial safety invariant: corrupt file on disk MUST NOT be wiped or overwritten
    const contentAfterFailure = fs.readFileSync(corruptCredsPath, 'utf8');
    assert.strictEqual(
      contentAfterFailure,
      corruptContent,
      'Corrupt file on disk must be preserved intact for forensic inspection, not wiped'
    );
    console.log('✓ 6. Fail-closed on corrupted auth state with zero disk wiping verified');

    // =========================================================================
    // 7. migratePlaintextSessionFolder Helper
    // =========================================================================
    const batchDir = path.join(tempBaseDir, 'session_batch');
    fs.mkdirSync(batchDir, { recursive: true });
    fs.writeFileSync(path.join(batchDir, 'creds.json'), JSON.stringify({ a: 1 }), 'utf8');
    fs.writeFileSync(path.join(batchDir, 'pre-key-1.json'), JSON.stringify({ b: 2 }), 'utf8');

    const migrationResult = await migratePlaintextSessionFolder(batchDir, testSecret);
    assert.strictEqual(migrationResult.migratedFiles.length, 2);
    assert.ok(fs.readFileSync(path.join(batchDir, 'creds.json'), 'utf8').startsWith(ENCRYPTED_PREFIX));
    assert.ok(fs.readFileSync(path.join(batchDir, 'pre-key-1.json'), 'utf8').startsWith(ENCRYPTED_PREFIX));

    // Running again should skip already-encrypted files
    const secondPass = await migratePlaintextSessionFolder(batchDir, testSecret);
    assert.strictEqual(secondPass.migratedFiles.length, 0);
    assert.strictEqual(secondPass.skippedFiles.length, 2);
    console.log('✓ 7. migratePlaintextSessionFolder batch migrates and skips encrypted files');

    console.log('\nAll 7 Encrypted Auth State Test suites passed successfully!\n');
  } finally {
    // Cleanup temporary test directory
    try {
      fs.rmSync(tempBaseDir, { recursive: true, force: true });
    } catch {
      // Ignore cleanup error
    }
  }
}

runTests().catch((err) => {
  console.error('Encrypted Auth State Test Failure:', err);
  process.exit(1);
});
