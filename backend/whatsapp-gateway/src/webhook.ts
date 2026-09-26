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

  constructor(webhookUrl: string, secret: string, outboxDir = './sessions/.outbox') {
    this.webhookUrl = webhookUrl;
    this.secret = secret;
    this.outboxDir = path.resolve(outboxDir);

    if (!fs.existsSync(this.outboxDir)) {
      try {
        fs.mkdirSync(this.outboxDir, { recursive: true });
      } catch (err: any) {
        logger.error({ err: err?.message, dir: this.outboxDir }, 'Failed to create outbox directory');
      }
    }
  }

  getOutboxDir(): string {
    return this.outboxDir;
  }

  private getEventFilePath(eventId: string): string {
    return path.join(this.outboxDir, `${eventId}.json`);
  }

  private saveEventToOutbox(event: GatewayEvent): void {
    try {
      const filePath = this.getEventFilePath(event.event_id);
      const tmpPath = `${filePath}.tmp_${Date.now()}_${Math.random().toString(36).substring(2, 6)}`;
      fs.writeFileSync(tmpPath, JSON.stringify(event, null, 2), 'utf-8');
      fs.renameSync(tmpPath, filePath);
    } catch (err: any) {
      logger.error({ eventId: event.event_id, err: err?.message }, 'Failed to write event to durable outbox');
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
        if (!file.endsWith('.json') || file.includes('.tmp_')) continue;
        const filePath = path.join(this.outboxDir, file);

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

  async dispatch(eventType: string, sessionId: string, payload: any): Promise<{ unknownSession?: boolean; success?: boolean; eventId: string }> {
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
    this.saveEventToOutbox(event);

    // 2. Attempt delivery to Laravel
    const result = await this.deliverEvent(event);
    return { ...result, eventId };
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
      this.saveEventToOutbox(event);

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
