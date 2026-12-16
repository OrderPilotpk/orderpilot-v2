import makeWASocket, {
  DisconnectReason,
  useMultiFileAuthState,
  WASocket,
  Browsers,
  proto,
  downloadMediaMessage,
  fetchLatestBaileysVersion,
  fetchLatestWaWebVersion,
} from '@whiskeysockets/baileys';
import QRCode from 'qrcode';
import fs from 'fs';
import path from 'path';
import { Boom } from '@hapi/boom';
import { logger } from './logger';
import { WebhookDispatcher } from './webhook';
import { resolveIncomingJidInfo, normalizeOutboundTarget, isDirectPersonJid, validateSessionId } from './jidUtils';
import { MessageStatusTracker } from './messageStatusTracker';

const WA_WEB_HEADERS = {
  'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
  Accept: 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
  'Accept-Language': 'en-US,en;q=0.9',
};

async function resolveWaVersion(sessionId: string): Promise<[number, number, number] | undefined> {
  try {
    const live = await fetchLatestWaWebVersion({ headers: WA_WEB_HEADERS, timeout: 8000 });
    if (live.isLatest) {
      logger.info({ sessionId, version: live.version.join('.'), source: 'web.whatsapp.com' }, 'Using the live WhatsApp Web version');
      return live.version as [number, number, number];
    }
  } catch (e: any) {
    logger.warn({ sessionId, err: e?.message }, 'Could not read the live WhatsApp Web version');
  }
  try {
    const repo = await fetchLatestBaileysVersion({ timeout: 8000 });
    if (repo.isLatest) {
      logger.info({ sessionId, version: repo.version.join('.'), source: 'baileys-repository' }, 'Using the version from the Baileys repository');
      return repo.version as [number, number, number];
    }
  } catch (e: any) {
    logger.warn({ sessionId, err: e?.message }, 'Could not read the Baileys repository version');
  }
  logger.warn({ sessionId }, 'Using the built-in WhatsApp Web version (it may be out of date)');
  return undefined;
}

export type SessionStatus =
  | 'disconnected'
  | 'connecting'
  | 'qr_ready'
  | 'connected'
  | 'reconnecting'
  | 'logged_out'
  | 'failed';

export interface SessionInfo {
  sessionId: string;
  status: SessionStatus;
  phone: string | null;
  qr: string | null;
  lastError: string | null;
  connectedAt: string | null;
}

export class SessionManager {
  private sessions = new Map<string, {
    socket: WASocket;
    status: SessionStatus;
    phone: string | null;
    qr: string | null;
    lastError: string | null;
    connectedAt: string | null;
  }>();

  private sessionsDir: string;
  private dispatcher: WebhookDispatcher;
  private statusTracker = new MessageStatusTracker();
  private sessionQueues = new Map<string, Promise<void>>();
  private presences = new Map<string, { presence: string; lastSeen?: number | null; updatedAt?: number }>();
  /** The keys of recent inbound messages (sessionId:messageId), so a read receipt and "typing..." can be sent for them. Bounded. */
  private inboundKeys = new Map<string, proto.IMessageKey>();
  private static readonly INBOUND_KEYS_MAX = 500;

  constructor(sessionsDir: string, dispatcher: WebhookDispatcher) {
    this.sessionsDir = path.resolve(sessionsDir);
    this.dispatcher = dispatcher;

    if (!fs.existsSync(this.sessionsDir)) {
      fs.mkdirSync(this.sessionsDir, { recursive: true });
    }
  }

  private async safeDispatch(eventType: string, sessionId: string, payload: any): Promise<void> {
    const res = await this.dispatcher.dispatch(eventType, sessionId, payload);
    if (res?.unknownSession) {
      logger.warn({ sessionId }, 'Laravel backend reported unknown_session. Auto-deleting session from disk');
      await this.deleteSession(sessionId);
    }
  }

