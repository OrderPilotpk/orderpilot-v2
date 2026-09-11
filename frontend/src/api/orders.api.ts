import { Order, OrderStatus } from '../types';
import { mockOrders } from '../mocks/mockData';

// In-memory orders store
let ordersStore = [...mockOrders];

export const ordersApi = {
  getOrders: async (): Promise<Order[]> => {
    // simulate slight latency
    await new Promise((r) => setTimeout(r, 60));
    return [...ordersStore];
  },

  getOrderById: async (id: string): Promise<Order | undefined> => {
    await new Promise((r) => setTimeout(r, 40));
    return ordersStore.find((o) => o.id === id);
  },

  updateOrderStatus: async (id: string, status: OrderStatus): Promise<Order> => {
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
  },

  createOrder: async (newOrder: Partial<Order>): Promise<Order> => {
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
  },
};
