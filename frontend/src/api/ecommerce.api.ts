import { Product, EcommerceOrder, EcommerceOrderStatus, PaymentStatus } from '../types';
import {
  mockProducts,
  mockEcommerceOrders,
  mockEcommerceAnalytics,
  mockEcommerceCategories,
} from '../mocks/mockData';

let productsStore: Product[] = [...mockProducts];
let ordersStore: EcommerceOrder[] = [...mockEcommerceOrders];

export const ecommerceApi = {
  // ==========================================
  // Categories API
  // ==========================================
  getCategories: async (): Promise<string[]> => {
    await new Promise((r) => setTimeout(r, 20));
    return [...mockEcommerceCategories];
  },

  // ==========================================
  // Products API
  // ==========================================
  getProducts: async (): Promise<Product[]> => {
    await new Promise((r) => setTimeout(r, 60));
    return [...productsStore];
  },

  getProductById: async (id: string): Promise<Product | undefined> => {
    await new Promise((r) => setTimeout(r, 30));
    return productsStore.find((p) => p.id === id);
  },

  createProduct: async (product: Omit<Product, 'id'>): Promise<Product> => {
    await new Promise((r) => setTimeout(r, 80));
    const created: Product = {
      ...product,
      id: `prod_${Date.now()}`,
      createdAt: new Date().toISOString(),
      updatedAt: new Date().toISOString(),
    };
    productsStore = [created, ...productsStore];
    return created;
  },

  updateProduct: async (id: string, updates: Partial<Product>): Promise<Product> => {
    await new Promise((r) => setTimeout(r, 70));
    const idx = productsStore.findIndex((p) => p.id === id);
    if (idx === -1) throw new Error('Product not found');
    productsStore[idx] = {
      ...productsStore[idx],
      ...updates,
      updatedAt: new Date().toISOString(),
    };
    return { ...productsStore[idx] };
  },

  deleteProduct: async (id: string): Promise<void> => {
    await new Promise((r) => setTimeout(r, 50));
    productsStore = productsStore.filter((p) => p.id !== id);
  },

  bulkImportProducts: async (
    newProducts: Omit<Product, 'id'>[]
  ): Promise<{ imported: number }> => {
    await new Promise((r) => setTimeout(r, 120));
    const createdItems: Product[] = newProducts.map((item, idx) => ({
      ...item,
      id: `prod_csv_${Date.now()}_${idx}`,
      createdAt: new Date().toISOString(),
      updatedAt: new Date().toISOString(),
    }));
    productsStore = [...createdItems, ...productsStore];
    return { imported: createdItems.length };
  },

  // ==========================================
  // Ecommerce Orders API
  // ==========================================
  getOrders: async (): Promise<EcommerceOrder[]> => {
    await new Promise((r) => setTimeout(r, 60));
    return [...ordersStore];
  },

  getOrderById: async (id: string): Promise<EcommerceOrder | undefined> => {
    await new Promise((r) => setTimeout(r, 30));
    return ordersStore.find((o) => o.id === id);
  },

  updateOrderStatus: async (
    id: string,
    status: EcommerceOrderStatus
  ): Promise<EcommerceOrder> => {
    await new Promise((r) => setTimeout(r, 70));
    const order = ordersStore.find((o) => o.id === id);
    if (!order) throw new Error('Order not found');
    order.status = status;
    order.updatedAt = new Date().toISOString();
    return { ...order };
  },

  updateOrderPaymentStatus: async (
    id: string,
    paymentStatus: PaymentStatus
  ): Promise<EcommerceOrder> => {
    await new Promise((r) => setTimeout(r, 70));
    const order = ordersStore.find((o) => o.id === id);
    if (!order) throw new Error('Order not found');
    order.paymentStatus = paymentStatus;
    order.updatedAt = new Date().toISOString();
    return { ...order };
  },

  createOrder: async (
    data: Omit<EcommerceOrder, 'id' | 'orderNumber'>
  ): Promise<EcommerceOrder> => {
    await new Promise((r) => setTimeout(r, 90));
    const created: EcommerceOrder = {
      ...data,
      id: `ord_ec_${Date.now()}`,
      orderNumber: `#ORD-EC-${Math.floor(1000 + Math.random() * 8999)}`,
      createdAt: new Date().toISOString(),
      updatedAt: new Date().toISOString(),
    };
    ordersStore = [created, ...ordersStore];
    return created;
  },

  // ==========================================
  // Analytics API
  // ==========================================
  getAnalytics: async (_timeframe: 'today' | '7days' | '30days' = 'today') => {
    await new Promise((r) => setTimeout(r, 50));
    return { ...mockEcommerceAnalytics };
  },
};
