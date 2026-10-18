import axios from 'axios';
import fs from 'fs';
import path from 'path';
import { logger } from './logger';

export interface GatewayEvent<T = any> {
  event_id: string;
  event_type: string;
  session_id: string;
  occurred_at: string;
  payload: T;
  retry_count?: number;
  next_attempt_at?: string;
  last_error?: string;
}

export class WebhookDispatcher {
  private webhookUrl: string;
  private secret: string;
  private outboxDir: string;
  private isProcessingOutbox = false;
  private retryTimers = new Map<string, NodeJS.Timeout>();
  private sweepTimer?: NodeJS.Timeout;
  private durabilityLossCount = 0;
  private lastWriteError?: string;
  private isOutboxHealthy = true;
  private static readonly MAX_INLINE_MEDIA_BYTES = 256 * 1024; // 256 KB

  constructor(webhookUrl: string, secret: string, outboxDir = './sessions/.outbox') {
    this.webhookUrl = webhookUrl;
    this.secret = secret;
    this.outboxDir = path.resolve(outboxDir);

    if (!fs.existsSync(this.outboxDir)) {
      try {
        fs.mkdirSync(this.outboxDir, { recursive: true });
      } catch (err: any) {
        this.isOutboxHealthy = false;
        this.lastWriteError = err?.message || String(err);
        logger.error({ err: err?.message, dir: this.outboxDir }, 'Failed to create outbox directory');
      }
    }
  }

  getOutboxDir(): string {
    return this.outboxDir;
  }

  getOutboxHealth(): {
    healthy: boolean;
    outboxDir: string;
    pendingCount: number;
    durabilityLossCount: number;
    lastWriteError?: string;
  } {
    let pendingCount = 0;
    try {
      if (fs.existsSync(this.outboxDir)) {
        pendingCount = fs.readdirSync(this.outboxDir).filter((f) => f.endsWith('.json') && !f.includes('.tmp_')).length;
      }
    } catch {}

    return {
      healthy: this.isOutboxHealthy && this.durabilityLossCount === 0,
      outboxDir: this.outboxDir,
      pendingCount,
      durabilityLossCount: this.durabilityLossCount,
      lastWriteError: this.lastWriteError,
    };
  }

  private getEventFilePath(eventId: string): string {
    return path.join(this.outboxDir, `${eventId}.json`);
  }

  private boundEventForOutbox(event: GatewayEvent): GatewayEvent {
    if (!event.payload || typeof event.payload !== 'object') {
      return event;
    }

    let payloadClone: any;
    try {
      payloadClone = JSON.parse(JSON.stringify(event.payload));
    } catch {
      return event;
    }

    const boundValue = (val: any): any => {
      if (typeof val === 'string') {
        if (val.length > WebhookDispatcher.MAX_INLINE_MEDIA_BYTES) {
          return val.substring(0, WebhookDispatcher.MAX_INLINE_MEDIA_BYTES) + '... [truncated_for_outbox_durability]';
        }
        return val;
      }
      if (Array.isArray(val)) {
        return val.map(boundValue);
      }
      if (val && typeof val === 'object') {
        for (const k of Object.keys(val)) {
          val[k] = boundValue(val[k]);
        }
      }
      return val;
    };

    boundValue(payloadClone);

    return {
      ...event,
      payload: payloadClone,
    };
  }

  saveEventToOutbox(event: GatewayEvent): { persisted: boolean; error?: string } {
    try {
      if (!fs.existsSync(this.outboxDir)) {
        fs.mkdirSync(this.outboxDir, { recursive: true });
      }
      const filePath = this.getEventFilePath(event.event_id);
      const tmpPath = `${filePath}.tmp_${Date.now()}_${Math.random().toString(36).substring(2, 6)}`;
      const boundedEvent = this.boundEventForOutbox(event);
      fs.writeFileSync(tmpPath, JSON.stringify(boundedEvent, null, 2), 'utf-8');
      fs.renameSync(tmpPath, filePath);
      this.isOutboxHealthy = true;
      return { persisted: true };
    } catch (err: any) {
      const errorMsg = err?.message || String(err);
      this.durabilityLossCount++;
      this.lastWriteError = errorMsg;
      this.isOutboxHealthy = false;
      logger.error(
        { eventId: event.event_id, err: errorMsg, durabilityLossCount: this.durabilityLossCount },
        'CRITICAL: Failed to write event to durable outbox - persistence durability compromised'
      );
      return { persisted: false, error: errorMsg };
    }
  }

  private removeEventFromOutbox(eventId: string): void {
    try {
      const filePath = this.getEventFilePath(eventId);
      if (fs.existsSync(filePath)) {
        fs.unlinkSync(filePath);
      }
    } catch (err: any) {
      logger.warn({ eventId, err: err?.message }, 'Failed to remove acknowledged event from outbox');
    }
  }

  startOutboxSweep(intervalMs = 30000): void {
    if (this.sweepTimer) return;
    this.sweepTimer = setInterval(() => {
      this.sweepOutbox().catch((err) => {
        logger.error({ err: err?.message }, 'Error in outbox sweep worker');
      });
    }, intervalMs);
    if (this.sweepTimer.unref) {
      this.sweepTimer.unref();
    }
  }

  stopOutboxSweep(): void {
    if (this.sweepTimer) {
      clearInterval(this.sweepTimer);
      this.sweepTimer = undefined;
    }
    for (const [id, timer] of this.retryTimers.entries()) {
      clearTimeout(timer);
    }
    this.retryTimers.clear();
  }

