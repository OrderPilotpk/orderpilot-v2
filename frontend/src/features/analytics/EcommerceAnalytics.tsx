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
  UserCheck,
  ShoppingBag,
} from 'lucide-react';
import {
  AreaChart,
  Area,
  XAxis,
  YAxis,
  CartesianGrid,
  Tooltip,
  ResponsiveContainer,
  BarChart,
  Bar,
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
    <div className="space-y-6">
      {/* Header with Timeframe Filters */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-2 border-b border-brand-border">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
              Ecommerce Analytics
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-brand-primary-light text-brand-primary">
              {currentWorkspace.name}
            </span>
          </div>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            Track product velocity, sales revenue, AOV, and WhatsApp AI conversion performance.
          </p>
        </div>

        {/* Timeframe Filter Buttons */}
        <div className="flex items-center gap-1.5 p-1 bg-white border border-brand-border rounded-xl">
          {[
            { key: 'today', label: 'Today' },
            { key: '7days', label: 'Last 7 Days' },
            { key: '30days', label: 'Last 30 Days' },
          ].map((item) => (
            <button
              key={item.key}
              onClick={() => setTimeframe(item.key as any)}
              className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-colors ${
                timeframe === item.key
                  ? 'bg-brand-navy text-white shadow-sm'
                  : 'text-brand-slate hover:bg-brand-bg'
              }`}
            >
              {item.label}
            </button>
          ))}
        </div>
      </div>

      {/* Primary KPI Row */}
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <KPIStatCard
          title="Total Orders"
          value={analytics?.ordersToday ?? orders.length}
          change="+12.5%"
          changeType="positive"
          subtitle="vs previous period"
          icon={Package}
        />
        <KPIStatCard
          title="Gross Revenue"
          value={formatPKR(analytics?.revenueToday ?? 17120)}
          change="+18.2%"
          changeType="positive"
          subtitle="vs previous period"
          icon={Banknote}
        />
        <KPIStatCard
          title="Active Customers"
          value={analytics?.customersToday ?? 5}
          change="+6.4%"
          changeType="positive"
          subtitle="vs previous period"
          icon={Users}
        />
        <KPIStatCard
          title="Average Order Value"
          value={formatPKR(analytics?.averageOrderValue ?? 2853)}
          change="+4.1%"
          changeType="positive"
          subtitle="per customer basket"
          icon={TrendingUp}
        />
      </div>

      {/* Chart Section: Revenue & Orders */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <Card className="lg:col-span-2 border-brand-border bg-white shadow-subtle">
          <CardHeader className="pb-2 border-b border-brand-border">
            <CardTitle className="text-base font-bold text-brand-navy">
              Sales Revenue Trend
            </CardTitle>
            <p className="text-xs text-brand-muted">
              Daily revenue trajectory (PKR)
            </p>
          </CardHeader>
          <CardContent className="pt-4">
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
                  <XAxis dataKey="date" tickLine={false} axisLine={false} tick={{ fontSize: 11, fill: '#64748B' }} />
                  <YAxis tickLine={false} axisLine={false} tick={{ fontSize: 11, fill: '#64748B' }} tickFormatter={(v) => `₨${v / 1000}k`} />
                  <Tooltip
                    formatter={(val: any) => [formatPKR(val), 'Revenue']}
                    contentStyle={{ backgroundColor: '#081D2A', borderRadius: '8px', border: 'none', color: '#fff', fontSize: '12px' }}
                  />
                  <Area type="monotone" dataKey="revenue" stroke="#16A34A" strokeWidth={2.5} fill="url(#analyticsColorRevenue)" />
                </AreaChart>
              </ResponsiveContainer>
            </div>
          </CardContent>
        </Card>

        {/* AI Conversion & Handling Split */}
        <Card className="border-brand-border bg-white shadow-subtle">
          <CardHeader className="pb-2 border-b border-brand-border">
            <CardTitle className="text-base font-bold text-brand-navy flex items-center gap-2">
              <Bot className="w-4 h-4 text-brand-primary" />
              <span>WhatsApp AI Handling</span>
            </CardTitle>
            <p className="text-xs text-brand-muted">
              Autonomous resolution rate
            </p>
          </CardHeader>
          <CardContent className="pt-4 flex flex-col items-center justify-center">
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
                    contentStyle={{ backgroundColor: '#081D2A', borderRadius: '8px', border: 'none', color: '#fff', fontSize: '12px' }}
                  />
                </PieChart>
              </ResponsiveContainer>
            </div>
            <div className="flex items-center gap-6 mt-3 text-xs">
              <div className="flex items-center gap-1.5">
                <span className="w-3 h-3 rounded-full bg-brand-primary" />
                <span className="font-semibold text-brand-navy">AI: {analytics?.aiHandledPercentage ?? 92}%</span>
              </div>
              <div className="flex items-center gap-1.5">
                <span className="w-3 h-3 rounded-full bg-amber-500" />
                <span className="font-semibold text-brand-navy">Staff: {analytics?.humanTakeoverPercentage ?? 8}%</span>
              </div>
            </div>
          </CardContent>
        </Card>
      </div>

      {/* Top Products Table */}
      <Card className="border-brand-border bg-white shadow-subtle">
        <CardHeader className="pb-3 border-b border-brand-border">
          <CardTitle className="text-base font-bold text-brand-navy">
            Product Performance
          </CardTitle>
          <p className="text-xs text-brand-muted">
            Highest revenue generating products across WhatsApp and web storefront
          </p>
        </CardHeader>
        <CardContent className="p-0">
          <div className="divide-y divide-slate-100">
            {topProducts.map((p, idx) => (
              <div key={idx} className="p-4 flex items-center justify-between hover:bg-brand-bg/40">
                <div className="flex items-center gap-3">
                  <span className="w-6 text-center font-bold text-xs text-brand-muted">
                    #{idx + 1}
                  </span>
                  <div>
                    <p className="text-xs font-bold text-brand-navy">{p.name}</p>
                    <span className="text-[11px] text-brand-muted">{p.unitsSold} units sold</span>
                  </div>
                </div>
                <div className="text-right">
                  <span className="text-xs font-bold text-brand-primary block">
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
