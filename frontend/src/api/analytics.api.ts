import { apiClient } from './http';

export interface MetricComparison {
  count?: number;
  amount?: number;
  change_pct: number | null;
  changePct?: number | null;
  state?: 'positive' | 'negative' | 'neutral' | 'new_activity' | 'zero_activity';
  is_positive: boolean;
}

export interface MetricComparisonCamel {
  count?: number;
  amount?: number;
  changePct: number | null;
  state?: 'positive' | 'negative' | 'neutral' | 'new_activity' | 'zero_activity';
  isPositive: boolean;
}

export interface AnalyticsOverview {
  orders_today?: MetricComparison;
  revenue_today?: MetricComparison;
  customers_today?: MetricComparison;
  pending_orders_count?: number;
  open_orders_count?: number;
  settled_orders_count?: number;

  ordersTodayData?: MetricComparisonCamel;
  revenueTodayData?: MetricComparisonCamel;
  customersTodayData?: MetricComparisonCamel;
  pendingOrdersCount?: number;
  settledOrdersCount?: number;

  revenueToday: number;
  revenueYesterday: number;
  revenueChangePct: number | null;
  revenueState?: string;
  ordersToday: number;
  ordersYesterday?: number;
  ordersChangePct?: number | null;
  ordersState?: string;
  customersToday?: number;
  customersYesterday?: number;
  customersChangePct?: number | null;
  customersState?: string;
  activeOrders: number;
  deliveredToday?: number;
  completedToday?: number;
  totalConversations?: number;
  avgFulfillmentMinutes: number | null;
  aiHandledPercentage: number | null;
  humanTakeoverPercentage: number | null;
  ordersOverTime: { time: string; orders: number; revenue: number }[];
  topItems: { name: string; count: number; revenue: number }[];
  channelSplit: { channel: string; source?: string; count?: number; percentage: number; color: string }[];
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
