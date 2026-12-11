import { ApiError } from './http';

const API_BASE = (import.meta as any).env?.VITE_API_URL || '/api/v1';

export interface KdsOrderItem {
  id: string;
  name: string;
  quantity: number;
  variant?: string | null;
  addOns?: Array<{ name?: string } | string>;
  dealComponents?: Array<{ name?: string; quantity?: number }>;
  specialInstructions?: string | null;
}

export interface KdsOrder {
  id: string;
  orderNumber: string;
  status: 'confirmed' | 'preparing' | 'ready';
  fulfillmentType: 'dine_in' | 'delivery' | 'pickup';
  tableNumber?: string | null;
  source: 'whatsapp' | 'qr_menu' | 'web' | 'manual';
  placedAt?: string | null;
  createdAt: string;
  orderNote?: string | null;
  items: KdsOrderItem[];
}

export interface KdsSession {
  station: { id: string; name: string; active: boolean };
  business: { id: string; name: string };
}

type ApiResponse<T> = { data: T };

async function kdsRequest<T>(endpoint: string, options: RequestInit = {}): Promise<T> {
  const response = await fetch(`${API_BASE}${endpoint}`, {
    credentials: 'include',
    ...options,
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(options.headers || {}) },
  });
  if (!response.ok) {
    const body = await response.json().catch(() => ({}));
    const error = body?.error || body;
    throw new ApiError(error?.message || 'Kitchen display request failed.', response.status, error?.code);
  }
  return response.json();
}

export const kdsApi = {
  session: async () => (await kdsRequest<ApiResponse<KdsSession>>('/kds/session')).data,
  pair: async (pairingCode: string) => (await kdsRequest<ApiResponse<KdsSession>>('/kds/pair', { method: 'POST', body: JSON.stringify({ pairingCode }) })).data,
  orders: async () => (await kdsRequest<ApiResponse<KdsOrder[]>>('/kds/orders')).data ?? [],
  startPreparing: async (id: string) => (await kdsRequest<ApiResponse<KdsOrder>>(`/kds/orders/${id}/start-preparing`, { method: 'POST' })).data,
  markReady: async (id: string) => (await kdsRequest<ApiResponse<KdsOrder>>(`/kds/orders/${id}/mark-ready`, { method: 'POST' })).data,
};
