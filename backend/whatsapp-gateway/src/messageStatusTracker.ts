import fs from 'fs';
import path from 'path';

export type NormalizedMessageStatus = 'sent' | 'delivered' | 'read' | 'failed';

export interface IStatusDeduplicator {
  hasEmitted(sessionId: string, messageId: string, status: string): boolean;
  recordEmission(sessionId: string, messageId: string, status: string): void;
  clear?(): void;
}

/**
 * In-memory status deduplicator with bounded size and TTL.
 * Implements IStatusDeduplicator so Redis can easily replace it later.
 */
export class MemoryStatusDeduplicator implements IStatusDeduplicator {
  private cache = new Map<string, number>(); // key -> timestamp
  private maxEntries: number;
  private ttlMs: number;

  constructor(maxEntries = 5000, ttlMs = 24 * 60 * 60 * 1000) {
    this.maxEntries = maxEntries;
    this.ttlMs = ttlMs;
  }

  private makeKey(sessionId: string, messageId: string, status: string): string {
    return `${sessionId}:${messageId}:${status}`;
  }

  hasEmitted(sessionId: string, messageId: string, status: string): boolean {
    const key = this.makeKey(sessionId, messageId, status);
    const ts = this.cache.get(key);
    if (!ts) return false;
    if (Date.now() - ts > this.ttlMs) {
      this.cache.delete(key);
      return false;
    }
    return true;
  }

  recordEmission(sessionId: string, messageId: string, status: string): void {
    const key = this.makeKey(sessionId, messageId, status);
    if (this.cache.size >= this.maxEntries) {
      const oldestKey = this.cache.keys().next().value;
      if (oldestKey) this.cache.delete(oldestKey);
    }
    this.cache.set(key, Date.now());
  }

  clear(): void {
    this.cache.clear();
  }
}

/**
 * Normalizes raw Baileys proto.WebMessageInfo.Status values to OrderPilot states.
 * Raw Baileys statuses:
 *   0: ERROR -> 'failed'
 *   1: PENDING -> null (ignored intermediate status)
 *   2: SERVER_ACK -> 'sent'
 *   3: DELIVERY_ACK -> 'delivered'
 *   4: READ -> 'read'
 *   5: PLAYED -> 'read'
 */
export function normalizeBaileysStatus(rawStatus: number | undefined | null): NormalizedMessageStatus | null {
  if (rawStatus === undefined || rawStatus === null) return null;
  switch (rawStatus) {
    case 0:
      return 'failed';
    case 2:
      return 'sent';
    case 3:
      return 'delivered';
    case 4:
    case 5:
      return 'read';
    default:
      return null;
  }
}

const STATUS_RANKS: Record<NormalizedMessageStatus, number> = {
  sent: 1,
  delivered: 2,
  read: 3,
  failed: 4,
};

/**
 * Enforces forward-only progression:
 * queued (0) -> sent (1) -> delivered (2) -> read (3)
 * Backward transitions (e.g. read -> delivered, delivered -> sent) or identical statuses return true (is backward / no-op).
 */
export function isBackwardTransition(
  currentStatus: string | null | undefined,
  newStatus: NormalizedMessageStatus
): boolean {
  if (!currentStatus) return false;
  if (currentStatus === newStatus) return true; // identical status is no-op
  if (currentStatus === 'read') return true; // read is terminal success, cannot downgrade
  if (currentStatus === 'delivered' && (newStatus === 'sent' || newStatus === 'failed')) return true;
  if (currentStatus === 'sent' && (newStatus === 'sent' || newStatus === 'failed')) return true;

  // Authoritative provider confirmations recover failed states
  if (currentStatus === 'failed') {
    if (newStatus === 'sent' || newStatus === 'delivered' || newStatus === 'read') {
      return false; // forward recovery
    }
    return true;
  }

  const STATUS_RANKS: Record<string, number> = {
    sent: 1,
    delivered: 2,
    read: 3,
  };

  const currentRank = STATUS_RANKS[currentStatus] || 0;
  const newRank = STATUS_RANKS[newStatus] || 0;

  return newRank <= currentRank;
}

export interface EvaluationResult {
  shouldDispatch: boolean;
  normalizedStatus: NormalizedMessageStatus | null;
  reason: string;
}

export class MessageStatusTracker {
  private deduplicator: IStatusDeduplicator;
  // Map of messageId -> { sessionId, lastStatus, timestamp }
  private outboundMessages = new Map<
    string,
    { sessionId: string; lastStatus: NormalizedMessageStatus; timestamp: number }
  >();
  private maxTracked: number;

  constructor(deduplicator?: IStatusDeduplicator, maxTracked = 5000) {
    this.deduplicator = deduplicator || new MemoryStatusDeduplicator();
    this.maxTracked = maxTracked;
  }

