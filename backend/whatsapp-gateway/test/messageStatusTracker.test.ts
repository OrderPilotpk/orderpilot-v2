import assert from 'assert';
import {
  MessageStatusTracker,
  MemoryStatusDeduplicator,
  normalizeBaileysStatus,
  isBackwardTransition,
} from '../src/messageStatusTracker';

console.log('Running message status tracking & deduplication tests...');

// 1. Status normalization
assert.strictEqual(normalizeBaileysStatus(0), 'failed');
assert.strictEqual(normalizeBaileysStatus(1), null, 'Pending must be ignored as intermediate');
assert.strictEqual(normalizeBaileysStatus(2), 'sent');
assert.strictEqual(normalizeBaileysStatus(3), 'delivered');
assert.strictEqual(normalizeBaileysStatus(4), 'read');
assert.strictEqual(normalizeBaileysStatus(5), 'read', 'Played voice message is normalized to read');
assert.strictEqual(normalizeBaileysStatus(99), null);
console.log('✓ normalizeBaileysStatus maps only useful OrderPilot states');

// 2. Progression & backward transition checks
assert.strictEqual(isBackwardTransition('read', 'delivered'), true, 'read -> delivered must be ignored as backward');
assert.strictEqual(isBackwardTransition('read', 'sent'), true, 'read -> sent must be ignored');
assert.strictEqual(isBackwardTransition('delivered', 'sent'), true, 'delivered -> sent must be ignored');
assert.strictEqual(isBackwardTransition('sent', 'sent'), true, 'sent -> sent is a no-op / duplicate');
assert.strictEqual(isBackwardTransition('sent', 'delivered'), false, 'sent -> delivered is valid progression');
assert.strictEqual(isBackwardTransition('delivered', 'read'), false, 'delivered -> read is valid progression');
assert.strictEqual(isBackwardTransition('failed', 'delivered'), false, 'failed -> delivered is valid forward recovery');
assert.strictEqual(isBackwardTransition('failed', 'read'), false, 'failed -> read is valid forward recovery');
assert.strictEqual(isBackwardTransition('failed', 'sent'), false, 'failed -> sent is valid forward recovery');
assert.strictEqual(isBackwardTransition('failed', 'failed'), true, 'failed -> failed is a no-op / duplicate');
console.log('✓ isBackwardTransition enforces forward-only status progression and forward recovery');

// 3. Test Tracker with duplicate sent status emitted once
const tracker = new MessageStatusTracker();
const sessionId = 'session_test_1';
const outboundMsgId = 'msg_orderpilot_001';

// Register message when sent
tracker.trackOutboundMessage(sessionId, outboundMsgId, 'sent');

// Now Baileys emits status 2 (sent) for this message
const resSentDup = tracker.evaluateUpdate(
  sessionId,
  { id: outboundMsgId, fromMe: true, remoteJid: '923001234567@s.whatsapp.net' },
  2 // SERVER_ACK
);
assert.strictEqual(resSentDup.shouldDispatch, false, 'Duplicate sent status should not be dispatched');
console.log('✓ Duplicate sent status emitted once');

// 4. Test progression: sent -> delivered -> read
const resDelivered = tracker.evaluateUpdate(
  sessionId,
  { id: outboundMsgId, fromMe: true, remoteJid: '923001234567@s.whatsapp.net' },
  3 // DELIVERY_ACK
);
assert.strictEqual(resDelivered.shouldDispatch, true);
assert.strictEqual(resDelivered.normalizedStatus, 'delivered');

// Duplicate delivered should be ignored
const resDeliveredDup = tracker.evaluateUpdate(
  sessionId,
  { id: outboundMsgId, fromMe: true, remoteJid: '923001234567@s.whatsapp.net' },
  3 // DELIVERY_ACK
);
assert.strictEqual(resDeliveredDup.shouldDispatch, false, 'Duplicate delivered must be ignored');
console.log('✓ Duplicate delivered status emitted once');

// Progress to read
const resRead = tracker.evaluateUpdate(
  sessionId,
  { id: outboundMsgId, fromMe: true, remoteJid: '923001234567@s.whatsapp.net' },
  4 // READ
);
assert.strictEqual(resRead.shouldDispatch, true);
assert.strictEqual(resRead.normalizedStatus, 'read');
console.log('✓ sent -> delivered -> read works');

// 5. Test read -> delivered ignored
const resReadToDelivered = tracker.evaluateUpdate(
  sessionId,
  { id: outboundMsgId, fromMe: true, remoteJid: '923001234567@s.whatsapp.net' },
  3 // DELIVERY_ACK
);
assert.strictEqual(resReadToDelivered.shouldDispatch, false, 'read -> delivered must be ignored');
console.log('✓ read -> delivered ignored');

// 5b. Test tracker recovery: message marked failed by socket error, then receives delivery ACK & read ACK
const trackerRecover = new MessageStatusTracker();
const recoverMsgId = 'msg_failed_then_delivered';
trackerRecover.trackOutboundMessage(sessionId, recoverMsgId, 'failed');

const resRecoverDelivered = trackerRecover.evaluateUpdate(
  sessionId,
  { id: recoverMsgId, fromMe: true, remoteJid: '923001234567@s.whatsapp.net' },
  3 // DELIVERY_ACK
);
assert.strictEqual(resRecoverDelivered.shouldDispatch, true, 'Delivery ACK must recover failed message');
assert.strictEqual(resRecoverDelivered.normalizedStatus, 'delivered');

const resRecoverRead = trackerRecover.evaluateUpdate(
  sessionId,
  { id: recoverMsgId, fromMe: true, remoteJid: '923001234567@s.whatsapp.net' },
  4 // READ
);
assert.strictEqual(resRecoverRead.shouldDispatch, true, 'Read ACK must advance delivered message');
assert.strictEqual(resRecoverRead.normalizedStatus, 'read');
console.log('✓ tracker recovers failed message upon authoritative delivered and read ACKs');

// 6. Inbound/customer receipt does not create status callback
const inboundMsgId = 'msg_inbound_from_customer';
const resInbound = tracker.evaluateUpdate(
  sessionId,
  { id: inboundMsgId, fromMe: false, remoteJid: '923001234567@s.whatsapp.net' },
  4 // READ
);
assert.strictEqual(resInbound.shouldDispatch, false, 'Inbound message update must never dispatch status');
assert.strictEqual(resInbound.reason, 'not_from_me');
console.log('✓ Inbound/customer receipt does not create status callback');

// 7. Reconnect/history status flood for untracked historical messages does not dispatch
const historicalMsgId = 'old_msg_from_history_sync_123';
const resHistorical = tracker.evaluateUpdate(
  sessionId,
  { id: historicalMsgId, fromMe: true, remoteJid: '923001234567@s.whatsapp.net' },
  4 // READ
);
assert.strictEqual(resHistorical.shouldDispatch, false, 'Historical message not in OrderPilot tracker must be ignored');
assert.strictEqual(resHistorical.reason, 'untracked_historical_message');
console.log('✓ Reconnect/history status flood does not dispatch duplicates');

// 8. Missing message ID is harmless
const resNoId = tracker.evaluateUpdate(
  sessionId,
  { id: undefined, fromMe: true },
  3
);
assert.strictEqual(resNoId.shouldDispatch, false);
console.log('✓ Missing or undefined message ID is harmless');

console.log('All gateway status tracking & deduplication tests passed successfully!');
