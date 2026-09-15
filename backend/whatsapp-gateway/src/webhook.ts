import axios from 'axios';
import { logger } from './logger';

export interface GatewayEvent<T = any> {
  event_id: string;
  event_type: string;
  session_id: string;
  occurred_at: string;
  payload: T;
}

export class WebhookDispatcher {
  private webhookUrl: string;
  private secret: string;

  constructor(webhookUrl: string, secret: string) {
    this.webhookUrl = webhookUrl;
    this.secret = secret;
  }

  async dispatch(eventType: string, sessionId: string, payload: any): Promise<{ unknownSession?: boolean }> {
    const event: GatewayEvent = {
      event_id: `evt_${Date.now()}_${Math.random().toString(36).substring(2, 9)}`,
      event_type: eventType,
      session_id: sessionId,
      occurred_at: new Date().toISOString(),
      payload,
    };

    try {
      logger.info({ eventType, sessionId, eventId: event.event_id }, 'Dispatching event to Laravel');
      const response = await axios.post(this.webhookUrl, event, {
        headers: {
          'Content-Type': 'application/json',
          'X-Gateway-Secret': this.secret,
        },
        timeout: 5000,
      });

      if (response.data?.reason === 'unknown_session') {
        logger.warn({ sessionId }, 'Laravel backend reported unknown session');
        return { unknownSession: true };
      }

      return { unknownSession: false };
    } catch (error: any) {
      logger.error(
        { eventType, sessionId, error: error?.message || error },
        'Failed to dispatch event to Laravel webhook'
      );
      return { unknownSession: false };
    }
  }
}
