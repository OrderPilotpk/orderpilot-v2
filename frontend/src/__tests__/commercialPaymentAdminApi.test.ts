import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('../api/http', () => ({
  apiBlob: vi.fn(),
  apiClient: vi.fn(),
}));

import { apiBlob, apiClient } from '../api/http';
import { commercialBillingAdminApi } from '../features/superadmin/api/commercialBillingAdminApi';

const request = vi.mocked(apiClient);
const binaryRequest = vi.mocked(apiBlob);

describe('commercial payment administration API', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('queries the paginated payment review queue with its supported filters', async () => {
    request.mockResolvedValueOnce({ data: [], meta: { current_page: 2, last_page: 3, per_page: 20, total: 41 } });

    await commercialBillingAdminApi.payments({
      page: 2,
      search: 'north',
      status: 'pending_verification',
      payment_method: 'raast',
      submitted_from: '2026-10-01',
      submitted_to: '2026-10-02',
    });

    expect(request).toHaveBeenCalledWith('/superadmin/commercial-billing/payments?page=2&search=north&status=pending_verification&payment_method=raast&submitted_from=2026-10-01T00%3A00%3A00.000Z&submitted_to=2026-10-02T23%3A59%3A59.999Z&per_page=20');
  });

  it('uses the authenticated binary helper for private payment proof', async () => {
    binaryRequest.mockResolvedValueOnce(new Blob(['proof'], { type: 'image/png' }));

    await commercialBillingAdminApi.paymentProof('payment-1');

    expect(binaryRequest).toHaveBeenCalledWith('/superadmin/commercial-billing/payments/payment-1/proof');
  });

  it('respects a caller-provided statement page size for allocation candidates', async () => {
    request.mockResolvedValueOnce({ data: [], meta: { current_page: 1, last_page: 1, per_page: 100, total: 0 } });

    await commercialBillingAdminApi.statements('business-1', { status: 'finalized', outstanding_only: true, per_page: 100, page: 2 });

    expect(request).toHaveBeenCalledWith('/superadmin/commercial-billing/businesses/business-1/statements?status=finalized&outstanding_only=1&per_page=100&page=2');
  });

  it('omits false boolean filters while serializing true consistently as 1', async () => {
    request.mockResolvedValueOnce({ data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } });

    await commercialBillingAdminApi.businesses({ outstanding_only: false });

    expect(request).toHaveBeenCalledWith('/superadmin/commercial-billing/businesses?per_page=20');
  });

  it('sends exact minor-unit allocations when verifying a payment', async () => {
    request.mockResolvedValueOnce({ data: { id: 'payment-1' } });
    const allocations = [{ statement_id: 'statement-1', amount_minor: 12500 }];

    await commercialBillingAdminApi.verifyPayment('payment-1', allocations);

    expect(request).toHaveBeenCalledWith('/superadmin/commercial-billing/payments/payment-1/verify', {
      method: 'POST',
      body: JSON.stringify({ allocations }),
    });
  });

  it('posts a required operator reason for rejection and reversal', async () => {
    request.mockResolvedValueOnce({ data: { id: 'payment-1' } }).mockResolvedValueOnce({ data: { id: 'payment-1' } });

    await commercialBillingAdminApi.rejectPayment('payment-1', 'Reference does not match the receiving account.');
    await commercialBillingAdminApi.reversePayment('payment-1', 'Bank reconciliation corrected the verification.');

    expect(request).toHaveBeenNthCalledWith(1, '/superadmin/commercial-billing/payments/payment-1/reject', { method: 'POST', body: JSON.stringify({ reason: 'Reference does not match the receiving account.' }) });
    expect(request).toHaveBeenNthCalledWith(2, '/superadmin/commercial-billing/payments/payment-1/reverse', { method: 'POST', body: JSON.stringify({ reason: 'Bank reconciliation corrected the verification.' }) });
  });
});