  async initExistingSessions(): Promise<void> {
    try {
      // Initialize durable outbox dispatcher on startup
      await this.dispatcher.initOutbox();

      const entries = fs.readdirSync(this.sessionsDir, { withFileTypes: true });
      for (const entry of entries) {
        if (entry.isDirectory() && !entry.name.startsWith('.')) {
          const sessionId = entry.name;
          try {
            validateSessionId(sessionId, this.sessionsDir);
            logger.info({ sessionId }, 'Auto-restoring existing session from disk');
            await this.createSession(sessionId).catch((err) => {
              logger.warn({ sessionId, err: err?.message }, 'Failed to auto-restore session');
            });
          } catch (e: any) {
            logger.warn({ sessionId, err: e?.message }, 'Skipping invalid session folder');
          }
        }
      }
    } catch (err: any) {
      logger.error({ err: err?.message }, 'Error scanning sessions directory');
    }
  }

  async createSession(sessionId: string): Promise<SessionInfo> {
    validateSessionId(sessionId, this.sessionsDir);

    const existing = this.sessions.get(sessionId);
    if (existing && (existing.status === 'connected' || existing.status === 'connecting' || existing.status === 'qr_ready')) {
      return this.getSessionInfo(sessionId)!;
    }

    const sessionPath = path.join(this.sessionsDir, sessionId);
    const { state, saveCreds } = await useMultiFileAuthState(sessionPath);

    // Load tracked outbound messages from disk for this session
    this.statusTracker.loadTrackedMessagesFromDisk(sessionId, this.sessionsDir);

    logger.info({ sessionId }, 'Starting Baileys socket');

    // WhatsApp refuses connections from an out-of-date client version (it closes with 405 and the QR never appears). Order of trust:
    // 1. the live WhatsApp Web version (fetchLatestWaWebVersion reads it from web.whatsapp.com);
    // 2. the version in Baileys' own repository (fetchLatestBaileysVersion: it only reads a constant that is bumped weekly, so it
    //    can lag behind WhatsApp; see Baileys issue #2943);
    // 3. the library's built-in version, exactly as before.
    const waVersion = await resolveWaVersion(sessionId);

    const socket = makeWASocket({
      ...(waVersion ? { version: waVersion } : {}),
      auth: state,
      printQRInTerminal: false,
      logger: pinoLoggerShim,
      browser: Browsers.ubuntu('Chrome'),
      syncFullHistory: false,
      markOnlineOnConnect: true,
    });

    const sessionRecord = {
      socket,
      status: 'connecting' as SessionStatus,
      phone: null as string | null,
      qr: null as string | null,
      lastError: null as string | null,
      connectedAt: null as string | null,
    };

    this.sessions.set(sessionId, sessionRecord);

    socket.ev.on('creds.update', saveCreds);

    socket.ev.on('connection.update', async (update) => {
      const { connection, lastDisconnect, qr } = update;

      if (qr) {
        sessionRecord.status = 'qr_ready';
        try {
          const qrDataUrl = await QRCode.toDataURL(qr);
          sessionRecord.qr = qrDataUrl;
          await this.safeDispatch('connection.qr', sessionId, {
            qr: qrDataUrl,
            raw_qr: qr,
          });
        } catch (e: any) {
          logger.error({ err: e?.message }, 'Error rendering QR to DataURL');
        }
      }

      if (connection === 'close') {
        const statusCode = (lastDisconnect?.error as Boom)?.output?.statusCode;
        const shouldReconnect = statusCode !== DisconnectReason.loggedOut;

        logger.warn({ sessionId, statusCode, shouldReconnect }, 'Connection closed');

        if (statusCode === DisconnectReason.loggedOut) {
          sessionRecord.status = 'logged_out';
          sessionRecord.qr = null;
          sessionRecord.phone = null;
          await this.safeDispatch('connection.logged_out', sessionId, {
            reason: 'logged_out',
          });
          // Remove session directory on logout
          this.destroySessionFolder(sessionId);
          this.sessions.delete(sessionId);
        } else {
          sessionRecord.status = 'reconnecting';
          await this.safeDispatch('connection.reconnecting', sessionId, {
            statusCode,
            reason: (lastDisconnect?.error as Error | undefined)?.message?.slice(0, 160) ?? null,
          });
          // Auto reconnect after short delay
          setTimeout(() => {
            this.createSession(sessionId).catch(() => {});
          }, 3000);
        }
      } else if (connection === 'open') {
        const userJid = socket.user?.id || '';
        const phone = userJid.split(':')[0] || userJid.split('@')[0];

        sessionRecord.status = 'connected';
        sessionRecord.phone = phone;
        sessionRecord.qr = null;
        sessionRecord.connectedAt = new Date().toISOString();

        logger.info({ sessionId, phone }, 'WhatsApp socket connection established');

        try {
          await socket.sendPresenceUpdate('available');
        } catch (e: any) {
          logger.warn({ sessionId, err: e?.message }, 'Failed to set presence to available');
        }

        await this.safeDispatch('connection.connected', sessionId, {
          phone,
          display_phone_number: `+${phone}`,
          user_id: userJid,
          connected_at: sessionRecord.connectedAt,
        });
      }
    });

    // Inbound Messages Listener
    socket.ev.on('messages.upsert', async (m) => {
      logger.info({ sessionId, type: m.type, count: m.messages?.length }, 'Baileys messages.upsert received');

      for (const msg of m.messages) {
        if (!msg.message) continue;

        if (msg.key.fromMe) {
          logger.info({ sessionId, messageId: msg.key.id, remoteJid: msg.key.remoteJid }, 'Ignored message with fromMe=true');
          continue;
        }

        // For append events, only process if recent (within 5 minutes) to skip historical syncs
        if (m.type === 'append') {
          const msgTimeSec = Number(msg.messageTimestamp || 0);
          const ageSec = Math.floor(Date.now() / 1000) - msgTimeSec;
          if (msgTimeSec > 0 && ageSec > 300) {
            logger.debug({ sessionId, messageId: msg.key.id, ageSec }, 'Skipping old message from append sync');
            continue;
          }
        }

        const jidInfo = resolveIncomingJidInfo(msg.key);

        // Security Guard: Reject non-person JIDs at root ingestion (@newsletter, @g.us, status@broadcast)
        if (!isDirectPersonJid(jidInfo.remoteJid)) {
          logger.info({ sessionId, remoteJid: jidInfo.remoteJid }, 'Ignored non-person JID or group/broadcast at ingestion source');
          continue;
        }

        const messageId = msg.key.id;
        if (messageId) {
          this.inboundKeys.set(`${sessionId}:${messageId}`, msg.key);
          if (this.inboundKeys.size > SessionManager.INBOUND_KEYS_MAX) {
            const oldest = this.inboundKeys.keys().next().value;
            if (oldest !== undefined) this.inboundKeys.delete(oldest);
          }
        }
        const realMessage =
          msg.message?.ephemeralMessage?.message ||
          msg.message?.viewOnceMessage?.message ||
          msg.message?.viewOnceMessageV2?.message ||
          msg.message;

        const audioMsg = realMessage?.audioMessage;

        const textContent =
          realMessage?.conversation ||
          realMessage?.extendedTextMessage?.text ||
          realMessage?.imageMessage?.caption ||
          '';

        const messageType = realMessage?.conversation || realMessage?.extendedTextMessage
          ? 'text'
          : realMessage?.imageMessage
          ? 'image'
          : audioMsg
          ? 'audio'
          : realMessage?.documentMessage
          ? 'document'
          : 'unknown';

        const pushName = msg.pushName || '';

        let audioPayload: any = null;
        if (audioMsg) {
          try {
            const buffer = (await downloadMediaMessage(
              msg,
              'buffer',
              {},
              {
                logger: pinoLoggerShim,
                reuploadRequest: socket.updateMediaMessage,
              }
            )) as Buffer;

            audioPayload = {
              base64: buffer.toString('base64'),
              seconds: audioMsg.seconds || 0,
              ptt: audioMsg.ptt || false,
              mimeType: audioMsg.mimetype || 'audio/ogg; codecs=opus',
            };
          } catch (err: any) {
            logger.warn({ err: err?.message, messageId }, 'Failed to download audio message buffer');
          }
        }

        const imageMsg = realMessage?.imageMessage;
        let imagePayload: any = null;
        if (imageMsg) {
          try {
            const buffer = (await downloadMediaMessage(
              msg,
              'buffer',
              {},
              {
                logger: pinoLoggerShim,
                reuploadRequest: socket.updateMediaMessage,
              }
            )) as Buffer;

            imagePayload = {
              base64: buffer.toString('base64'),
              mimeType: imageMsg.mimetype || 'image/jpeg',
              caption: imageMsg.caption || '',
            };
          } catch (err: any) {
            logger.warn({ err: err?.message, messageId }, 'Failed to download image message buffer');
          }
        }

        const docMsg = realMessage?.documentMessage;
        let docPayload: any = null;
        if (docMsg) {
          try {
            const buffer = (await downloadMediaMessage(
              msg,
              'buffer',
              {},
              {
                logger: pinoLoggerShim,
                reuploadRequest: socket.updateMediaMessage,
              }
            )) as Buffer;

            docPayload = {
              base64: buffer.toString('base64'),
              mimeType: docMsg.mimetype || 'application/pdf',
              fileName: docMsg.fileName || 'document',
              caption: docMsg.caption || '',
            };
          } catch (err: any) {
            logger.warn({ err: err?.message, messageId }, 'Failed to download document message buffer');
          }
        }

        // Redacted routine logging: do not dump full message text or Base64 in standard logs
        logger.info({
          sessionId,
          messageId,
          remoteJid: jidInfo.remoteJid,
          messageType,
          textLength: textContent.length,
          hasAudioPayload: !!audioPayload,
          hasImagePayload: !!imagePayload,
          hasDocPayload: !!docPayload,
        }, 'Incoming WhatsApp message processed');

        await this.safeDispatch('message.received', sessionId, {
          whatsapp_message_id: messageId,
          from_phone: jidInfo.realPhone,
          phone: jidInfo.realPhone,
          remote_jid: jidInfo.remoteJid,
          sender_jid: jidInfo.remoteJid,
          canonical_reply_jid: jidInfo.canonicalReplyJid,
          alternate_pn_jid: jidInfo.alternatePnJid,
          server_type: jidInfo.serverType,
          push_name: pushName,
          message_type: messageType,
          content: textContent,
          audio: audioPayload,
          image: imagePayload,
          document: docPayload,
          timestamp: msg.messageTimestamp ? Number(msg.messageTimestamp) * 1000 : Date.now(),
          raw: {
            key: msg.key,
          },
        });
      }
    });

    // Message Status Updates (Delivered, Read, Failed)
    socket.ev.on('messages.update', async (updates) => {
      for (const update of updates) {
        const evaluation = this.statusTracker.evaluateUpdate(
          sessionId,
          update.key,
          update.update?.status
        );

        logger.info({
          sessionId,
          whatsapp_message_id: update.key?.id,
          remoteJid: update.key?.remoteJid,
          fromMe: update.key?.fromMe,
          normalizedStatus: evaluation.normalizedStatus,
          shouldDispatch: evaluation.shouldDispatch,
          reason: evaluation.reason,
        }, 'Message status update evaluated');

        if (evaluation.shouldDispatch && evaluation.normalizedStatus && update.key?.id) {
          await this.safeDispatch('message.status', sessionId, {
            whatsapp_message_id: update.key.id,
            status: evaluation.normalizedStatus,
          });
          this.statusTracker.saveTrackedMessagesToDisk(sessionId, this.sessionsDir);
        }
      }
    });

    // Presence Updates Listener
    socket.ev.on('presence.update', async (update) => {
      try {
        if (update?.id && update?.presences) {
          const remoteJid = update.id;
          for (const [participant, presenceData] of Object.entries(update.presences)) {
            const key = `${sessionId}:${participant || remoteJid}`;
            const normalizedPresence = (presenceData as any)?.lastKnownPresence || 'unavailable';
            const rawLastSeen = (presenceData as any)?.lastSeen;
            const lastSeen = rawLastSeen
              ? (typeof rawLastSeen === 'number' && rawLastSeen < 10000000000 ? rawLastSeen * 1000 : Number(rawLastSeen))
              : null;
            this.presences.set(key, {
              presence: normalizedPresence,
              lastSeen,
              updatedAt: Date.now(),
            });
          }
        }
      } catch (err: any) {
        logger.debug({ sessionId, err: err?.message }, 'Failed to process presence update');
      }
    });

    return this.getSessionInfo(sessionId)!;
  }

