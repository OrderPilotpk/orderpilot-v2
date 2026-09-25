import { useAnalytics } from '../../hooks/useAnalytics';
import { KPIStatCard } from '../../components/shared/KPIStatCard';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { formatPKR } from '../../lib/utils';
import {
  Banknote,
  ShoppingBag,
  Sparkles,
  TrendingUp,
} from 'lucide-react';
import {
  ResponsiveContainer,
  LineChart,
  Line,
  BarChart,
  Bar,
  PieChart,
  Pie,
  Cell,
  XAxis,
  YAxis,
  Tooltip,
  CartesianGrid,
} from 'recharts';

export function RestaurantAnalytics() {
  const { data, isLoading, filter } = useAnalytics(undefined, { pollingInterval: 30000 });

  if (isLoading || !data) {
    return (
      <div className="h-64 flex items-center justify-center text-slate-400 text-sm">
        Loading analytics...
      </div>
    );
  }

  const avgOrderValue = Math.round(data.revenueToday / (data.ordersToday || 1));
  const preset = filter?.preset || 'today';

  const getRevenueTitle = () => {
    switch (preset) {
      case 'today': return 'Daily Revenue';
      case 'yesterday': return "Yesterday's Revenue";
      case '7days': return 'Revenue (7 Days)';
      case '30days': return 'Revenue (30 Days)';
      case 'thisMonth': return 'Revenue (This Month)';
      case 'all': return 'All-Time Revenue';
      default: return 'Period Revenue';
    }
  };

  const getOrdersTitle = () => {
    switch (preset) {
      case 'today': return 'Total Orders Today';
      case 'yesterday': return 'Total Orders Yesterday';
      case '7days': return 'Total Orders (7 Days)';
      case '30days': return 'Total Orders (30 Days)';
      case 'thisMonth': return 'Total Orders (This Month)';
      case 'all': return 'All-Time Orders';
      default: return 'Period Orders';
    }
  };

  const getCompareSubtitle = () => {
    switch (preset) {
      case 'today': return 'vs yesterday';
      case 'yesterday': return 'vs day before';
      case '7days': return 'vs prev 7 days';
      case '30days': return 'vs prev 30 days';
      case 'thisMonth': return 'vs last month';
      default: return 'vs prev period';
    }
  };

  const getTrendTitle = () => {
    switch (preset) {
      case 'today': return 'Orders & Revenue Trend Today';
      case 'yesterday': return 'Orders & Revenue Trend Yesterday';
      case '7days': return 'Orders & Revenue Trend (Last 7 Days)';
      case '30days': return 'Orders & Revenue Trend (Last 30 Days)';
      case 'thisMonth': return 'Orders & Revenue Trend (This Month)';
      default: return 'Orders & Revenue Trend';
    }
  };

  const getTopItemsTitle = () => {
    switch (preset) {
      case 'today': return 'Top Selling Menu Items Today';
      case 'yesterday': return 'Top Selling Menu Items Yesterday';
      case '7days': return 'Top Selling Menu Items (7 Days)';
      case '30days': return 'Top Selling Menu Items (30 Days)';
      case 'thisMonth': return 'Top Selling Menu Items (This Month)';
      default: return 'Top Selling Menu Items';
    }
  };

  return (
    <div className="space-y-6">
      {/* Header */}
      <div>
        <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
          Operational Analytics
        </h1>
        <p className="text-sm text-slate-500 mt-1">
          High-level operational performance, order volume, revenue and WhatsApp AI efficiency.
        </p>
      </div>

      {/* 4 KPI Stat Cards */}
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <KPIStatCard
          title={getRevenueTitle()}
          value={formatPKR(data.revenueToday)}
          change={`${data.revenueChangePct >= 0 ? '+' : ''}${data.revenueChangePct}%`}
          changeType={data.revenueChangePct >= 0 ? 'positive' : 'negative'}
          subtitle={getCompareSubtitle()}
          icon={Banknote}
          iconColor="text-[#16A34A]"
        />
        <KPIStatCard
          title={getOrdersTitle()}
          value={`${data.ordersToday} Orders`}
          change={`${data.activeOrders} active`}
          changeType="neutral"
          subtitle={`${data.deliveredToday ?? 0} delivered`}
          icon={ShoppingBag}
          iconColor="text-blue-600"
        />
        <KPIStatCard
          title="Average Order Value"
          value={formatPKR(avgOrderValue)}
          change={`${data.revenueChangePct >= 0 ? '+' : ''}${data.revenueChangePct}%`}
          changeType={data.revenueChangePct >= 0 ? 'positive' : 'negative'}
          subtitle="AOV in period"
          icon={TrendingUp}
          iconColor="text-amber-500"
        />
        <KPIStatCard
          title="AI Automation Rate"
          value={`${data.aiHandledPercentage}%`}
          change={`${data.humanTakeoverPercentage}% Takeover`}
          changeType="positive"
          subtitle={`${data.totalConversations ?? 0} WhatsApp sessions`}
          icon={Sparkles}
          iconColor="text-purple-600"
        />
      </div>

      {/* Recharts Charts Grid */}
      <div className="grid grid-cols-1 lg:grid-cols-12 gap-6">
        {/* Left: Orders Over Time (Line Chart) */}
        <Card className="lg:col-span-7 rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] bg-white">
          <CardHeader className="p-6 pb-2">
            <CardTitle className="text-base sm:text-lg font-bold text-slate-900">{getTrendTitle()}</CardTitle>
            <p className="text-sm text-slate-500 mt-0.5">
              {preset === 'today' || preset === 'yesterday'
                ? 'Hourly order and revenue breakdown'
                : 'Timeline order and revenue breakdown'}
            </p>
          </CardHeader>
          <CardContent className="p-6 pt-4">
            <div className="h-72 w-full">
              <ResponsiveContainer width="100%" height="100%">
                <LineChart data={data.ordersOverTime}>
                  <CartesianGrid strokeDasharray="3 3" stroke="#F1F5F9" />
                  <XAxis
                    dataKey="time"
                    stroke="#94A3B8"
                    fontSize={12}
                    tickLine={false}
                  />
                  <YAxis
                    stroke="#94A3B8"
                    fontSize={12}
                    tickLine={false}
                    axisLine={false}
                  />
                  <Tooltip
                    contentStyle={{
                      backgroundColor: '#FFFFFF',
                      borderRadius: '12px',
                      border: '1px solid #E2E8F0',
                      boxShadow: '0 4px 6px -2px rgba(16, 24, 40, 0.08)',
                      fontSize: '12px',
                    }}
                    formatter={(value: any, name: string) => [
                      name === 'revenue' ? formatPKR(Number(value)) : `${value} orders`,
                      name === 'revenue' ? 'Revenue' : 'Orders',
                    ]}
                  />
                  <Line
                    type="monotone"
                    dataKey="orders"
                    stroke="#16A34A"
                    strokeWidth={3}
                    dot={{ fill: '#16A34A', r: 4 }}
                    activeDot={{ r: 6 }}
                  />
                </LineChart>
              </ResponsiveContainer>
            </div>
          </CardContent>
        </Card>

        {/* Right: AI vs Human Split (Donut Chart) */}
        <Card className="lg:col-span-5 rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] bg-white">
          <CardHeader className="p-6 pb-2">
            <CardTitle className="text-base sm:text-lg font-bold text-slate-900">Conversation Handling Split</CardTitle>
            <p className="text-sm text-slate-500 mt-0.5">
              WhatsApp AI autonomy vs staff manual takeover
            </p>
          </CardHeader>
          <CardContent className="p-6 pt-4 flex flex-col items-center justify-center">
            <div className="h-56 w-full flex items-center justify-center">
              <ResponsiveContainer width="100%" height="100%">
                <PieChart>
                  <Pie
                    data={data.channelSplit}
                    dataKey="percentage"
                    nameKey="channel"
                    cx="50%"
                    cy="50%"
                    innerRadius={55}
                    outerRadius={80}
                    paddingAngle={4}
                  >
                    {data.channelSplit.map((entry, index) => (
                      <Cell key={`cell-${index}`} fill={entry.color} />
                    ))}
                  </Pie>
                  <Tooltip
                    formatter={(value: any) => [`${value}%`, 'Share']}
                    contentStyle={{
                      borderRadius: '8px',
                      border: '1px solid #E2E8F0',
                      fontSize: '12px',
                    }}
                  />
                </PieChart>
              </ResponsiveContainer>
            </div>

            <div className="w-full grid grid-cols-3 gap-2 mt-2 pt-3 border-t border-slate-100 text-center text-xs">
              {data.channelSplit.map((ch) => (
                <div key={ch.channel}>
                  <div className="flex items-center justify-center gap-1.5 mb-1">
                    <span
                      className="w-2.5 h-2.5 rounded-full"
                      style={{ backgroundColor: ch.color }}
                    />
                    <span className="font-bold text-slate-900">{ch.percentage}%</span>
                  </div>
                  <span className="text-[10px] text-slate-400 block truncate">
                    {ch.channel}
                  </span>
                </div>
              ))}
            </div>
          </CardContent>
        </Card>

        {/* Bottom: Top Selling Menu Items (Horizontal Bar Chart) */}
        <Card className="lg:col-span-12 rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] bg-white">
          <CardHeader className="p-6 pb-2">
            <CardTitle className="text-base sm:text-lg font-bold text-slate-900">{getTopItemsTitle()}</CardTitle>
            <p className="text-sm text-slate-500 mt-0.5">
              Volume and revenue generated by best-performing dishes in period
            </p>
          </CardHeader>
          <CardContent className="p-6 pt-4">
            <div className="h-64 w-full">
              <ResponsiveContainer width="100%" height="100%">
                <BarChart
                  data={data.topItems}
                  layout="vertical"
                  margin={{ left: 40, right: 20, top: 10, bottom: 10 }}
                >
                  <CartesianGrid strokeDasharray="3 3" stroke="#F1F5F9" horizontal={false} />
                  <XAxis type="number" stroke="#94A3B8" fontSize={12} tickLine={false} />
                  <YAxis
                    dataKey="name"
                    type="category"
                    stroke="#1E293B"
                    fontSize={12}
                    tickLine={false}
                    width={180}
                  />
                  <Tooltip
                    contentStyle={{
                      borderRadius: '8px',
                      border: '1px solid #E2E8F0',
                      fontSize: '12px',
                    }}
                    formatter={(value: any, name: string) => [
                      name === 'revenue' ? formatPKR(Number(value)) : `${value} sold`,
                      name === 'revenue' ? 'Revenue' : 'Units Sold',
                    ]}
                  />
                  <Bar dataKey="count" fill="#16A34A" radius={[0, 6, 6, 0]} />
                </BarChart>
              </ResponsiveContainer>
            </div>
          </CardContent>
        </Card>
      </div>
    </div>
  );
}
