import { useState } from 'react';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useEcommerce } from '../../hooks/useEcommerce';
import { KPIStatCard } from '../../components/shared/KPIStatCard';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { formatPKR } from '../../lib/utils';
import {
  Banknote,
  Package,
  Users,
  TrendingUp,
  Bot,
} from 'lucide-react';
import {
  AreaChart,
  Area,
  XAxis,
  YAxis,
  CartesianGrid,
  Tooltip,
  ResponsiveContainer,
  PieChart,
  Pie,
  Cell,
} from 'recharts';

export function EcommerceAnalytics() {
  const { currentWorkspace } = useWorkspaceStore();
  const { analytics, orders } = useEcommerce();
  const [timeframe, setTimeframe] = useState<'today' | '7days' | '30days'>('today');

  const revenueData = analytics?.revenueOverTime || [
    { date: 'Mon', revenue: 14200, orders: 5 },
    { date: 'Tue', revenue: 19800, orders: 7 },
    { date: 'Wed', revenue: 16400, orders: 6 },
    { date: 'Thu', revenue: 22100, orders: 8 },
    { date: 'Fri', revenue: 28900, orders: 11 },
    { date: 'Sat', revenue: 34500, orders: 13 },
    { date: 'Sun', revenue: 27800, orders: 10 },
  ];

  const topProducts = analytics?.topSellingProducts || [
    { name: 'Heavyweight Oversized Fleece Hoodie', unitsSold: 42, revenue: 146580 },
    { name: 'Essential Drop-Shoulder Boxy Tee', unitsSold: 38, revenue: 62700 },
    { name: 'Active Noise Cancelling Earbuds', unitsSold: 19, revenue: 104310 },
    { name: 'Relaxed Fit Pleated Chinos', unitsSold: 16, revenue: 46240 },
    { name: 'Minimalist Bifold Leather Wallet', unitsSold: 14, revenue: 27300 },
  ];

  const aiSplitData = [
    { name: 'AI Handled', value: analytics?.aiHandledPercentage ?? 92, color: '#16A34A' },
    { name: 'Human Takeover', value: analytics?.humanTakeoverPercentage ?? 8, color: '#F59E0B' },
  ];

  return (
    <div className="space-y-6 sm:space-y-8">
      {/* Header with Timeframe Filters */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              Ecommerce Analytics
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
              {currentWorkspace.name}
            </span>
          </div>
          <p className="text-sm text-slate-500 mt-1">
            Track product velocity, sales revenue, AOV, and WhatsApp AI conversion performance.
          </p>
        </div>

        {/* Timeframe Filter Buttons */}
        <div className="flex items-center gap-1.5 p-1 bg-slate-100/90 border border-slate-200/80 rounded-xl">
          {[
            { key: 'today', label: 'Today' },
            { key: '7days', label: 'Last 7 Days' },
            { key: '30days', label: 'Last 30 Days' },
          ].map((item) => (
            <button
              key={item.key}
              onClick={() => setTimeframe(item.key as any)}
              className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-all ${
                timeframe === item.key
                  ? 'bg-white text-slate-900 shadow-xs'
                  : 'text-slate-500 hover:text-slate-900'
              }`}
            >
              {item.label}
            </button>
          ))}
        </div>
      </div>

      {/* Primary KPI Row */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-4">
        <KPIStatCard
          title="Total Orders"
          value={analytics?.ordersToday ?? orders.length}
          change="+12.5%"
          changeType="positive"
          subtitle="vs previous period"
          icon={Package}
          iconColor="text-[#16A34A]"
        />
        <KPIStatCard
          title="Gross Revenue"
          value={formatPKR(analytics?.revenueToday ?? 17120)}
          change="+18.2%"
          changeType="positive"
          subtitle="vs previous period"
          icon={Banknote}
          iconColor="text-[#16A34A]"
        />
        <KPIStatCard
          title="Active Customers"
          value={analytics?.customersToday ?? 5}
          change="+6.4%"
          changeType="positive"
          subtitle="vs previous period"
          icon={Users}
          iconColor="text-blue-600"
        />
        <KPIStatCard
          title="Average Order Value"
          value={formatPKR(analytics?.averageOrderValue ?? 2853)}
          change="+4.1%"
          changeType="positive"
          subtitle="per customer basket"
          icon={TrendingUp}
          iconColor="text-purple-600"
        />
      </div>

      {/* Chart Section: Revenue & Orders */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <Card className="lg:col-span-2 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] p-6 sm:p-8">
          <CardHeader className="p-0 pb-6 flex flex-row items-center justify-between">
            <div>
              <CardTitle className="text-base font-bold text-slate-900">
                Sales Revenue Trend
              </CardTitle>
              <p className="text-xs text-slate-400 mt-0.5">
                Daily revenue trajectory (PKR)
              </p>
            </div>
          </CardHeader>
          <CardContent className="p-0">
            <div className="h-64 w-full">
              <ResponsiveContainer width="100%" height="100%">
                <AreaChart data={revenueData}>
                  <defs>
                    <linearGradient id="analyticsColorRevenue" x1="0" y1="0" x2="0" y2="1">
                      <stop offset="5%" stopColor="#16A34A" stopOpacity={0.25} />
                      <stop offset="95%" stopColor="#16A34A" stopOpacity={0} />
                    </linearGradient>
                  </defs>
                  <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#F1F5F9" />
                  <XAxis dataKey="date" tickLine={false} axisLine={{ stroke: '#E2E8F0' }} tick={{ fontSize: 11, fill: '#64748B' }} />
                  <YAxis tickLine={false} axisLine={{ stroke: '#E2E8F0' }} tick={{ fontSize: 11, fill: '#64748B' }} tickFormatter={(v) => `₨${v / 1000}k`} />
                  <Tooltip
                    formatter={(val: any) => [formatPKR(val), 'Revenue']}
                    contentStyle={{ backgroundColor: '#FFFFFF', borderRadius: '12px', border: '1px solid #E2E8F0', color: '#0F172A', fontSize: '12px', boxShadow: '0 4px 6px -1px rgba(0, 0, 0, 0.05)' }}
                  />
                  <Area type="monotone" dataKey="revenue" stroke="#16A34A" strokeWidth={2.5} fill="url(#analyticsColorRevenue)" />
                </AreaChart>
              </ResponsiveContainer>
            </div>
          </CardContent>
        </Card>

        {/* AI Conversion & Handling Split */}
        <Card className="rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] p-6 sm:p-8 flex flex-col justify-between">
          <div>
            <CardHeader className="p-0 pb-4">
              <CardTitle className="text-base font-bold text-slate-900 flex items-center gap-2">
                <Bot className="w-4 h-4 text-[#16A34A]" />
                <span>WhatsApp AI Handling</span>
              </CardTitle>
              <p className="text-xs text-slate-400 mt-0.5">
                Autonomous resolution rate
              </p>
            </CardHeader>
            <CardContent className="p-0 flex flex-col items-center justify-center my-2">
              <div className="h-44 w-44">
                <ResponsiveContainer width="100%" height="100%">
                  <PieChart>
                    <Pie
                      data={aiSplitData}
                      cx="50%"
                      cy="50%"
                      innerRadius={50}
                      outerRadius={70}
                      paddingAngle={4}
                      dataKey="value"
                    >
                      {aiSplitData.map((entry, index) => (
                        <Cell key={`cell-${index}`} fill={entry.color} />
                      ))}
                    </Pie>
                    <Tooltip
                      formatter={(val: any) => [`${val}%`, 'Split']}
                      contentStyle={{ backgroundColor: '#FFFFFF', borderRadius: '12px', border: '1px solid #E2E8F0', color: '#0F172A', fontSize: '12px' }}
                    />
                  </PieChart>
                </ResponsiveContainer>
              </div>
            </CardContent>
          </div>

          <div className="flex items-center justify-around pt-3 border-t border-slate-100 text-xs">
            <div className="flex items-center gap-1.5">
              <span className="w-2.5 h-2.5 rounded-full bg-[#16A34A]" />
              <span className="font-semibold text-slate-700">AI: {analytics?.aiHandledPercentage ?? 92}%</span>
            </div>
            <div className="flex items-center gap-1.5">
              <span className="w-2.5 h-2.5 rounded-full bg-amber-500" />
              <span className="font-semibold text-slate-700">Staff: {analytics?.humanTakeoverPercentage ?? 8}%</span>
            </div>
          </div>
        </Card>
      </div>

      {/* Top Products Table */}
      <Card className="rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] p-6 sm:p-8">
        <CardHeader className="p-0 pb-6">
          <CardTitle className="text-base font-bold text-slate-900">
            Product Performance
          </CardTitle>
          <p className="text-xs text-slate-400 mt-0.5">
            Highest revenue generating products across WhatsApp and web storefront
          </p>
        </CardHeader>
        <CardContent className="p-0">
          <div className="divide-y divide-slate-100">
            {topProducts.map((p: any, idx: number) => (
              <div key={idx} className="py-3.5 flex items-center justify-between hover:bg-slate-50/60 px-2 rounded-xl transition-colors">
                <div className="flex items-center gap-3">
                  <span className="w-6 text-center font-bold text-xs text-slate-400 font-mono">
                    #{idx + 1}
                  </span>
                  <div>
                    <p className="text-xs font-bold text-slate-900">{p.name}</p>
                    <span className="text-[11px] text-slate-400">{p.unitsSold} units sold</span>
                  </div>
                </div>
                <div className="text-right">
                  <span className="text-xs font-bold text-[#16A34A] block">
                    {formatPKR(p.revenue)}
                  </span>
                </div>
              </div>
            ))}
          </div>
        </CardContent>
      </Card>
    </div>
  );
}
