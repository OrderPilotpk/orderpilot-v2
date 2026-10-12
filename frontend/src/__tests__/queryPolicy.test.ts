import { describe, expect, it } from 'vitest';
import { retryDelay, shouldRetryQuery, whatsappPollingInterval } from '../lib/queryPolicy';

describe('frontend request policies', () => {
  it('does not retry auth or validation failures, and only retries transient failures once', () => {
    expect(shouldRetryQuery(0, { status: 401 })).toBe(false);
    expect(shouldRetryQuery(0, { status: 403 })).toBe(false);
    expect(shouldRetryQuery(0, { status: 422 })).toBe(false);
    expect(shouldRetryQuery(0, { status: 503 })).toBe(true);
    expect(shouldRetryQuery(1, { status: 503 })).toBe(false);
  });

  it('uses bounded exponential retry delay', () => {
    expect(retryDelay(0)).toBe(1000);
    expect(retryDelay(1)).toBe(2000);
    expect(retryDelay(10)).toBe(30000);
  });

  it('polls WhatsApp only during transitional states or slowly when connected', () => {
    expect(whatsappPollingInterval(undefined, 'success')).toBe(false);
    expect(whatsappPollingInterval('connecting', 'success')).toBe(3000);
    expect(whatsappPollingInterval('qr_ready', 'success')).toBe(3000);
    expect(whatsappPollingInterval('connected', 'success')).toBe(60000);
    expect(whatsappPollingInterval('disconnected', 'success')).toBe(false);
    expect(whatsappPollingInterval('connected', 'error')).toBe(false);
  });
});
