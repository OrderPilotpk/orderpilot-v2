import path from 'path';

export interface ResolvedJidInfo {
  remoteJid: string;
  remoteJidAlt: string | null;
  senderPn: string | null;
  participant: string | null;
  participantAlt: string | null;
  serverType: string;
  alternatePnJid: string | null;
  canonicalReplyJid: string;
  realPhone: string | null;
}

export function isDirectPersonJid(remoteJid: string | null | undefined): boolean {
  if (!remoteJid) return false;
  const jid = remoteJid.toLowerCase().trim();
  // Strict allowlist: only direct phone JIDs (@s.whatsapp.net) and direct LIDs (@lid)
  return /^\d+(?::\d+)?@s\.whatsapp\.net$/.test(jid) || /^\d+(?::\d+)?@lid$/.test(jid);
}

export function validateSessionId(sessionId: string | null | undefined, sessionsDir: string): string {
  if (!sessionId || typeof sessionId !== 'string') {
    throw new Error('Invalid sessionId');
  }
  const cleanId = sessionId.trim();
  if (!/^[a-zA-Z0-9_-]{1,64}$/.test(cleanId)) {
    throw new Error('Malformed sessionId: must be 1-64 alphanumeric characters, dashes, or underscores');
  }
  const resolvedBase = path.resolve(sessionsDir);
  const resolvedPath = path.resolve(sessionsDir, cleanId);
  if (!resolvedPath.startsWith(resolvedBase + path.sep)) {
    throw new Error('Session directory traversal blocked');
  }
  return cleanId;
}

export function resolveIncomingJidInfo(key: {
  remoteJid?: string | null;
  remoteJidAlt?: string | null;
  senderPn?: string | null;
  participant?: string | null;
  participantAlt?: string | null;
}): ResolvedJidInfo {
  const remoteJid = key.remoteJid || '';
  const remoteJidAlt = (key as any).remoteJidAlt || null;
  const senderPn = (key as any).senderPn || null;
  const participant = key.participant || null;
  const participantAlt = (key as any).participantAlt || null;

  const isLid = remoteJid.endsWith('@lid');
  const isUser = remoteJid.endsWith('@s.whatsapp.net');
  const serverType = isLid
    ? '@lid'
    : isUser
    ? '@s.whatsapp.net'
    : remoteJid.includes('@')
    ? `@${remoteJid.split('@')[1]}`
    : 'unknown';

  // Check for alternate PN (Phone Number) JID
  let alternatePnJid: string | null = null;
  if (senderPn && typeof senderPn === 'string' && senderPn.endsWith('@s.whatsapp.net')) {
    alternatePnJid = senderPn;
  } else if (remoteJidAlt && typeof remoteJidAlt === 'string' && remoteJidAlt.endsWith('@s.whatsapp.net')) {
    alternatePnJid = remoteJidAlt;
  } else if (participantAlt && typeof participantAlt === 'string' && participantAlt.endsWith('@s.whatsapp.net')) {
    alternatePnJid = participantAlt;
  }

  // Canonical reply JID - preserve the active inbound transport JID (@lid or @s.whatsapp.net)
  const canonicalReplyJid = remoteJid || alternatePnJid || '';

  // Real phone (only when real phone is known)
  let realPhone: string | null = null;
  if (isUser) {
    const rawNumber = remoteJid.split('@')[0].split(':')[0].replace(/\D/g, '');
    if (rawNumber) {
      realPhone = `+${rawNumber}`;
    }
  } else if (alternatePnJid) {
    const rawNumber = alternatePnJid.split('@')[0].split(':')[0].replace(/\D/g, '');
    if (rawNumber) {
      realPhone = `+${rawNumber}`;
    }
  }

  return {
    remoteJid,
    remoteJidAlt,
    senderPn,
    participant,
    participantAlt,
    serverType,
    alternatePnJid,
    canonicalReplyJid,
    realPhone,
  };
}

export function normalizeOutboundTarget(target: string): string {
  const trimmed = target.trim();
  if (trimmed.endsWith('@s.whatsapp.net') || trimmed.endsWith('@lid')) {
    return trimmed;
  }

  // Only convert an actual E.164 phone number to <number>@s.whatsapp.net
  const digits = trimmed.replace(/\D/g, '');
  if (!digits) {
    throw new Error(`Invalid recipient target: "${target}"`);
  }

  return `${digits}@s.whatsapp.net`;
}
