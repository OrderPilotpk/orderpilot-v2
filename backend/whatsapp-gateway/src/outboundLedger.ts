import fs from 'fs';
import path from 'path';
import crypto from 'crypto';

export type OutboundAttemptStatus = 'pending' | 'sending' | 'sent' | 'delivered' | 'read' | 'uncertain' | 'failed';

export interface OutboundAttempt {
  sessionId: string;
  clientMessageId: string;
  recipient: string;
  status: OutboundAttemptStatus;
  claimToken?: string;
  providerMessageId?: string;
  lastError?: string;
  createdAt: number;
  updatedAt: number;
  leaseUntil?: number;
}

export interface ClaimResult {
  granted: boolean;
  status: OutboundAttemptStatus;
  claimToken?: string;
  providerMessageId?: string;
  reason?: string;
}

export class OutboundSendLedger {
  private baseSessionsDir: string;
  // Cache of sessionId -> Map<clientMessageId, OutboundAttempt>
  private sessionLedgers = new Map<string, Map<string, OutboundAttempt>>();
  // Synchronous lock map to serialize concurrent claims per session + clientMessageId
  private claimLocks = new Map<string, Promise<ClaimResult>>();
  // Track sessions whose journal file failed read or parse to fail closed without wiping disk
  private corruptedSessions = new Set<string>();

  constructor(baseSessionsDir?: string) {
    this.baseSessionsDir = baseSessionsDir || path.resolve(__dirname, '../sessions');
  }

  private getFilePath(sessionId: string): string {
    return path.join(this.baseSessionsDir, sessionId, 'outbound_ledger.json');
  }

  private getSessionMap(sessionId: string): Map<string, OutboundAttempt> {
    let map = this.sessionLedgers.get(sessionId);
    if (!map) {
      map = new Map<string, OutboundAttempt>();
      this.sessionLedgers.set(sessionId, map);
    }
    return map;
  }

  public isCorrupted(sessionId: string): boolean {
    return this.corruptedSessions.has(sessionId);
  }

  public async load(sessionId: string): Promise<void> {
    const filePath = this.getFilePath(sessionId);
    const map = this.getSessionMap(sessionId);

    if (!fs.existsSync(filePath)) {
      this.corruptedSessions.delete(sessionId);
      map.clear();
      return;
    }

    try {
      const content = fs.readFileSync(filePath, 'utf8');
      const data = JSON.parse(content);
      map.clear();
      let needsSave = false;

      for (const [key, raw] of Object.entries<any>(data)) {
        const attempt: OutboundAttempt = {
          sessionId,
          clientMessageId: raw.clientMessageId || key,
          recipient: raw.recipient || '',
          status: raw.status || 'pending',
          claimToken: raw.claimToken,
          providerMessageId: raw.providerMessageId,
          lastError: raw.lastError,
          createdAt: raw.createdAt || Date.now(),
          updatedAt: raw.updatedAt || Date.now(),
          leaseUntil: raw.leaseUntil,
        };

        // CRASH RECOVERY: interrupted 'sending' attempts on restart transition to 'uncertain'
        if (attempt.status === 'sending') {
          attempt.status = 'uncertain';
          attempt.lastError = 'crash_recovery_uncertain';
          attempt.updatedAt = Date.now();
          needsSave = true;
        }

        map.set(key, attempt);
      }

      this.corruptedSessions.delete(sessionId);

      if (needsSave) {
        this.saveSync(sessionId);
      }
    } catch (err: any) {
      // Fail closed: mark corrupted and refuse to overwrite or erase existing disk journal
      this.corruptedSessions.add(sessionId);
    }
  }

