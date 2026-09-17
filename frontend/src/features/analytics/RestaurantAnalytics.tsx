import { useAnalytics } from '../../hooks/useAnalytics';
import { KPIStatCard } from '../../components/shared/KPIStatCard';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { formatPKR } from '../../lib/utils';
import {
  Banknote,
  ShoppingBag,
  Users,
  Sparkles,
  TrendingUp,
  Percent,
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
  const { data, isLoading } = useAnalytics();

  if (isLoading || !data) {
    return (
      <div className="h-64 flex items-center justify-center text-brand-muted text-sm">
        Loading analytics...
      </div>
    );
  }

  const avgOrderValue = Math.round(data.revenueToday / (data.ordersToday || 1));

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
          title="Daily Revenue"
          value={formatPKR(data.revenueToday)}
          change={`${data.revenueChangePct >= 0 ? '+' : ''}${data.revenueChangePct}%`}
          changeType={data.revenueChangePct >= 0 ? 'positive' : 'negative'}
          subtitle="vs yesterday"
          icon={Banknote}
          iconColor="text-[#16A34A]"
        />
        <KPIStatCard
          title="Total Orders Today"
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
          subtitle="AOV today"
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
            <CardTitle className="text-base sm:text-lg font-bold text-slate-900">Orders & Revenue Trend Today</CardTitle>
            <p className="text-sm text-slate-500 mt-0.5">
              Hourly order and revenue breakdown today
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
            <CardTitle className="text-base sm:text-lg font-bold text-slate-900">Top Selling Menu Items Today</CardTitle>
            <p className="text-sm text-slate-500 mt-0.5">
              Volume and revenue generated by best-performing dishes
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
