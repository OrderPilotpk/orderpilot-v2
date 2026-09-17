import { apiClient } from './http';

export interface MetricComparison {
  count?: number;
  amount?: number;
  change_pct: number;
  is_positive: boolean;
}

export interface MetricComparisonCamel {
  count?: number;
  amount?: number;
  changePct: number;
  isPositive: boolean;
}

export interface AnalyticsOverview {
  orders_today?: MetricComparison;
  revenue_today?: MetricComparison;
  customers_today?: MetricComparison;
  pending_orders_count?: number;

  ordersTodayData?: MetricComparisonCamel;
  revenueTodayData?: MetricComparisonCamel;
  customersTodayData?: MetricComparisonCamel;
  pendingOrdersCount?: number;

  revenueToday: number;
  revenueYesterday: number;
  revenueChangePct: number;
  ordersToday: number;
  ordersYesterday?: number;
  ordersChangePct?: number;
  customersToday?: number;
  customersYesterday?: number;
  customersChangePct?: number;
  activeOrders: number;
  deliveredToday?: number;
  totalConversations?: number;
  avgFulfillmentMinutes: number;
  aiHandledPercentage: number;
  humanTakeoverPercentage: number;
  ordersOverTime: { time: string; orders: number; revenue: number }[];
  topItems: { name: string; count: number; revenue: number }[];
  channelSplit: { channel: string; percentage: number; color: string }[];
}

export interface AnalyticsFilterParams {
  preset?: string;
  startDate?: string | null;
  endDate?: string | null;
}

interface ApiResponse<T> {
  data: T;
  message?: string;
}

export const analyticsApi = {
  getOverview: async (params?: AnalyticsFilterParams): Promise<AnalyticsOverview> => {
    try {
      const searchParams = new URLSearchParams();
      if (params?.preset) searchParams.set('preset', params.preset);
      if (params?.startDate) searchParams.set('start_date', params.startDate);
      if (params?.endDate) searchParams.set('end_date', params.endDate);

      const qs = searchParams.toString();
      const endpoint = qs ? `/analytics/overview?${qs}` : '/analytics/overview';
      const res = await apiClient<ApiResponse<AnalyticsOverview>>(endpoint);
      return res.data;
    } catch {
      await new Promise((r) => setTimeout(r, 60));
      return {
        orders_today: { count: 0, change_pct: 0, is_positive: true },
        revenue_today: { amount: 0, change_pct: 0, is_positive: true },
        customers_today: { count: 0, change_pct: 0, is_positive: true },
        pending_orders_count: 0,
        ordersTodayData: { count: 0, changePct: 0, isPositive: true },
        revenueTodayData: { amount: 0, changePct: 0, isPositive: true },
        customersTodayData: { count: 0, changePct: 0, isPositive: true },
        pendingOrdersCount: 0,
        revenueToday: 0,
        revenueYesterday: 0,
        revenueChangePct: 0,
        ordersToday: 0,
        ordersYesterday: 0,
        ordersChangePct: 0,
        customersToday: 0,
        customersYesterday: 0,
        customersChangePct: 0,
        activeOrders: 0,
        deliveredToday: 0,
        totalConversations: 0,
        avgFulfillmentMinutes: 15,
        aiHandledPercentage: 100,
        humanTakeoverPercentage: 0,
        ordersOverTime: [
          { time: '1:00 AM', orders: 0, revenue: 0 },
          { time: '5:00 AM', orders: 0, revenue: 0 },
          { time: '9:00 AM', orders: 0, revenue: 0 },
          { time: '1:00 PM', orders: 0, revenue: 0 },
          { time: '5:00 PM', orders: 0, revenue: 0 },
          { time: '9:00 PM', orders: 0, revenue: 0 },
        ],
        topItems: [],
        channelSplit: [
          { channel: 'WhatsApp AI', percentage: 100, color: '#16A34A' },
          { channel: 'Staff Takeover', percentage: 0, color: '#F59E0B' },
          { channel: 'Manual Entry', percentage: 0, color: '#2563EB' },
        ],
      };
    }
  },
};
