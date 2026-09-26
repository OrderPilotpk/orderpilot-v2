import { beforeEach, describe, expect, it, vi } from 'vitest';
import { apiClient } from '../api/http';
import { adminAiApi } from '../features/superadmin/ai/api/adminAiApi';

vi.mock('../api/http', () => ({
  apiClient: vi.fn(),
}));

describe('Super Admin Financial Idempotency Caller Contract', () => {
  beforeEach(() => {
    vi.resetAllMocks();
  });

  it('sends mandatory reference in prepaid addBudget payload', async () => {
    vi.mocked(apiClient).mockResolvedValueOnce({
      data: {
        id: 'entry-123',
        amount_minor: 500000,
        currency: 'PKR',
        entry_type: 'top_up',
        reference: 'TXN-TOPUP-9988',
        created_at: '2026-09-26T12:00:00Z',
      },
    });

    const result = await adminAiApi.addBudget('bus-1', {
      amount: '5000.00',
      entry_type: 'top_up',
      notes: 'Initial allocation',
      reference: 'TXN-TOPUP-9988',
    });

    expect(vi.mocked(apiClient)).toHaveBeenCalledWith(
      '/superadmin/businesses/bus-1/ai/budget-entries',
      {
        method: 'POST',
        body: JSON.stringify({
          amount: '5000.00',
          entry_type: 'top_up',
          notes: 'Initial allocation',
          reference: 'TXN-TOPUP-9988',
        }),
      }
    );
    expect(result.data.reference).toBe('TXN-TOPUP-9988');
  });

  it('sends mandatory reference in manual recordCollection payload', async () => {
    vi.mocked(apiClient).mockResolvedValueOnce({
      data: {
        id: 'stmt-123',
        statement_number: 'STMT-2026-09-0001',
        settled_amount: { amount: '500.00', currency: 'PKR', display_minor: 50000 },
        outstanding_amount: { amount: '500.00', currency: 'PKR', display_minor: 50000 },
      },
    });

    const result = await adminAiApi.recordCollection('bus-1', 'stmt-123', {
      amount_minor: 50000,
      payment_method: 'bank_transfer',
      reference: 'REC-BANK-7711',
      notes: 'Half payment',
    });

    expect(vi.mocked(apiClient)).toHaveBeenCalledWith(
      '/superadmin/businesses/bus-1/ai/statements/stmt-123/collections',
      {
        method: 'POST',
        body: JSON.stringify({
          amount_minor: 50000,
          payment_method: 'bank_transfer',
          reference: 'REC-BANK-7711',
          notes: 'Half payment',
        }),
      }
    );
    expect(result.statement_number).toBe('STMT-2026-09-0001');
  });
});