  getSessionInfo(sessionId: string): SessionInfo | null {
    validateSessionId(sessionId, this.sessionsDir);
    const s = this.sessions.get(sessionId);
    if (!s) return null;
    return {
      sessionId,
      status: s.status,
      phone: s.phone,
      qr: s.qr,
      lastError: s.lastError,
      connectedAt: s.connectedAt,
    };
  }

  async reconnectSession(sessionId: string): Promise<SessionInfo> {
    validateSessionId(sessionId, this.sessionsDir);
    const s = this.sessions.get(sessionId);
    if (s?.socket) {
      try {
        s.socket.end(new Error('Manual reconnect'));
      } catch {}
    }
    return this.createSession(sessionId);
  }

  async deleteSession(sessionId: string): Promise<boolean> {
    validateSessionId(sessionId, this.sessionsDir);
    const s = this.sessions.get(sessionId);
    if (s?.socket) {
      try {
        await s.socket.logout();
        await new Promise((resolve) => setTimeout(resolve, 500));
      } catch (err: any) {
        logger.warn({ sessionId, err: err?.message }, 'Logout attempt failed or already disconnected');
      }
      try {
        s.socket.end(new Error('Manual logout'));
      } catch {}
    }
    this.destroySessionFolder(sessionId);
    this.sessions.delete(sessionId);
    return true;
  }