  private saveSync(sessionId: string): void {
    if (this.corruptedSessions.has(sessionId)) {
      throw new Error(`Refusing to overwrite corrupted outbound ledger for session ${sessionId}`);
    }

    const filePath = this.getFilePath(sessionId);
    const dir = path.dirname(filePath);
    if (!fs.existsSync(dir)) {
      fs.mkdirSync(dir, { recursive: true });
    }

    const map = this.getSessionMap(sessionId);
    const obj: Record<string, OutboundAttempt> = {};
    for (const [k, v] of map.entries()) {
      obj[k] = v;
    }

    const tempPath = `${filePath}.tmp.${Date.now()}.${crypto.randomBytes(4).toString('hex')}`;
    fs.writeFileSync(tempPath, JSON.stringify(obj, null, 2), 'utf8');
    fs.renameSync(tempPath, filePath);
  }

  public get(sessionId: string, clientMessageId: string): OutboundAttempt | undefined {
    return this.getSessionMap(sessionId).get(clientMessageId);
  }

  public async claim(
    sessionId: string,
    clientMessageId: string,
    recipient: string,
    _content?: string
  ): Promise<ClaimResult> {
    if (this.corruptedSessions.has(sessionId)) {
      return {
        granted: false,
        status: 'failed',
        reason: 'corrupt_journal_unreadable',
      };
    }

    const lockKey = `${sessionId}:${clientMessageId}`;

    // If an in-process claim is already running synchronously for this exact key, await it
    const activeLock = this.claimLocks.get(lockKey);
    if (activeLock) {
      const prevResult = await activeLock;
      if (prevResult.granted) {
        // While the lock was executing, the first attempt won the claim
        return {
          granted: false,
          status: 'sending',
          reason: 'send_in_progress',
        };
      }
      return prevResult;
    }

    const claimPromise: Promise<ClaimResult> = (async (): Promise<ClaimResult> => {
      const map = this.getSessionMap(sessionId);
      if (map.size === 0 && !this.corruptedSessions.has(sessionId)) {
        await this.load(sessionId);
      }

      if (this.corruptedSessions.has(sessionId)) {
        return {
          granted: false,
          status: 'failed',
          reason: 'corrupt_journal_unreadable',
        };
      }

      const existing = map.get(clientMessageId);
      if (existing) {
        if (existing.status === 'sent' || existing.status === 'delivered' || existing.status === 'read') {
          return {
            granted: false,
            status: existing.status,
            providerMessageId: existing.providerMessageId,
          };
        }
        if (existing.status === 'uncertain') {
          return {
            granted: false,
            status: 'uncertain',
            reason: existing.lastError || 'uncertain_outcome',
          };
        }
        if (existing.status === 'failed') {
          return {
            granted: false,
            status: 'failed',
            reason: existing.lastError || 'previous_send_failed',
          };
        }
        if (existing.status === 'sending') {
          const isLeaseActive = existing.leaseUntil && Date.now() < existing.leaseUntil;
          if (isLeaseActive) {
            return {
              granted: false,
              status: 'sending',
              reason: 'send_in_progress',
            };
          }
          // Expired lease without acknowledgment transitions to uncertain! Prohibit auto resend!
          existing.status = 'uncertain';
          existing.lastError = 'lease_expired_without_acknowledgment';
          existing.updatedAt = Date.now();
          this.saveSync(sessionId);
          return {
            granted: false,
            status: 'uncertain',
            reason: 'lease_expired_without_acknowledgment',
          };
        }
      }

      // Grant new claim in 'sending' state
      const token = crypto.randomUUID();
      const newAttempt: OutboundAttempt = {
        sessionId,
        clientMessageId,
        recipient,
        status: 'sending',
        claimToken: token,
        createdAt: Date.now(),
        updatedAt: Date.now(),
        leaseUntil: Date.now() + 30000, // 30s lease
      };

      map.set(clientMessageId, newAttempt);
      this.saveSync(sessionId);

      return {
        granted: true,
        status: 'sending',
        claimToken: token,
      };
    })();

    this.claimLocks.set(lockKey, claimPromise);

    try {
      return await claimPromise;
    } finally {
      this.claimLocks.delete(lockKey);
    }
  }

