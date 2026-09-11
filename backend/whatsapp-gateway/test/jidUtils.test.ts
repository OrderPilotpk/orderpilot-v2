import assert from 'assert';
import { resolveIncomingJidInfo, normalizeOutboundTarget } from '../src/jidUtils';

console.log('Running JID & LID handling tests...');

// 1. Phone number JID (@s.whatsapp.net)
const resPhone = resolveIncomingJidInfo({ remoteJid: '923001234567@s.whatsapp.net' });
assert.strictEqual(resPhone.serverType, '@s.whatsapp.net');
assert.strictEqual(resPhone.realPhone, '+923001234567');
assert.strictEqual(resPhone.canonicalReplyJid, '923001234567@s.whatsapp.net');
console.log('✓ @s.whatsapp.net inbound resolves correct phone and reply JID');

// 2. LID JID with alternate PN from senderPn (inbound @lid remains reply transport JID, senderPn resolves phone)
const resLidWithSenderPn = resolveIncomingJidInfo({
  remoteJid: '109070744862758@lid',
  senderPn: '923111960100@s.whatsapp.net',
});
assert.strictEqual(resLidWithSenderPn.serverType, '@lid');
assert.strictEqual(resLidWithSenderPn.realPhone, '+923111960100', 'senderPn resolves customer phone');
assert.strictEqual(resLidWithSenderPn.canonicalReplyJid, '109070744862758@lid', 'inbound @lid remains conversation reply transport JID');
console.log('✓ @lid inbound with senderPn preserves @lid reply transport JID and resolves real phone');

// 3. LID JID with alternate PN from remoteJidAlt (inbound @lid remains reply transport JID)
const resLidWithAlt = resolveIncomingJidInfo({
  remoteJid: '109070744862758@lid',
  remoteJidAlt: '923111960100@s.whatsapp.net',
});
assert.strictEqual(resLidWithAlt.serverType, '@lid');
assert.strictEqual(resLidWithAlt.realPhone, '+923111960100');
assert.strictEqual(resLidWithAlt.canonicalReplyJid, '109070744862758@lid', 'inbound @lid remains conversation reply transport JID');
console.log('✓ @lid inbound with remoteJidAlt preserves @lid reply transport JID');

// 4. LID JID without alternate PN (Pure LID)
const resPureLid = resolveIncomingJidInfo({
  remoteJid: '109070744862758@lid',
});
assert.strictEqual(resPureLid.serverType, '@lid');
assert.strictEqual(resPureLid.realPhone, null, 'Must NOT convert LID into fake E.164 phone');
assert.strictEqual(resPureLid.canonicalReplyJid, '109070744862758@lid', 'Must preserve original valid @lid JID');
assert.ok(!resPureLid.canonicalReplyJid.includes('@s.whatsapp.net'), 'Must NOT append @s.whatsapp.net to LID digits');
console.log('✓ @lid without alternate PN preserves LID without fake phone conversion');

// 5. Outbound normalization preserves existing valid JIDs
assert.strictEqual(normalizeOutboundTarget('109070744862758@lid'), '109070744862758@lid');
assert.strictEqual(normalizeOutboundTarget('923001234567@s.whatsapp.net'), '923001234567@s.whatsapp.net');
console.log('✓ Outbound target with @lid or @s.whatsapp.net preserved exactly');

// 6. Outbound normalization converts E.164 phone to @s.whatsapp.net
assert.strictEqual(normalizeOutboundTarget('+923001234567'), '923001234567@s.whatsapp.net');
assert.strictEqual(normalizeOutboundTarget('923001234567'), '923001234567@s.whatsapp.net');
console.log('✓ Outbound real E.164 phone converts to <digits>@s.whatsapp.net');

// 7. Invalid recipient throws error
assert.throws(() => normalizeOutboundTarget('   '), /Invalid recipient target/);
console.log('✓ Invalid recipient target throws appropriate error');

console.log('All gateway JID/LID tests passed successfully!');