  async sendMessage(
    sessionId: string,
    target: string,
    content: string,
    clientMessageId?: string,
    mediaOptions?: { mediaUrl?: string; mediaType?: string; mimeType?: string; originalName?: string; caption?: string }
  ): Promise<{ success: boolean; messageId: string; targetJid: string }> {
    validateSessionId(sessionId, this.sessionsDir);

    const s = this.sessions.get(sessionId);
    if (!s || s.status !== 'connected') {
      throw new Error('WhatsApp session is not connected');
    }

    const jid = normalizeOutboundTarget(target);

    logger.info({ sessionId, jid, contentLength: content?.length, hasMedia: !!mediaOptions?.mediaUrl }, 'Executing outbound WhatsApp message via socket');

    // Await socket transmission in serialized pacing queue before acknowledging HTTP send success
    return new Promise((resolve, reject) => {
      const previousQueue = this.sessionQueues.get(sessionId) || Promise.resolve();
      const nextQueue = previousQueue.then(async () => {
        try {
          let result: any;
          if (mediaOptions?.mediaUrl) {
            const mediaSource = this.resolveMediaSource(mediaOptions.mediaUrl);
            const isPdf = mediaOptions.mediaType === 'document' || mediaOptions.mediaUrl.toLowerCase().endsWith('.pdf');

            if (isPdf) {
              result = await s.socket.sendMessage(jid, {
                document: mediaSource,
                mimetype: mediaOptions.mimeType || 'application/pdf',
                caption: mediaOptions.caption || content || undefined,
                fileName: mediaOptions.originalName || 'Menu_Flyer.pdf',
              });
            } else {
              result = await s.socket.sendMessage(jid, {
                image: mediaSource,
                caption: mediaOptions.caption || content || undefined,
              });
            }
          } else {
            result = await s.socket.sendMessage(jid, { text: content });
          }

          const realMessageId = result?.key?.id;
          if (!realMessageId) {
            throw new Error('Baileys socket.sendMessage did not return a valid message ID');
          }

          this.statusTracker.trackOutboundMessage(sessionId, realMessageId, 'sent');
          this.statusTracker.saveTrackedMessagesToDisk(sessionId, this.sessionsDir);

          await this.safeDispatch('message.sent', sessionId, {
            whatsapp_message_id: realMessageId,
            client_message_id: clientMessageId,
            to_phone: target,
            target_jid: jid,
            status: 'sent',
          });

          // Pacing delay (300ms) between sequential outbound socket transmissions
          await new Promise((r) => setTimeout(r, 300));

          resolve({
            success: true,
            messageId: realMessageId,
            targetJid: jid,
          });
        } catch (err: any) {
          logger.error({ sessionId, jid, err: err?.message }, 'Failed to transmit outbound message via socket');
          await this.safeDispatch('message.failed', sessionId, {
            client_message_id: clientMessageId,
            to_phone: target,
            target_jid: jid,
            status: 'failed',
            error: err?.message || 'Socket transmission failed',
          });
          reject(err);
        }
      });
      this.sessionQueues.set(sessionId, nextQueue.catch(() => {}));
    });
  }

