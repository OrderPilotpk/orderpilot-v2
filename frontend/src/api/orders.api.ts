import { Order, OrderStatus } from '../types';
import { apiBlob, apiClient } from './http';

interface ApiResponse<T> {
  data: T;
  message?: string;
}

export const ordersApi = {
  getOrders: async (params?: { limit?: number; status?: string; search?: string; page?: number; per_page?: number; startDate?: string; endDate?: string; includeActive?: boolean }): Promise<Order[]> => {
    const query = new URLSearchParams();
    if (params?.limit) query.set('limit', String(params.limit));
    if (params?.per_page) query.set('per_page', String(params.per_page));
    if (params?.status) query.set('status', params.status);
    if (params?.search) query.set('search', params.search);
    if (params?.page) query.set('page', String(params.page));
    if (params?.startDate) query.set('start_date', params.startDate);
    if (params?.endDate) query.set('end_date', params.endDate);
    if (params?.includeActive) query.set('include_active', '1');
    const queryString = query.toString() ? `?${query.toString()}` : '';
    const res = await apiClient<ApiResponse<Order[]>>(`/restaurant/orders${queryString}`);
    return Array.isArray(res.data) ? res.data : [];
  },

  getActiveOrdersCount: async (): Promise<number> => {
    const res = await apiClient<{ data: Order[]; meta?: { total?: number } }>('/restaurant/orders?status=active&page=1&per_page=1');
    if (typeof res?.meta?.total === 'number') {
      return res.meta.total;
    }
    return Array.isArray(res?.data) ? res.data.length : 0;
  },

  getReceiptBlob: async (orderId: string): Promise<{ blob: Blob; contentType: string }> => {
    const blob = await apiBlob(`/restaurant/orders/${orderId}/receipt`);
    return { blob, contentType: blob.type || 'application/octet-stream' };
  },

  getOrderById: async (id: string): Promise<Order | undefined> => {
    const res = await apiClient<ApiResponse<Order>>(`/restaurant/orders/${id}`);
    return res.data;
  },

  updateOrderStatus: async (id: string, status: OrderStatus): Promise<Order> => {
    const res = await apiClient<ApiResponse<Order>>(`/restaurant/orders/${id}/status`, {
      method: 'PATCH',
      body: JSON.stringify({ status }),
    });
    return res.data;
  },

  getDeliveryQuote: async (params: { area?: string; delivery_address?: string }): Promise<import('../types').DeliveryQuoteResponse> => {
    const res = await apiClient<ApiResponse<import('../types').DeliveryQuoteResponse>>('/restaurant/delivery-quote', {
      method: 'POST',
      body: JSON.stringify(params),
    });
    return res.data;
  },

  createOrder: async (newOrder: Partial<Order>): Promise<Order> => {
    const payload = {
      customer_name: newOrder.customerName,
      customer_phone: newOrder.customerPhone,
      delivery_address: newOrder.deliveryAddress,
      area: newOrder.area,
      fulfillment_type: newOrder.fulfillmentType || 'delivery',
      idempotency_key: newOrder.idempotencyKey,
      items: (newOrder.items || []).map((item) => ({
        menu_item_id: item.menuItemId,
        name: item.name,
        price: item.price,
        quantity: item.quantity,
        variant: item.variant,
        special_instructions: item.specialInstructions,
      })),
      subtotal: newOrder.subtotal,
      delivery_fee: newOrder.deliveryFee,
      discount: newOrder.discount,
      total: newOrder.total,
      payment_method: newOrder.paymentMethod,
      notes: newOrder.notes,
    };

    const headers: Record<string, string> = {};
    if (newOrder.idempotencyKey) {
      headers['Idempotency-Key'] = newOrder.idempotencyKey;
    }

    const res = await apiClient<ApiResponse<Order>>('/restaurant/orders', {
      method: 'POST',
      headers,
      body: JSON.stringify(payload),
    });

    return res.data;
  },

  verifyPayment: async (id: string): Promise<Order> => {
    const res = await apiClient<ApiResponse<Order>>(`/restaurant/orders/${id}/verify-payment`, {
      method: 'POST',
    });
    return res.data;
  },

  settleCashPayment: async (id: string): Promise<Order> => {
    const res = await apiClient<ApiResponse<Order>>(`/restaurant/orders/${id}/settle-cash`, {
      method: 'POST',
    });
    return res.data;
  },

  rejectPayment: async (id: string, rejectionReason: string): Promise<Order> => {
    const res = await apiClient<ApiResponse<Order>>(`/restaurant/orders/${id}/reject-payment`, {
      method: 'POST',
      body: JSON.stringify({ rejection_reason: rejectionReason }),
    });
    return res.data;
  },

  confirmOrder: async (id: string): Promise<Order> => {
    const res = await apiClient<ApiResponse<Order>>(`/restaurant/orders/${id}/confirm`, {
      method: 'POST',
    });
    return res.data;
  },

  unconfirmOrder: async (id: string, reason?: string): Promise<Order> => {
    const res = await apiClient<ApiResponse<Order>>(`/restaurant/orders/${id}/unconfirm`, {
      method: 'POST',
      body: JSON.stringify({ reason: reason || 'Manual unconfirm' }),
    });
    return res.data;
  },

  startPreparing: async (id: string): Promise<Order> => {
    const res = await apiClient<ApiResponse<Order>>(`/restaurant/orders/${id}/start-preparing`, {
      method: 'POST',
    });
    return res.data;
  },

  markReady: async (id: string): Promise<Order> => {
    const res = await apiClient<ApiResponse<Order>>(`/restaurant/orders/${id}/mark-ready`, {
      method: 'POST',
    });
    return res.data;
  },

  completeOrder: async (id: string): Promise<Order> => {
    const res = await apiClient<ApiResponse<Order>>(`/restaurant/orders/${id}/complete`, {
      method: 'POST',
    });
    return res.data;
  },

  cancelOrder: async (id: string, reason: string): Promise<Order> => {
    const res = await apiClient<ApiResponse<Order>>(`/restaurant/orders/${id}/cancel`, {
      method: 'POST',
      body: JSON.stringify({ reason }),
    });
    return res.data;
  },
};


