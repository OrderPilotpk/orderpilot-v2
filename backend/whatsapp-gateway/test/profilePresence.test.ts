import assert from 'assert';
import path from 'path';
import { SessionManager } from '../src/sessionManager';
import { WebhookDispatcher } from '../src/webhook';
import { isDirectPersonJid } from '../src/jidUtils';

async function runTests() {
  console.log('Running Profile Picture & Presence Tests...');

  const baseDir = path.resolve(__dirname, '../sessions_test_profile');
  const dispatcher = new WebhookDispatcher('http://localhost:8000', 'test-secret', baseDir);
  const manager = new SessionManager(baseDir, dispatcher);

  // 1. Valid and invalid direct JID checks
  assert.strictEqual(isDirectPersonJid('923001234567@s.whatsapp.net'), true);
  assert.strictEqual(isDirectPersonJid('109070744862758@lid'), true);
  assert.strictEqual(isDirectPersonJid('1203630248234@newsletter'), false);
  assert.strictEqual(isDirectPersonJid('1203630248234-16234@g.us'), false);
  console.log('✓ JID format allowlist verified');

  // 2. Disconnected / nonexistent session handling
  const profileRes = await manager.getProfilePicture('sess_nonexistent', '923001234567@s.whatsapp.net');
  assert.strictEqual(profileRes.url, null, 'Non-existent session profile photo gracefully returns null');

  const presenceRes = await manager.getPresence('sess_nonexistent', '923001234567@s.whatsapp.net');
  assert.strictEqual(presenceRes.presence, 'unavailable', 'Non-existent session presence gracefully returns unavailable');
  assert.strictEqual(presenceRes.lastSeen, null, 'Non-existent session presence lastSeen is null');
  console.log('✓ Disconnected / non-existent session handles profile & presence gracefully');

  // 3. Security: No credentials or secret leakage
  const sessionInfo = manager.getSessionInfo('sess_nonexistent');
  assert.strictEqual(sessionInfo, null);
  console.log('✓ No credentials or session internal state leaked');

  // 4. Presence TTL and state mapping proof
  const dummySession = 'sess_test_ttl';
  const dummyJid = '923001234567@s.whatsapp.net';
  const key = `${dummySession}:${dummyJid}`;

  // Direct socket mock for connected session
  (manager as any).sessions.set(dummySession, {
    socket: {
      presenceSubscribe: async () => {},
      profilePictureUrl: async () => 'https://pps.whatsapp.net/v/t24/avatar.jpg',
    },
    status: 'connected',
  });

  // A. Fresh available event -> Online
  (manager as any).presences.set(key, {
    presence: 'available',
    lastSeen: null,
    updatedAt: Date.now(),
  });
  const presOnline = await manager.getPresence(dummySession, dummyJid);
  assert.strictEqual(presOnline.presence, 'available', 'Fresh available presence returns available');

  // B. Fresh composing -> Typing
  (manager as any).presences.set(key, {
    presence: 'composing',
    lastSeen: null,
    updatedAt: Date.now(),
  });
  const presTyping = await manager.getPresence(dummySession, dummyJid);
  assert.strictEqual(presTyping.presence, 'composing', 'Fresh composing returns composing');

  // C. Stale event (>60s) -> unavailable
  (manager as any).presences.set(key, {
    presence: 'available',
    lastSeen: 1700000000000,
    updatedAt: Date.now() - 65000, // 65 seconds old
  });
  const presStale = await manager.getPresence(dummySession, dummyJid);
  assert.strictEqual(presStale.presence, 'unavailable', 'Stale presence (>60s) expires to unavailable');
  assert.strictEqual(presStale.lastSeen, 1700000000000, 'Original lastSeen preserved when expired');

  // D. Provider unavailable -> unavailable
  (manager as any).presences.set(key, {
    presence: 'unavailable',
    lastSeen: 1700000000000,
    updatedAt: Date.now(),
  });
  const presUnavail = await manager.getPresence(dummySession, dummyJid);
  assert.strictEqual(presUnavail.presence, 'unavailable', 'Provider unavailable returns unavailable');

  // E. Profile picture URL retrieved when available
  const profPic = await manager.getProfilePicture(dummySession, dummyJid);
  assert.strictEqual(profPic.url, 'https://pps.whatsapp.net/v/t24/avatar.jpg');

  dispatcher.cleanup();
  console.log('ALL GATEWAY PROFILE & PRESENCE TESTS PASSED SUCCESSFULLY! ✓');
}

runTests().catch((err) => {
  console.error('Test failed:', err);
  process.exit(1);
});