  private resolveMediaSource(mediaUrl: string): { url: string } | Buffer {
    try {
      if (mediaUrl.includes('/storage/')) {
        const relativePath = mediaUrl.substring(mediaUrl.indexOf('/storage/') + 9);
        const candidatePaths = [
          path.resolve(__dirname, '../../storage/app/public', relativePath),
          path.resolve(__dirname, '../../../storage/app/public', relativePath),
          path.resolve(process.cwd(), '../storage/app/public', relativePath),
          path.resolve(process.cwd(), 'storage/app/public', relativePath),
        ];

        for (const localPath of candidatePaths) {
          if (fs.existsSync(localPath)) {
            logger.info({ localPath }, 'Resolved media file directly from local disk buffer');
            return fs.readFileSync(localPath);
          }
        }
      }
    } catch (err: any) {
      logger.warn({ mediaUrl, err: err?.message }, 'Failed to resolve local disk buffer, falling back to HTTP URL');
    }
    return { url: mediaUrl };
  }

  private destroySessionFolder(sessionId: string): void {
    validateSessionId(sessionId, this.sessionsDir);
    const sessionPath = path.join(this.sessionsDir, sessionId);
    if (fs.existsSync(sessionPath)) {
      try {
        fs.rmSync(sessionPath, { recursive: true, force: true });
        logger.info({ sessionId }, 'Destroyed session credentials from disk');
      } catch (err: any) {
        logger.warn({ sessionId, err: err?.message }, 'Failed to delete session directory');
      }
    }
  }