  trackOutboundMessage(
    sessionId: string,
    messageId: string,
    initialStatus: NormalizedMessageStatus = 'sent'
  ): void {
    if (!messageId) return;

    if (this.outboundMessages.size >= this.maxTracked) {
      const oldestKey = this.outboundMessages.keys().next().value;
      if (oldestKey) this.outboundMessages.delete(oldestKey);
    }

    this.outboundMessages.set(messageId, {
      sessionId,
      lastStatus: initialStatus,
      timestamp: Date.now(),
    });

    this.deduplicator.recordEmission(sessionId, messageId, initialStatus);
  }

  isOutboundTracked(messageId: string): boolean {
    return this.outboundMessages.has(messageId);
  }

  getLastStatus(messageId: string): NormalizedMessageStatus | null {
    return this.outboundMessages.get(messageId)?.lastStatus || null;
  }

  loadTrackedMessagesFromDisk(sessionId: string, sessionDir: string): void {
    try {
      const filePath = path.join(sessionDir, sessionId, 'tracked_outbound.json');
      if (fs.existsSync(filePath)) {
        const data = JSON.parse(fs.readFileSync(filePath, 'utf-8'));
        if (Array.isArray(data)) {
          for (const item of data) {
            if (item.messageId) {
              this.outboundMessages.set(item.messageId, {
                sessionId,
                lastStatus: item.lastStatus || 'sent',
                timestamp: item.timestamp || Date.now(),
              });
              if (item.lastStatus) {
                this.deduplicator.recordEmission(sessionId, item.messageId, item.lastStatus);
              }
            }
          }
        }
      }
    } catch {
      // Non-critical cache recovery
    }
  }

  saveTrackedMessagesToDisk(sessionId: string, sessionDir: string): void {
    try {
      const targetDir = path.join(sessionDir, sessionId);
      if (!fs.existsSync(targetDir)) return;
      const filePath = path.join(targetDir, 'tracked_outbound.json');

      const items: Array<{ messageId: string; lastStatus: NormalizedMessageStatus; timestamp: number }> = [];
      for (const [messageId, val] of this.outboundMessages.entries()) {
        if (val.sessionId === sessionId) {
          items.push({
            messageId,
            lastStatus: val.lastStatus,
            timestamp: val.timestamp,
          });
        }
      }
      // Keep only most recent 1000 on disk
      const trimmed = items.slice(-1000);
      fs.writeFileSync(filePath, JSON.stringify(trimmed), 'utf-8');
    } catch {
      // Non-critical persistence
    }
  }

  /**
   * Evaluates a Baileys update.
   * Only returns shouldDispatch=true if:
   *   - valid message ID exists
   *   - fromMe === true
   *   - message corresponds to an outbound OrderPilot message
   *   - normalized status is valid (sent, delivered, read, failed)
   *   - not backward transition and not identical status
   *   - not already emitted for (sessionId, messageId, normalizedStatus)
   */
  evaluateUpdate(
    sessionId: string,
    key: { id?: string | null; fromMe?: boolean | null; remoteJid?: string | null } | undefined,
    rawStatus: number | undefined | null
  ): EvaluationResult {
    const messageId = key?.id;

    if (!messageId) {
      return { shouldDispatch: false, normalizedStatus: null, reason: 'missing_message_id' };
    }

    if (!key?.fromMe) {
      return { shouldDispatch: false, normalizedStatus: null, reason: 'not_from_me' };
    }

    if (!this.isOutboundTracked(messageId)) {
      return { shouldDispatch: false, normalizedStatus: null, reason: 'untracked_historical_message' };
    }

    const normalized = normalizeBaileysStatus(rawStatus);
    if (!normalized) {
      return { shouldDispatch: false, normalizedStatus: null, reason: 'unrecognized_raw_status' };
    }

    const currentStatus = this.getLastStatus(messageId);
    if (currentStatus && isBackwardTransition(currentStatus, normalized)) {
      return {
        shouldDispatch: false,
        normalizedStatus: normalized,
        reason: `backward_or_identical_transition (${currentStatus} -> ${normalized})`,
      };
    }

    if (this.deduplicator.hasEmitted(sessionId, messageId, normalized)) {
      return { shouldDispatch: false, normalizedStatus: normalized, reason: 'duplicate_already_emitted' };
    }

    // Valid forward progression!
    const record = this.outboundMessages.get(messageId);
    if (record) {
      record.lastStatus = normalized;
    }
    this.deduplicator.recordEmission(sessionId, messageId, normalized);

    return { shouldDispatch: true, normalizedStatus: normalized, reason: 'valid_status_progression' };
  }
}
