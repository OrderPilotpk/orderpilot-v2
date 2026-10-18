import assert from 'assert';
import fs from 'fs';
import path from 'path';
import { OutboundSendLedger } from '../src/outboundLedger';

async function runTests() {
  console.log('Running OutboundSendLedger Tests...');

  const tempDir = path.resolve(__dirname, '../sessions_test_' + Date.now());
  fs.mkdirSync(tempDir, { recursive: true });

  const sessionId = 'test_session_1';
  const sessionDir = path.join(tempDir, sessionId);
  fs.mkdirSync(sessionDir, { recursive: true });

  try {
    const ledger = new OutboundSendLedger(tempDir);

    // =========================================================================
    // 1. Initial claim: first claim is granted in 'sending' state
    // =========================================================================
    const claim1 = await ledger.claim(sessionId, 'client_msg_100', '923001234567@s.whatsapp.net', 'Hello 100');
    assert.strictEqual(claim1.granted, true);
    assert.strictEqual(claim1.status, 'sending');
    assert.ok(claim1.claimToken, 'Claim token must be generated');

    // Verify written to disk BEFORE completion
    const ledgerPath = path.join(sessionDir, 'outbound_ledger.json');
    assert.ok(fs.existsSync(ledgerPath), 'Ledger file must exist on disk after claim');
    const diskData1 = JSON.parse(fs.readFileSync(ledgerPath, 'utf8'));
    assert.strictEqual(diskData1['client_msg_100']?.status, 'sending');
    console.log('✓ 1. Initial claim granted and persisted to disk before socket send');

    // =========================================================================
    // 2. Synchronous in-process claim serialization for concurrent requests
    // =========================================================================
    const claim2 = await ledger.claim(sessionId, 'client_msg_100', '923001234567@s.whatsapp.net', 'Hello 100');
    assert.strictEqual(claim2.granted, false);
    assert.strictEqual(claim2.status, 'sending');
    assert.strictEqual(claim2.reason, 'send_in_progress');
    console.log('✓ 2. Concurrent claim blocked while previous claim is actively sending');

    // =========================================================================
    // 3. Mark sent: records provider message ID and updates disk
    // =========================================================================
    await ledger.markSent(sessionId, 'client_msg_100', 'BAE5_PROVIDER_MSG_999');
    const diskData2 = JSON.parse(fs.readFileSync(ledgerPath, 'utf8'));
    assert.strictEqual(diskData2['client_msg_100']?.status, 'sent');
    assert.strictEqual(diskData2['client_msg_100']?.providerMessageId, 'BAE5_PROVIDER_MSG_999');

    // Subsequent claim returns existing sent outcome
    const claim3 = await ledger.claim(sessionId, 'client_msg_100', '923001234567@s.whatsapp.net', 'Hello 100');
    assert.strictEqual(claim3.granted, false);
    assert.strictEqual(claim3.status, 'sent');
    assert.strictEqual(claim3.providerMessageId, 'BAE5_PROVIDER_MSG_999');
    console.log('✓ 3. Mark sent records provider ID and subsequent claims return cached sent result');

    // =========================================================================
    // 4. Crash Recovery: 'sending' entries recover as 'uncertain' on startup
    // =========================================================================
    // Inject a simulated crashed in-flight entry into the disk file
    diskData2['client_msg_crashed_1'] = {
      sessionId,
      clientMessageId: 'client_msg_crashed_1',
      recipient: '923009998877@s.whatsapp.net',
      status: 'sending',
      claimToken: 'token_crashed',
      createdAt: Date.now() - 60000, // 60s ago
      updatedAt: Date.now() - 60000,
    };
    fs.writeFileSync(ledgerPath, JSON.stringify(diskData2, null, 2), 'utf8');

    // Create a new ledger instance simulating process restart
    const restartedLedger = new OutboundSendLedger(tempDir);
    await restartedLedger.load(sessionId);

    // Verify crashed entry recovered as 'uncertain'
    const crashedClaim = await restartedLedger.claim(sessionId, 'client_msg_crashed_1', '923009998877@s.whatsapp.net', 'Hello');
    assert.strictEqual(crashedClaim.granted, false);
    assert.strictEqual(crashedClaim.status, 'uncertain');
    assert.strictEqual(crashedClaim.reason, 'crash_recovery_uncertain');
    console.log('✓ 4. Process crash recovery marks interrupted sending entries as uncertain and blocks resend');

    // =========================================================================
    // 5. Status Reconciliation: Webhook/socket status reconciles uncertain to sent
    // =========================================================================
    await restartedLedger.reconcileStatus(sessionId, 'client_msg_crashed_1', 'sent', 'BAE5_LATE_RECONCILED_123');
    const reconciledEntry = restartedLedger.get(sessionId, 'client_msg_crashed_1');
    assert.strictEqual(reconciledEntry?.status, 'sent');
    assert.strictEqual(reconciledEntry?.providerMessageId, 'BAE5_LATE_RECONCILED_123');
    console.log('✓ 5. Status reconciliation updates uncertain claim to sent with provider ID');

    // =========================================================================
    // 6. Completed-status replay: sent -> delivered -> read -> repeated claim must NEVER grant resend
    // =========================================================================
    // Advance sent message to delivered
    await restartedLedger.reconcileStatus(sessionId, 'client_msg_100', 'delivered');
    assert.strictEqual(restartedLedger.get(sessionId, 'client_msg_100')?.status, 'delivered');

    // Claim on delivered message must return completed non-resendable result
    const claimDelivered = await restartedLedger.claim(sessionId, 'client_msg_100', '923001234567@s.whatsapp.net', 'Hello 100');
    assert.strictEqual(claimDelivered.granted, false);
    assert.strictEqual(claimDelivered.status, 'delivered');
    assert.strictEqual(claimDelivered.providerMessageId, 'BAE5_PROVIDER_MSG_999');

    // Advance delivered message to read
    await restartedLedger.reconcileStatus(sessionId, 'client_msg_100', 'read');
    assert.strictEqual(restartedLedger.get(sessionId, 'client_msg_100')?.status, 'read');

    // Claim on read message must return completed non-resendable result
    const claimRead = await restartedLedger.claim(sessionId, 'client_msg_100', '923001234567@s.whatsapp.net', 'Hello 100');
    assert.strictEqual(claimRead.granted, false);
    assert.strictEqual(claimRead.status, 'read');
    assert.strictEqual(claimRead.providerMessageId, 'BAE5_PROVIDER_MSG_999');

    // Monotonic guard: attempting to downgrade read back to delivered, sent, uncertain, or failed must be ignored
    await restartedLedger.reconcileStatus(sessionId, 'client_msg_100', 'failed');
    assert.strictEqual(restartedLedger.get(sessionId, 'client_msg_100')?.status, 'read', 'Read status must never be downgraded');
    console.log('✓ 6. Completed statuses (sent -> delivered -> read) block replay and preserve monotonic terminal truth');

    // =========================================================================
    // 7. Corrupt journal recovery: fail closed on unreadable/corrupt journal without erasing disk
    // =========================================================================
    const corruptSessionId = 'test_session_corrupt';
    const corruptSessionDir = path.join(tempDir, corruptSessionId);
    fs.mkdirSync(corruptSessionDir, { recursive: true });
    const corruptLedgerPath = path.join(corruptSessionDir, 'outbound_ledger.json');
    const corruptRawContent = '{"client_msg_1": { "corrupted_json: ';
    fs.writeFileSync(corruptLedgerPath, corruptRawContent, 'utf8');

    const corruptLedger = new OutboundSendLedger(tempDir);
    await corruptLedger.load(corruptSessionId);
    assert.strictEqual(corruptLedger.isCorrupted(corruptSessionId), true, 'Session must be flagged as corrupted');

    // Attempt claim on corrupt session must fail closed with corrupt_journal_unreadable
    const corruptClaim = await corruptLedger.claim(corruptSessionId, 'client_new_msg', '923001112233@s.whatsapp.net', 'Hello');
    assert.strictEqual(corruptClaim.granted, false);
    assert.strictEqual(corruptClaim.status, 'failed');
    assert.strictEqual(corruptClaim.reason, 'corrupt_journal_unreadable');

    // Verify existing corrupt file was NOT erased or overwritten
    const preservedContent = fs.readFileSync(corruptLedgerPath, 'utf8');
    assert.strictEqual(preservedContent, corruptRawContent, 'Corrupted journal on disk must NOT be overwritten');

    // Repair corrupt file and reload: ledger recovers cleanly
    fs.writeFileSync(corruptLedgerPath, JSON.stringify({
      repaired_msg_1: {
        sessionId: corruptSessionId,
        clientMessageId: 'repaired_msg_1',
        recipient: '923001112233@s.whatsapp.net',
        status: 'sent',
        providerMessageId: 'BAE5_REPAIRED_999',
        createdAt: Date.now(),
        updatedAt: Date.now(),
      }
    }, null, 2), 'utf8');

    await corruptLedger.load(corruptSessionId);
    assert.strictEqual(corruptLedger.isCorrupted(corruptSessionId), false, 'Session corruption flag must clear after valid load');

    // Repaired entry recognized
    const repairedClaim = await corruptLedger.claim(corruptSessionId, 'repaired_msg_1', '923001112233@s.whatsapp.net', 'Hello');
    assert.strictEqual(repairedClaim.granted, false);
    assert.strictEqual(repairedClaim.status, 'sent');
    assert.strictEqual(repairedClaim.providerMessageId, 'BAE5_REPAIRED_999');

    // New claim on repaired session is granted
    const validClaim = await corruptLedger.claim(corruptSessionId, 'repaired_msg_new', '923001112233@s.whatsapp.net', 'Hello');
    assert.strictEqual(validClaim.granted, true);
    assert.strictEqual(validClaim.status, 'sending');
    console.log('✓ 7. Corrupt journal fails closed safely, protects disk data, and recovers once validly repaired');

    // =========================================================================
    // 8. Monotonic completion guards in markSent(), markUncertain(), and markFailed()
    // =========================================================================
    const monoSession = 'test_session_mono';
    const monoSessionDir = path.join(tempDir, monoSession);
    fs.mkdirSync(monoSessionDir, { recursive: true });
    const monoLedger = new OutboundSendLedger(tempDir);

    // Case A: 'sent' entry cannot be overwritten by markUncertain() or markFailed()
    await monoLedger.claim(monoSession, 'msg_sent_1', '923001110001@s.whatsapp.net', 'Hello A');
    await monoLedger.markSent(monoSession, 'msg_sent_1', 'PROVIDER_A');
    assert.strictEqual(monoLedger.get(monoSession, 'msg_sent_1')?.status, 'sent');

    await monoLedger.markUncertain(monoSession, 'msg_sent_1', 'late timeout error');
    assert.strictEqual(monoLedger.get(monoSession, 'msg_sent_1')?.status, 'sent', 'markUncertain must not overwrite sent');

    await monoLedger.markFailed(monoSession, 'msg_sent_1', 'late failure error');
    assert.strictEqual(monoLedger.get(monoSession, 'msg_sent_1')?.status, 'sent', 'markFailed must not overwrite sent');

    // Case B: 'delivered' entry cannot be downgraded by markSent(), markUncertain(), or markFailed()
    await monoLedger.claim(monoSession, 'msg_deliv_1', '923001110002@s.whatsapp.net', 'Hello B');
    await monoLedger.markSent(monoSession, 'msg_deliv_1', 'PROVIDER_B');
    await monoLedger.reconcileStatus(monoSession, 'msg_deliv_1', 'delivered');
    assert.strictEqual(monoLedger.get(monoSession, 'msg_deliv_1')?.status, 'delivered');

    await monoLedger.markSent(monoSession, 'msg_deliv_1', 'PROVIDER_B_DUP');
    assert.strictEqual(monoLedger.get(monoSession, 'msg_deliv_1')?.status, 'delivered', 'markSent must not downgrade delivered to sent');

    await monoLedger.markUncertain(monoSession, 'msg_deliv_1', 'late timeout error');
    assert.strictEqual(monoLedger.get(monoSession, 'msg_deliv_1')?.status, 'delivered', 'markUncertain must not overwrite delivered');

    await monoLedger.markFailed(monoSession, 'msg_deliv_1', 'late failure error');
    assert.strictEqual(monoLedger.get(monoSession, 'msg_deliv_1')?.status, 'delivered', 'markFailed must not overwrite delivered');

    // Case C: 'read' entry cannot be downgraded by markSent(), markUncertain(), or markFailed()
    await monoLedger.claim(monoSession, 'msg_read_1', '923001110003@s.whatsapp.net', 'Hello C');
    await monoLedger.markSent(monoSession, 'msg_read_1', 'PROVIDER_C');
    await monoLedger.reconcileStatus(monoSession, 'msg_read_1', 'read');
    assert.strictEqual(monoLedger.get(monoSession, 'msg_read_1')?.status, 'read');

    await monoLedger.markSent(monoSession, 'msg_read_1', 'PROVIDER_C_DUP');
    assert.strictEqual(monoLedger.get(monoSession, 'msg_read_1')?.status, 'read', 'markSent must not downgrade read to sent');

    await monoLedger.markUncertain(monoSession, 'msg_read_1', 'late timeout error');
    assert.strictEqual(monoLedger.get(monoSession, 'msg_read_1')?.status, 'read', 'markUncertain must not overwrite read');

    await monoLedger.markFailed(monoSession, 'msg_read_1', 'late failure error');
    assert.strictEqual(monoLedger.get(monoSession, 'msg_read_1')?.status, 'read', 'markFailed must not overwrite read');

    // Case D: 'uncertain' entry cannot be downgraded to 'failed' by markFailed()
    await monoLedger.claim(monoSession, 'msg_uncert_1', '923001110004@s.whatsapp.net', 'Hello D');
    await monoLedger.markUncertain(monoSession, 'msg_uncert_1', 'socket connection drop');
    assert.strictEqual(monoLedger.get(monoSession, 'msg_uncert_1')?.status, 'uncertain');

    await monoLedger.markFailed(monoSession, 'msg_uncert_1', 'late failure callback');
    assert.strictEqual(monoLedger.get(monoSession, 'msg_uncert_1')?.status, 'uncertain', 'markFailed must not overwrite uncertain');

    console.log('✓ 8. Monotonic completion in markSent, markUncertain, and markFailed prevents terminal status corruption');

    console.log('ALL OUTBOUND SEND LEDGER TESTS PASSED SUCCESSFULLY! ✓');
  } finally {
    // Cleanup temp dir
    try {
      fs.rmSync(tempDir, { recursive: true, force: true });
    } catch {}
  }
}

runTests().catch((err) => {
  console.error('Test failed with error:', err);
  process.exit(1);
});
