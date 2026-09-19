import { describe, it, expect, vi, beforeEach } from 'vitest';
import { ordersApi } from '../api/orders.api';
import { workspaceApi } from '../api/workspace.api';
import * as httpModule from '../api/http';

describe('QuickOrder Canonical Hardening & Zero-Fabrication', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('ordersApi.getDeliveryQuote delegates to backend canonical delivery-quote endpoint', async () => {
    const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
      data: {
        status: 'zone_match',
        fee: 180,
        min_order: 1000,
        matched_zone_id: 'zone_123',
        matched_zone_name: 'Gulberg Zone',
      },
    });

    const quote = await ordersApi.getDeliveryQuote({
      area: 'Gulberg III',
      delivery_address: 'House 5, Street 2',
    });

    expect(mockApiClient).toHaveBeenCalledWith('/restaurant/delivery-quote', {
      method: 'POST',
      body: JSON.stringify({
        area: 'Gulberg III',
        delivery_address: 'House 5, Street 2',
      }),
    });

    expect(quote.status).toBe('zone_match');
    expect(quote.fee).toBe(180);
    expect(quote.matched_zone_name).toBe('Gulberg Zone');
  });

  it('ordersApi.createOrder explicitly sends fulfillment_type and idempotency_key', async () => {
    const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
      data: { id: 'ord_123', total: 1500 },
    });

    const idempotencyKey = 'order_unique_idem_test_uuid';

    await ordersApi.createOrder({
      customerName: 'Ahmad Khan',
      customerPhone: '+923001234567',
      fulfillmentType: 'pickup',
      idempotencyKey,
      items: [
        {
          id: 'item_1',
          menuItemId: 'menu_1',
          name: 'Burger',
          price: 500,
          quantity: 2,
        },
      ],
      subtotal: 1000,
      deliveryFee: 0,
      total: 1000,
      paymentMethod: 'jazzcash',
    });

    expect(mockApiClient).toHaveBeenCalledWith(
      '/restaurant/orders',
      expect.objectContaining({
        method: 'POST',
        headers: {
          'Idempotency-Key': idempotencyKey,
        },
        body: expect.stringContaining('"fulfillment_type":"pickup"'),
      })
    );

    const callBody = JSON.parse(mockApiClient.mock.calls[0][1]!.body as string);
    expect(callBody.fulfillment_type).toBe('pickup');
    expect(callBody.idempotency_key).toBe(idempotencyKey);
    expect(callBody.payment_method).toBe('jazzcash');
  });

  it('workspaceApi does not fabricate fake AI defaults when backend returns null or unconfigured', async () => {
    vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
      data: {
        id: 'biz_123',
        name: 'Clean Workspace',
        // AI fields absent
      },
    });

    const ws = await workspaceApi.getWorkspace();

    expect(ws.aiReplyStyle).toBeNull();
    expect(ws.aiResponseLength).toBeNull();
    expect(ws.aiLanguages).toBeNull();
    expect(ws.allowHumanTakeover).toBeNull();
  });

  it('retry of order submission reuses same idempotency key', async () => {
    let callCount = 0;
    const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockImplementation(async () => {
      callCount++;
      if (callCount === 1) {
        throw new Error('Network timeout on first attempt');
      }
      return { data: { id: 'ord_success_456', total: 1000 } };
    });

    const idempotencyKey = 'order_stable_retry_key_8899';
    const payload = {
      customerName: 'Retry Customer',
      customerPhone: '+923009998877',
      fulfillmentType: 'delivery' as const,
      idempotencyKey,
      items: [],
      subtotal: 1000,
      deliveryFee: 150,
      total: 1150,
      paymentMethod: 'cod',
    };

    // First attempt fails
    await expect(ordersApi.createOrder(payload)).rejects.toThrow('Network timeout');

    // Second retry attempt uses EXACT SAME key
    const successResult = await ordersApi.createOrder(payload);
    expect(successResult.id).toBe('ord_success_456');

    expect(mockApiClient).toHaveBeenCalledTimes(2);
    const firstCallHeaders = mockApiClient.mock.calls[0][1]!.headers as Record<string, string> | undefined;
    const secondCallHeaders = mockApiClient.mock.calls[1][1]!.headers as Record<string, string> | undefined;
    expect(firstCallHeaders?.['Idempotency-Key']).toBe(idempotencyKey);
    expect(secondCallHeaders?.['Idempotency-Key']).toBe(idempotencyKey);
  });
});
