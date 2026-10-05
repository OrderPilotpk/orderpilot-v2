import { apiClient } from './http';

export interface KitchenOrderItem {
  id: string;
  name: string;
  quantity: number;
  variant?: string | null;
  addOns?: Array<{ name?: string; price?: number } | string>;
  dealComponents?: Array<{ name?: string; quantity?: number }>;
  specialInstructions?: string | null;
}

export interface KitchenOrder {
  id: string;
  orderNumber: string;
  status: 'new' | 'pending' | 'confirmed' | 'preparing' | 'ready';
  fulfillmentType: 'dine_in' | 'delivery' | 'pickup';
  tableNumber?: string | null;
  source: 'whatsapp' | 'qr_menu' | 'web' | 'manual';
  placedAt?: string | null;
  createdAt: string;
  kitchenHandedOffAt?: string | null;
  orderNote?: string | null;
  items: KitchenOrderItem[];
}

type ApiResponse<T> = { data: T };

export const kitchenApi = {
  list: async (): Promise<KitchenOrder[]> =>
    (await apiClient<ApiResponse<KitchenOrder[]>>('/restaurant/kitchen/orders')).data ?? [],
  handoff: async (id: string): Promise<KitchenOrder> =>
    (await apiClient<ApiResponse<KitchenOrder>>(`/restaurant/kitchen/orders/${id}/handoff`, {
      method: 'POST',
    })).data,
};
