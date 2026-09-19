import { Product, EcommerceOrder, EcommerceOrderStatus, PaymentStatus } from '../types';

export const ecommerceApi = {
  // Categories API
  getCategories: async (): Promise<string[]> => {
    return [];
  },

  // Products API
  getProducts: async (): Promise<Product[]> => {
    return [];
  },

  getProductById: async (_id: string): Promise<Product | undefined> => {
    return undefined;
  },

  createProduct: async (_product: Omit<Product, 'id'>): Promise<Product> => {
    throw new Error('Ecommerce vertical is not enabled for this workspace.');
  },

  updateProduct: async (_id: string, _updates: Partial<Product>): Promise<Product> => {
    throw new Error('Ecommerce vertical is not enabled for this workspace.');
  },

  deleteProduct: async (_id: string): Promise<void> => {
    throw new Error('Ecommerce vertical is not enabled for this workspace.');
  },

  bulkImportProducts: async (
    _newProducts: Omit<Product, 'id'>[]
  ): Promise<{ imported: number }> => {
    throw new Error('Ecommerce vertical is not enabled for this workspace.');
  },

  // Ecommerce Orders API
  getOrders: async (): Promise<EcommerceOrder[]> => {
    return [];
  },

  getOrderById: async (_id: string): Promise<EcommerceOrder | undefined> => {
    return undefined;
  },

  updateOrderStatus: async (
    _id: string,
    _status: EcommerceOrderStatus
  ): Promise<EcommerceOrder> => {
    throw new Error('Ecommerce vertical is not enabled for this workspace.');
  },

  updateOrderPaymentStatus: async (
    _id: string,
    _paymentStatus: PaymentStatus
  ): Promise<EcommerceOrder> => {
    throw new Error('Ecommerce vertical is not enabled for this workspace.');
  },

  createOrder: async (
    _data: Omit<EcommerceOrder, 'id' | 'orderNumber'>
  ): Promise<EcommerceOrder> => {
    throw new Error('Ecommerce vertical is not enabled for this workspace.');
  },

  // Analytics API
  getAnalytics: async (_timeframe: 'today' | '7days' | '30days' = 'today') => {
    return {
      revenueToday: 0,
      ordersToday: 0,
      conversionRate: 0,
      avgOrderValue: 0,
      averageOrderValue: 0,
      customersToday: 0,
      aiHandledPercentage: 0,
      humanTakeoverPercentage: 0,
      revenueChange: 0,
      ordersChange: 0,
      conversionChange: 0,
      aovChange: 0,
      revenueOverTime: [] as Array<{ date: string; revenue: number; orders: number }>,
      topSellingProducts: [] as Array<{ name: string; unitsSold: number; revenue: number }>,
      revenueData: [] as Array<{ date: string; revenue: number; orders: number }>,
      topProducts: [] as Array<{ name: string; unitsSold: number; revenue: number }>,
      ordersByStatus: [] as any[],
    };
  },
};


