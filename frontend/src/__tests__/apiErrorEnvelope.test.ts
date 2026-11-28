// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { apiClient, ApiError } from '../api/http';

function respond(status: number, body: unknown) {
  vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, status, statusText: 'x', json: async () => body }));
}

async function failure(): Promise<ApiError> {
  try {
    await apiClient('/x');
  } catch (error) {
    return error as ApiError;
  }
  throw new Error('expected the request to fail');
}

afterEach(() => vi.unstubAllGlobals());

describe('apiClient error envelope', () => {
  it('keeps the plain message and the structured blockers of a blocked table close', async () => {
    const blockers = [{ code: 'ORDER_STILL_PREPARING', orderId: 'o1', orderNumber: 'OP-0007' }];
    respond(422, { error: { code: 'TABLE_SETTLEMENT_BLOCKED', message: 'Table 4 cannot be closed yet: OP-0007 is still preparing.', request_id: 'r', details: { blockers } } });
    const error = await failure();
    expect(error.message).toBe('Table 4 cannot be closed yet: OP-0007 is still preparing.');
    expect(error.code).toBe('TABLE_SETTLEMENT_BLOCKED');
    expect(error.details).toEqual({ blockers });
  });

  it('keeps the plain message and the impact of a PAYG confirmation', async () => {
    const impact = { affected_restaurants: 2 };
    respond(409, { error: { code: 'PAYG_PRICING_IMPACT_CONFIRMATION_REQUIRED', message: 'This change would move 2 existing restaurant(s) at their next order.', request_id: 'r', details: { impact } } });
    const error = await failure();
    expect(error.message).toBe('This change would move 2 existing restaurant(s) at their next order.');
    expect(error.code).toBe('PAYG_PRICING_IMPACT_CONFIRMATION_REQUIRED');
    expect(error.details).toEqual({ impact });
  });

  it('shows the plain sentence of an unchanged PAYG save and never its code', async () => {
    respond(422, { error: { code: 'PAYG_PRICING_UNCHANGED', message: 'These are already the terms in force at that time.', request_id: 'r' } });
    const error = await failure();
    expect(error.message).toBe('These are already the terms in force at that time.');
    expect(error.message).not.toContain('PAYG_PRICING');
    expect(error.code).toBe('PAYG_PRICING_UNCHANGED');
  });

  it('still reports the first field error of a validation failure', async () => {
    respond(422, { error: { code: 'VALIDATION_ERROR', message: 'The reason field is required.', request_id: 'r', details: { reason: ['The reason field is required.'] } } });
    const error = await failure();
    expect(error.message).toBe('The reason field is required.');
  });
});
