import { beforeEach, describe, expect, it, vi } from 'vitest';
import { apiBlob } from '../api/http';
import { ordersApi } from '../api/orders.api';

vi.mock('../api/http', () => ({
  apiClient: vi.fn(),
  apiBlob: vi.fn(),
}));

describe('ordersApi receipt transport', () => {
  beforeEach(() => vi.clearAllMocks());

  it('uses the shared authenticated binary client instead of a frontend-relative API URL', async () => {
    const blob = new Blob(['receipt'], { type: 'image/png' });
    vi.mocked(apiBlob).mockResolvedValueOnce(blob);

    await expect(ordersApi.getReceiptBlob('order-123')).resolves.toEqual({ blob, contentType: 'image/png' });
    expect(apiBlob).toHaveBeenCalledWith('/restaurant/orders/order-123/receipt');
    expect(apiBlob).not.toHaveBeenCalledWith('/api/v1/restaurant/orders/order-123/receipt');
  });
});
