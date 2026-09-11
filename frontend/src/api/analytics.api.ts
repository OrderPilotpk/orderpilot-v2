export interface AnalyticsOverview {
  revenueToday: number;
  revenueYesterday: number;
  revenueChangePct: number;
  ordersToday: number;
  activeOrders: number;
  avgFulfillmentMinutes: number;
  aiHandledPercentage: number;
  humanTakeoverPercentage: number;
  ordersOverTime: { time: string; orders: number; revenue: number }[];
  topItems: { name: string; count: number; revenue: number }[];
  channelSplit: { channel: string; percentage: number; color: string }[];
}

export const analyticsApi = {
  getOverview: async (): Promise<AnalyticsOverview> => {
    await new Promise((r) => setTimeout(r, 60));
    return {
      revenueToday: 54320,
      revenueYesterday: 48900,
      revenueChangePct: 11.2,
      ordersToday: 29,
      activeOrders: 6,
      avgFulfillmentMinutes: 18,
      aiHandledPercentage: 86,
      humanTakeoverPercentage: 14,
      ordersOverTime: [
        { time: '1:00 PM', orders: 2, revenue: 3400 },
        { time: '3:00 PM', orders: 4, revenue: 6800 },
        { time: '5:00 PM', orders: 3, revenue: 5100 },
        { time: '7:00 PM', orders: 7, revenue: 13500 },
        { time: '9:00 PM', orders: 9, revenue: 17200 },
        { time: '11:00 PM', orders: 4, revenue: 8320 },
      ],
      topItems: [
        { name: 'Classic Smash Beef Burger', count: 38, revenue: 32300 },
        { name: 'Crispy Double Cheese Zinger', count: 29, revenue: 20010 },
        { name: 'Cheesy Jalapeno Loaded Fries', count: 24, revenue: 11760 },
        { name: 'Spicy Buffalo Wings', count: 18, revenue: 10620 },
        { name: 'Mint Margarita Cooler', count: 31, revenue: 7750 },
      ],
      channelSplit: [
        { channel: 'WhatsApp AI', percentage: 76, color: '#16A34A' },
        { channel: 'Staff Takeover', percentage: 14, color: '#F59E0B' },
        { channel: 'Manual Entry', percentage: 10, color: '#2563EB' },
      ],
    };
  },
};