  /**
   * Marks an inbound message as read (the customer sees the blue ticks) and shows "typing..." to them while the bot works.
   * Best effort: returns false (never throws) when the session is not connected or the message is not known any more. Sending the
   * reply clears "typing..." on the customer's phone by itself.
   */
  async showTyping(sessionId: string, messageId: string): Promise<boolean> {
    validateSessionId(sessionId, this.sessionsDir);
    const s = this.sessions.get(sessionId);
    const key = this.inboundKeys.get(`${sessionId}:${messageId}`);
    if (!s || s.status !== 'connected' || !key?.remoteJid) {
      return false;
    }
    try {
      await s.socket.readMessages([key]);
      await s.socket.sendPresenceUpdate('composing', key.remoteJid);
      return true;
    } catch (err: any) {
      logger.warn({ sessionId, messageId, err: err?.message }, 'Could not mark as read / show typing');
      return false;
    }
  }

  getStatusTracker(): MessageStatusTracker {
    return this.statusTracker;
  }

  async getProfilePicture(sessionId: string, target: string): Promise<{ url: string | null }> {
    validateSessionId(sessionId, this.sessionsDir);
    const s = this.sessions.get(sessionId);
    if (!s || s.status !== 'connected') {
      return { url: null };
    }

    const jid = normalizeOutboundTarget(target);
    try {
      const url = await s.socket.profilePictureUrl(jid, 'image');
      return { url: url || null };
    } catch (err: any) {
      logger.debug({ sessionId, jid, err: err?.message }, 'Profile picture not available or private');
      return { url: null };
    }
  }

  async getPresence(sessionId: string, target: string): Promise<{ presence: string; lastSeen: number | null }> {
    validateSessionId(sessionId, this.sessionsDir);
    const s = this.sessions.get(sessionId);
    if (!s || s.status !== 'connected') {
      return { presence: 'unavailable', lastSeen: null };
    }

    const jid = normalizeOutboundTarget(target);
    try {
      await s.socket.presenceSubscribe(jid);
    } catch {}

    const key = `${sessionId}:${jid}`;
    const cached = this.presences.get(key);
    if (cached) {
      const PRESENCE_STALE_TTL_MS = 60 * 1000; // 60 seconds TTL
      const isStale = Date.now() - (cached.updatedAt || 0) > PRESENCE_STALE_TTL_MS;
      if (!isStale && (cached.presence === 'available' || cached.presence === 'composing' || cached.presence === 'recording')) {
        return {
          presence: cached.presence,
          lastSeen: cached.lastSeen || null,
        };
      }
      return { presence: 'unavailable', lastSeen: cached.lastSeen || null };
    }

    return { presence: 'unavailable', lastSeen: null };
  }
}

const pinoLoggerShim = {
  level: 'silent',
  trace: () => {},
  debug: () => {},
  info: () => {},
  warn: () => {},
  error: () => {},
  fatal: () => {},
  child: () => pinoLoggerShim,
} as any;