  async sweepOutbox(): Promise<number> {
    if (this.isProcessingOutbox || !fs.existsSync(this.outboxDir)) return 0;
    this.isProcessingOutbox = true;
    let processedCount = 0;

    try {
      const files = fs.readdirSync(this.outboxDir);
      const now = Date.now();

      for (const file of files) {
        const filePath = path.join(this.outboxDir, file);

        // Prune stale temporary files (> 5 minutes old)
        if (file.includes('.tmp_')) {
          try {
            const stats = fs.statSync(filePath);
            if (now - stats.mtimeMs > 300000) {
              fs.unlinkSync(filePath);
              logger.debug({ file }, 'Cleaned up stale outbox temporary file');
            }
          } catch {}
          continue;
        }

        if (!file.endsWith('.json')) continue;

        try {
          const raw = fs.readFileSync(filePath, 'utf-8');
          const event: GatewayEvent = JSON.parse(raw);

          const nextAttemptTime = event.next_attempt_at ? new Date(event.next_attempt_at).getTime() : 0;
          if (now >= nextAttemptTime) {
            processedCount++;
            await this.deliverEvent(event);
          }
        } catch (err: any) {
          logger.warn({ file, err: err?.message }, 'Failed to read/deliver outbox file during sweep');
        }
      }
    } finally {
      this.isProcessingOutbox = false;
    }

    return processedCount;
  }

  async initOutbox(): Promise<void> {
    try {
      if (!fs.existsSync(this.outboxDir)) return;
      await this.sweepOutbox();
      this.startOutboxSweep();
    } catch (err: any) {
      logger.error({ err: err?.message }, 'Error during initOutbox startup recovery');
    }
  }

  async dispatch(
    eventType: string,
    sessionId: string,
    payload: any
  ): Promise<{ unknownSession?: boolean; success?: boolean; eventId: string; persisted: boolean; persistenceError?: string }> {
    const eventId = `evt_${Date.now()}_${Math.random().toString(36).substring(2, 9)}`;
    const event: GatewayEvent = {
      event_id: eventId,
      event_type: eventType,
      session_id: sessionId,
      occurred_at: new Date().toISOString(),
      payload,
      retry_count: 0,
      next_attempt_at: new Date().toISOString(),
    };

    // 1. Durably save to outbox before HTTP attempt
    const persistResult = this.saveEventToOutbox(event);

    // 2. Attempt delivery to Laravel
    const result = await this.deliverEvent(event);
    return {
      ...result,
      eventId,
      persisted: persistResult.persisted,
      persistenceError: persistResult.error,
    };
  }

  private async deliverEvent(event: GatewayEvent): Promise<{ unknownSession?: boolean; success?: boolean }> {
    try {
      logger.info({ eventType: event.event_type, sessionId: event.session_id, eventId: event.event_id }, 'Dispatching event to Laravel');
      const response = await axios.post(this.webhookUrl, event, {
        headers: {
          'Content-Type': 'application/json',
          'X-Gateway-Secret': this.secret,
        },
        timeout: 5000,
      });

      // Acknowledged by Laravel 2xx! Remove from durable outbox
      this.removeEventFromOutbox(event.event_id);

      if (response.data?.reason === 'unknown_session') {
        logger.warn({ sessionId: event.session_id }, 'Laravel backend reported unknown session');
        return { unknownSession: true, success: true };
      }

      return { unknownSession: false, success: true };
    } catch (error: any) {
      const retryCount = (event.retry_count || 0) + 1;
      event.retry_count = retryCount;
      event.last_error = error?.message || String(error);

      // Bounded exponential backoff: 1s, 2s, 4s, 8s, 16s, 32s, max 60s
      const delayMs = Math.min(60000, 1000 * Math.pow(2, Math.min(retryCount - 1, 6)));
      event.next_attempt_at = new Date(Date.now() + delayMs).toISOString();

      logger.error(
        { eventType: event.event_type, sessionId: event.session_id, eventId: event.event_id, retryCount, nextAttemptAt: event.next_attempt_at, error: event.last_error },
        'Failed to dispatch event to Laravel webhook, retaining in outbox'
      );

      // Durably save updated retry count and next_attempt_at
      const persistUpdate = this.saveEventToOutbox(event);
      if (!persistUpdate.persisted) {
        logger.warn(
          { eventId: event.event_id, err: persistUpdate.error },
          'Failed to update retry state in durable outbox, relying on in-memory timer'
        );
      }

      // Schedule in-memory retry timer for rapid recovery
      this.scheduleRetry(event, delayMs);

      return { unknownSession: false, success: false };
    }
  }

  private scheduleRetry(event: GatewayEvent, delayMs: number): void {
    if (this.retryTimers.has(event.event_id)) {
      clearTimeout(this.retryTimers.get(event.event_id)!);
    }

    const timer = setTimeout(async () => {
      this.retryTimers.delete(event.event_id);
      const filePath = this.getEventFilePath(event.event_id);
      if (fs.existsSync(filePath)) {
        await this.deliverEvent(event);
      }
    }, delayMs);

    if (timer.unref) {
      timer.unref();
    }
    this.retryTimers.set(event.event_id, timer);
  }

  cleanup(): void {
    this.stopOutboxSweep();
    for (const timer of this.retryTimers.values()) {
      clearTimeout(timer);
    }
    this.retryTimers.clear();
  }
}