  public async markSent(sessionId: string, clientMessageId: string, providerMessageId: string): Promise<void> {
    if (this.corruptedSessions.has(sessionId)) {
      return;
    }
    const map = this.getSessionMap(sessionId);
    const entry = map.get(clientMessageId);
    if (entry) {
      // Do not downgrade delivered or read to sent; preserve providerMessageId if missing
      if (entry.status === 'read' || entry.status === 'delivered') {
        if (providerMessageId && !entry.providerMessageId) {
          entry.providerMessageId = providerMessageId;
          entry.updatedAt = Date.now();
          this.saveSync(sessionId);
        }
        return;
      }
      entry.status = 'sent';
      entry.providerMessageId = providerMessageId;
      entry.updatedAt = Date.now();
      entry.leaseUntil = undefined;
      this.saveSync(sessionId);
    } else {
      map.set(clientMessageId, {
        sessionId,
        clientMessageId,
        recipient: '',
        status: 'sent',
        providerMessageId,
        createdAt: Date.now(),
        updatedAt: Date.now(),
      });
      this.saveSync(sessionId);
    }
  }

  public async markUncertain(sessionId: string, clientMessageId: string, error: string): Promise<void> {
    if (this.corruptedSessions.has(sessionId)) {
      return;
    }
    const map = this.getSessionMap(sessionId);
    const entry = map.get(clientMessageId);
    if (entry) {
      // Monotonic guard: never overwrite completed states (sent, delivered, read) with uncertain
      if (entry.status === 'sent' || entry.status === 'delivered' || entry.status === 'read') {
        return;
      }
      entry.status = 'uncertain';
      entry.lastError = error;
      entry.updatedAt = Date.now();
      entry.leaseUntil = undefined;
      this.saveSync(sessionId);
    }
  }

  public async markFailed(sessionId: string, clientMessageId: string, error: string): Promise<void> {
    if (this.corruptedSessions.has(sessionId)) {
      return;
    }
    const map = this.getSessionMap(sessionId);
    const entry = map.get(clientMessageId);
    if (entry) {
      // Monotonic guard: never overwrite completed (sent, delivered, read) or uncertain states with failed
      if (entry.status === 'sent' || entry.status === 'delivered' || entry.status === 'read' || entry.status === 'uncertain') {
        return;
      }
      entry.status = 'failed';
      entry.lastError = error;
      entry.updatedAt = Date.now();
      entry.leaseUntil = undefined;
      this.saveSync(sessionId);
    }
  }

  public async reconcileStatus(
    sessionId: string,
    identifier: string,
    newStatus: OutboundAttemptStatus,
    providerMessageId?: string
  ): Promise<void> {
    if (this.corruptedSessions.has(sessionId)) {
      return;
    }
    const map = this.getSessionMap(sessionId);
    let entry = map.get(identifier);

    // If identifier is providerMessageId, search by providerMessageId
    if (!entry) {
      for (const e of map.values()) {
        if (e.providerMessageId === identifier) {
          entry = e;
          break;
        }
      }
    }

    if (entry) {
      // Terminal / Monotonic guards:
      // 1. Never downgrade terminal completed states (read, delivered, sent) to uncertain or failed
      const isCompleted = entry.status === 'sent' || entry.status === 'delivered' || entry.status === 'read';
      if (isCompleted && (newStatus === 'uncertain' || newStatus === 'failed')) {
        return;
      }
      // 2. Never downgrade read to delivered or sent
      if (entry.status === 'read' && (newStatus === 'delivered' || newStatus === 'sent')) {
        return;
      }
      // 3. Never downgrade delivered to sent
      if (entry.status === 'delivered' && newStatus === 'sent') {
        return;
      }

      entry.status = newStatus;
      if (providerMessageId) {
        entry.providerMessageId = providerMessageId;
      }
      entry.updatedAt = Date.now();
      entry.leaseUntil = undefined;
      this.saveSync(sessionId);
    }
  }
}
