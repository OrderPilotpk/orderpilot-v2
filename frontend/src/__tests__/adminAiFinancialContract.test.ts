import { beforeEach, describe, expect, it, vi } from 'vitest';
import { apiClient } from '../api/http';
import { commercialBillingAdminApi } from '../features/superadmin/api/commercialBillingAdminApi';

vi.mock('../api/http', () => ({
  apiClient: vi.fn(),
}));

describe('Commercial Billing Financial Caller Contract', () => {
  beforeEach(() => {
    vi.resetAllMocks();
  });

  it('sends mandatory reference in commercial collect payload', async () => {
    vi.mocked(apiClient).mockResolvedValueOnce({
      data: {
        id: 'stmt-123',
        statement_number: 'STMT-2026-09-0001',
        outstanding: { minor: 0, formatted: 'PKR 0.00', currency: 'PKR' },
      },
    });

    await commercialBillingAdminApi.collect('bus-1', 'stmt-123', {
      amount: 500,
      payment_method: 'bank_transfer',
      reference: 'REC-BANK-7711',
      notes: 'Payment collected',
    });

    expect(vi.mocked(apiClient)).toHaveBeenCalledWith(
      '/superadmin/commercial-billing/businesses/bus-1/statements/stmt-123/collections',
      {
        method: 'POST',
        body: JSON.stringify({
          amount: 500,
          payment_method: 'bank_transfer',
          reference: 'REC-BANK-7711',
          notes: 'Payment collected',
        }),
      }
    );
  });

  it('sends adjustment payload to commercial billing adjustments endpoint', async () => {
    vi.mocked(apiClient).mockResolvedValueOnce({
      data: {
        id: 'adj-123',
        type: 'credit',
        amount: 250,
      },
    });

    await commercialBillingAdminApi.addAdjustment('bus-1', {
      type: 'credit',
      amount: 250,
      reason: 'Billing dispute concession',
    });

    expect(vi.mocked(apiClient)).toHaveBeenCalledWith(
      '/superadmin/commercial-billing/businesses/bus-1/adjustments',
      {
        method: 'POST',
        body: JSON.stringify({
          type: 'credit',
          amount: 250,
          reason: 'Billing dispute concession',
        }),
      }
    );
  });
});
