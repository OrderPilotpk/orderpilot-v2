import assert from 'assert';
import fs from 'fs';
import path from 'path';
import http from 'http';
import { validateSessionId, isDirectPersonJid } from '../src/jidUtils';
import { WebhookDispatcher, GatewayEvent } from '../src/webhook';

async function runTests() {
  console.log('Running Node Gateway Hardening Tests...');

  // =========================================================================
  // 1. Session ID Path Traversal Protection
  // =========================================================================
  const baseDir = path.resolve(__dirname, '../sessions');
  const validSessions = ['business_1', 'business-tenant-99', 'sess_abc123'];
  for (const s of validSessions) {
    assert.strictEqual(validateSessionId(s, baseDir), s, `Valid session ID '${s}' should pass`);
  }

  const invalidSessions = [
    '../evil',
    '..\\evil',
    '/etc/passwd',
    'C:\\Windows\\System32',
    'bad/path',
    'bad\\path',
    'session.with.dots/../../evil',
    '',
    '   ',
    'a'.repeat(129),
  ];

  for (const s of invalidSessions) {
    assert.throws(
      () => validateSessionId(s, baseDir),
      /Invalid sessionId|Malformed sessionId|Session directory traversal blocked/,
      `Session ID traversal '${s}' should be blocked`
    );
  }
  console.log('✓ [Point 21] Session ID path traversal & format validation passed');

  // =========================================================================
  // 2. Direct Person JID Strict Allowlist (Point 17)
  // =========================================================================
  assert.strictEqual(isDirectPersonJid('923001234567@s.whatsapp.net'), true);
  assert.strictEqual(isDirectPersonJid('109070744862758@lid'), true);
  assert.strictEqual(isDirectPersonJid('923001234567:12@s.whatsapp.net'), true);
  assert.strictEqual(isDirectPersonJid('109070744862758:3@lid'), true);

  // Rejected by allowlist:
  assert.strictEqual(isDirectPersonJid('1203630248234@newsletter'), false);
  assert.strictEqual(isDirectPersonJid('1203630248234-16234@g.us'), false);
  assert.strictEqual(isDirectPersonJid('status@broadcast'), false);
  assert.strictEqual(isDirectPersonJid('all@broadcast'), false);
  assert.strictEqual(isDirectPersonJid('random@hosted'), false);
  assert.strictEqual(isDirectPersonJid('unknown@temp'), false);
  assert.strictEqual(isDirectPersonJid('abc_non_digits@s.whatsapp.net'), false);
  assert.strictEqual(isDirectPersonJid(''), false);
  assert.strictEqual(isDirectPersonJid(null), false);
  assert.strictEqual(isDirectPersonJid(undefined), false);
  console.log('✓ [Point 17] Strict Direct-Person JID allowlist verified');

  // =========================================================================
  // 3. Durable Outbox Tests (Point 4: A, B, C, D, E)
  // =========================================================================
  const testOutboxDir = path.resolve(__dirname, '../sessions_test_outbox');
  if (fs.existsSync(testOutboxDir)) {
    fs.rmSync(testOutboxDir, { recursive: true, force: true });
  }

  // Setup Mock HTTP Server to simulate backend failures and later recovery
  let serverShouldFail = true;
  let receivedEvents: any[] = [];
  const serverPort = 9876;
  const server = http.createServer((req, res) => {
    let body = '';
    req.on('data', (chunk) => { body += chunk; });
    req.on('end', () => {
      const parsed = JSON.parse(body || '{}');
      receivedEvents.push(parsed);
      if (serverShouldFail) {
        res.writeHead(500, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ status: 'error', message: 'Backend unavailable' }));
      } else {
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ status: 'success', event_id: parsed.event_id }));
      }
    });
  });

  await new Promise<void>((resolve) => server.listen(serverPort, resolve));

  try {
    const webhookUrl = `http://127.0.0.1:${serverPort}/webhook`;
    const dispatcher = new WebhookDispatcher(webhookUrl, 'test-secret', testOutboxDir);

    // Test A & B: Dispatch event while backend is failing -> Event saved, not deleted after failure
    const dispatchResult = await dispatcher.dispatch('message.received', 'sess_test_1', { text: 'Hello' });
    const initialEventId = dispatchResult.eventId;
    assert.ok(initialEventId.startsWith('evt_'), 'Event ID generated');

    const outboxFilesAfterFail = fs.readdirSync(testOutboxDir).filter((f) => f.endsWith('.json'));
    assert.strictEqual(outboxFilesAfterFail.length, 1, 'Event file must remain on disk after delivery failure');

    const persistedEvent: GatewayEvent = JSON.parse(
      fs.readFileSync(path.join(testOutboxDir, outboxFilesAfterFail[0]), 'utf-8')
    );
    assert.strictEqual(persistedEvent.event_id, initialEventId, 'Persisted event preserves SAME event_id');
    assert.strictEqual(persistedEvent.retry_count, 1, 'Retry count incremented to 1');
    assert.ok(persistedEvent.next_attempt_at, 'next_attempt_at persisted');
    console.log('✓ [Point 4 A & B] Dispatch failure persists event to outbox with next_attempt_at');

    // Test E: Restart preserves pending event
    dispatcher.cleanup();
    const dispatcherAfterRestart = new WebhookDispatcher(webhookUrl, 'test-secret', testOutboxDir);
    const filesAfterRestart = fs.readdirSync(testOutboxDir).filter((f) => f.endsWith('.json'));
    assert.strictEqual(filesAfterRestart.length, 1, 'Pending event survives process restart');
    console.log('✓ [Point 4 E] Process restart preserves pending event on disk');

    // Test C & D: Backend recovers, sweepOutbox delivers same event_id and deletes file on ACK
    serverShouldFail = false; // Backend recovers
    // Fast-forward next_attempt_at to now for sweep
    const filePath = path.join(testOutboxDir, filesAfterRestart[0]);
    const eventToSweep: GatewayEvent = JSON.parse(fs.readFileSync(filePath, 'utf-8'));
    eventToSweep.next_attempt_at = new Date(Date.now() - 1000).toISOString();
    fs.writeFileSync(filePath, JSON.stringify(eventToSweep, null, 2), 'utf-8');

    const sweptCount = await dispatcherAfterRestart.sweepOutbox();
    assert.strictEqual(sweptCount, 1, 'Sweep delivered 1 pending event');

    const lastDeliveredEvent = receivedEvents[receivedEvents.length - 1];
    assert.strictEqual(lastDeliveredEvent.event_id, initialEventId, 'Recovered event preserved exact SAME event_id');

    const remainingFiles = fs.readdirSync(testOutboxDir).filter((f) => f.endsWith('.json'));
    assert.strictEqual(remainingFiles.length, 0, 'Event removed from outbox only after 2xx ACK');
    console.log('✓ [Point 4 C & D] Backend recovery delivered exact same event_id and unlinked file upon 2xx ACK');

    dispatcherAfterRestart.cleanup();

    // =========================================================================
    // 4. Observable Disk Write Failure & Durability Loss Signaling (F06)
    // =========================================================================
    // Use an unwritable / invalid outbox directory path
    const unwritableDir = path.resolve(__dirname, '../non_existent_drive_or_bad_path/invalid_outbox_\0_null');
    const unwritableDispatcher = new WebhookDispatcher(webhookUrl, 'test-secret', unwritableDir);
    const failPersistResult = await unwritableDispatcher.dispatch('message.received', 'sess_test_1', { text: 'Test' });

    assert.strictEqual(failPersistResult.persisted, false, 'Dispatch must report persisted: false when disk write fails');
    assert.ok(failPersistResult.persistenceError, 'persistenceError must capture error description');

    const degradedHealth = unwritableDispatcher.getOutboxHealth();
    assert.strictEqual(degradedHealth.healthy, false, 'Outbox health must be marked degraded after durability loss');
    assert.strictEqual(degradedHealth.durabilityLossCount, 1, 'durabilityLossCount must record failure');
    unwritableDispatcher.cleanup();
    console.log('✓ [F06 - Point 1] Disk write failure is observable and signals durability loss');

    // =========================================================================
    // 5. Payload Bounding Against Disk Quota Exhaustion (F06)
    // =========================================================================
    serverShouldFail = true;
    const boundedDispatcher = new WebhookDispatcher(webhookUrl, 'test-secret', testOutboxDir);
    const hugeMediaBase64 = 'A'.repeat(500 * 1024); // 500 KB base64
    const boundedResult = await boundedDispatcher.dispatch('message.received', 'sess_test_1', {
      whatsapp_message_id: 'wamid_huge_123',
      from_phone: '923001234567',
      audio: {
        mimetype: 'audio/ogg',
        base64: hugeMediaBase64,
      },
    });

    assert.strictEqual(boundedResult.persisted, true, 'Bounded event persisted to disk');
    const outboxFiles = fs.readdirSync(testOutboxDir).filter((f) => f.endsWith('.json') && !f.includes('.tmp_'));
    assert.ok(outboxFiles.length >= 1, 'Event file exists in outbox');

    const savedEventContent = fs.readFileSync(path.join(testOutboxDir, outboxFiles[0]), 'utf-8');
    const parsedSavedEvent = JSON.parse(savedEventContent);
    assert.strictEqual(parsedSavedEvent.payload.whatsapp_message_id, 'wamid_huge_123', 'Envelope metadata preserved');
    assert.strictEqual(parsedSavedEvent.payload.audio.mimetype, 'audio/ogg', 'Media mimetype preserved');
    assert.ok(parsedSavedEvent.payload.audio.base64.length < 300 * 1024, 'Base64 string was bounded below 300KB');
    assert.ok(parsedSavedEvent.payload.audio.base64.includes('[truncated_for_outbox_durability]'), 'Carries truncation indicator');
    console.log('✓ [F06 - Point 2] Oversized payload bounded and truncated for outbox persistence');

    // =========================================================================
    // 6. Stale Temporary File Garbage Collection (F06)
    // =========================================================================
    const staleTmpFile = path.join(testOutboxDir, 'evt_stale_abandoned.tmp_123456789_abcd');
    fs.writeFileSync(staleTmpFile, 'abandoned temp file content', 'utf-8');
    // Set modification time to 10 minutes ago
    const tenMinutesAgo = new Date(Date.now() - 600000);
    fs.utimesSync(staleTmpFile, tenMinutesAgo, tenMinutesAgo);

    assert.ok(fs.existsSync(staleTmpFile), 'Stale temp file created');
    await boundedDispatcher.sweepOutbox();
    assert.strictEqual(fs.existsSync(staleTmpFile), false, 'Stale temp file pruned during outbox sweep');
    console.log('✓ [F06 - Point 3] Abandoned stale .tmp_* files pruned during outbox sweep');

    // =========================================================================
    // 7. Outbox Health Telemetry & Status Reporting (F06)
    // =========================================================================
    const health = boundedDispatcher.getOutboxHealth();
    assert.strictEqual(typeof health.healthy, 'boolean', 'Health status is boolean');
    assert.strictEqual(typeof health.pendingCount, 'number', 'Pending count is number');
    assert.strictEqual(health.durabilityLossCount, 0, 'Zero durability loss on healthy outbox');
    boundedDispatcher.cleanup();
    console.log('✓ [F06 - Point 4] Outbox health reporting verified');
  } finally {
    await new Promise<void>((resolve) => server.close(() => resolve()));
    if (fs.existsSync(testOutboxDir)) {
      fs.rmSync(testOutboxDir, { recursive: true, force: true });
    }
  }

  console.log('ALL NODE GATEWAY HARDENING TESTS PASSED SUCCESSFULLY! ✓');
}

runTests().catch((err) => {
  console.error('Node Test Failure:', err);
  process.exit(1);
});
