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
    const searchParams = new URLSearchParams();
    if (params?.preset) searchParams.set('preset', params.preset);
    if (params?.startDate) searchParams.set('start_date', params.startDate);
    if (params?.endDate) searchParams.set('end_date', params.endDate);

    const qs = searchParams.toString();
    const endpoint = qs ? `/analytics/overview?${qs}` : '/analytics/overview';
    const res = await apiClient<ApiResponse<AnalyticsOverview>>(endpoint);
    return res.data;
  },
};
