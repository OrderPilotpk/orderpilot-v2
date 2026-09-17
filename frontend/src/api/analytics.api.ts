import { apiClient } from './http';

export interface AnalyticsOverview {
  revenueToday: number;
  revenueYesterday: number;
  revenueChangePct: number;
  ordersToday: number;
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
        revenueToday: 0,
        revenueYesterday: 0,
        revenueChangePct: 0,
        ordersToday: 0,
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
