import { Order, OrderStatus } from '../types';
import { mockOrders } from '../mocks/mockData';
import { apiClient } from './http';

interface ApiResponse<T> {
  data: T;
  message?: string;
}

// In-memory orders store
let ordersStore: Order[] = [];

export const ordersApi = {
  getOrders: async (): Promise<Order[]> => {
    try {
      const res = await apiClient<ApiResponse<Order[]>>('/restaurant/orders');
      if (Array.isArray(res.data)) {
        ordersStore = res.data;
        return res.data;
      }
      return [];
    } catch {
      await new Promise((r) => setTimeout(r, 60));
      return [];
    }
  },

  getOrderById: async (id: string): Promise<Order | undefined> => {
    try {
      const res = await apiClient<ApiResponse<Order>>(`/restaurant/orders/${id}`);
      return res.data;
    } catch {
      await new Promise((r) => setTimeout(r, 40));
      return ordersStore.find((o) => o.id === id);
    }
  },

  updateOrderStatus: async (id: string, status: OrderStatus): Promise<Order> => {
    try {
      const res = await apiClient<ApiResponse<Order>>(`/restaurant/orders/${id}/status`, {
        method: 'PATCH',
        body: JSON.stringify({ status }),
      });
      const index = ordersStore.findIndex((o) => o.id === id);
      if (index !== -1) {
        ordersStore[index] = res.data;
      } else {
        ordersStore = [res.data, ...ordersStore];
      }
      return res.data;
    } catch {
      await new Promise((r) => setTimeout(r, 50));
      const index = ordersStore.findIndex((o) => o.id === id);
      if (index === -1) throw new Error('Order not found');
      const updated = {
        ...ordersStore[index],
        status,
        updatedAt: new Date().toISOString(),
      };
      ordersStore[index] = updated;
      return updated;
    }
  },

  createOrder: async (newOrder: Partial<Order>): Promise<Order> => {
    try {
      const payload = {
        customer_name: newOrder.customerName,
        customer_phone: newOrder.customerPhone,
        delivery_address: newOrder.deliveryAddress,
        area: newOrder.area,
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

      const res = await apiClient<ApiResponse<Order>>('/restaurant/orders', {
        method: 'POST',
        body: JSON.stringify(payload),
      });

      ordersStore = [res.data, ...ordersStore];
      return res.data;
    } catch {
      await new Promise((r) => setTimeout(r, 80));
      const orderNumber = `#ORD-${Math.floor(1000 + Math.random() * 9000)}`;
      const created: Order = {
        id: `ord_${Date.now()}`,
        orderNumber,
        customerId: newOrder.customerId || 'cust_new',
        customerName: newOrder.customerName || 'Walk-in Customer',
        customerPhone: newOrder.customerPhone || '+92 300 0000000',
        deliveryAddress: newOrder.deliveryAddress || 'Hyderabad Counter Pickup',
        area: newOrder.area || 'Latifabad',
        status: 'new',
        items: newOrder.items || [],
        subtotal: newOrder.subtotal || 0,
        deliveryFee: newOrder.deliveryFee || 0,
        discount: newOrder.discount || 0,
        total: newOrder.total || 0,
        paymentMethod: newOrder.paymentMethod || 'cod',
        paymentStatus: 'pending',
        createdAt: new Date().toISOString(),
        updatedAt: new Date().toISOString(),
        source: 'manual',
        notes: newOrder.notes,
      };
      ordersStore = [created, ...ordersStore];
      return created;
    }
  },

  verifyPayment: async (id: string): Promise<Order> => {
    try {
      const res = await apiClient<ApiResponse<Order>>(`/restaurant/orders/${id}/verify-payment`, {
        method: 'POST',
      });
      const index = ordersStore.findIndex((o) => o.id === id);
      if (index !== -1) {
        ordersStore[index] = res.data;
      }
      return res.data;
    } catch (e: any) {
      const index = ordersStore.findIndex((o) => o.id === id);
      if (index !== -1) {
        ordersStore[index] = {
          ...ordersStore[index],
          paymentStatus: 'paid',
          status: 'confirmed',
          paymentVerifiedAt: new Date().toISOString(),
        };
        return ordersStore[index];
      }
      throw e;
    }
  },

  rejectPayment: async (id: string, rejectionReason: string): Promise<Order> => {
    try {
      const res = await apiClient<ApiResponse<Order>>(`/restaurant/orders/${id}/reject-payment`, {
        method: 'POST',
        body: JSON.stringify({ rejection_reason: rejectionReason }),
      });
      const index = ordersStore.findIndex((o) => o.id === id);
      if (index !== -1) {
        ordersStore[index] = res.data;
      }
      return res.data;
    } catch (e: any) {
      const index = ordersStore.findIndex((o) => o.id === id);
      if (index !== -1) {
        ordersStore[index] = {
          ...ordersStore[index],
          paymentStatus: 'rejected',
          paymentRejectedAt: new Date().toISOString(),
          paymentRejectionReason: rejectionReason,
        };
        return ordersStore[index];
      }
      throw e;
    }
  },
};

