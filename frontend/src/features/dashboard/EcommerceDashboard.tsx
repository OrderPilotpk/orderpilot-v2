import { useNavigate } from 'react-router-dom';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useEcommerce } from '../../hooks/useEcommerce';
import { useUIStore } from '../../store/ui.store';
import { KPIStatCard } from '../../components/shared/KPIStatCard';
import { Button } from '../../components/ui/button';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { formatPKR, timeAgo } from '../../lib/utils';
import {
  Banknote,
  ShoppingBag,
  Clock,
  Sparkles,
  ArrowRight,
  Plus,
  MessageSquare,
  Bot,
  UserCheck,
  Eye,
  TrendingUp,
  Package,
  Users,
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
} from 'recharts';

export function EcommerceDashboard() {
  const navigate = useNavigate();
  const { currentWorkspace, currentUser } = useWorkspaceStore();
  const { orders, products, analytics } = useEcommerce();
  const { openOrderDetail, setAddProductModalOpen } = useUIStore();

  const recentOrders = orders.slice(0, 5);
  const pendingOrdersCount = orders.filter(
    (o) => o.status === 'new' || o.status === 'processing'
  ).length;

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
  ];

  const liveAiFeed = [
    {
      id: 'f1',
      icon: Bot,
      iconBg: 'bg-status-success-bg text-status-success',
      title: 'AI created Order #ORD-EC-1042',
      desc: 'Bilawal ordered Heavyweight Fleece Hoodie (L / Jet Black) to Qasimabad via COD.',
      time: '18 mins ago',
    },
    {
      id: 'f2',
      icon: Sparkles,
      iconBg: 'bg-brand-primary-light text-brand-primary',
      title: 'AI answered size availability',
      desc: 'Customer asked if Drop-Shoulder Tee is available in XL. AI confirmed 80 in stock.',
      time: '34 mins ago',
    },
    {
      id: 'f3',
      icon: UserCheck,
      iconBg: 'bg-amber-50 text-amber-700',
      title: 'Human operator takeover',
      desc: 'Operator verified bank transfer payment slip of PKR 3,300 for Ayesha Siddiqui.',
      time: '1 hr ago',
    },
    {
      id: 'f4',
      icon: Bot,
      iconBg: 'bg-status-success-bg text-status-success',
      title: 'AI shared return & exchange policy',
      desc: 'Customer inquired about 7-day doorstep size exchanges in Hyderabad.',
      time: '2 hrs ago',
    },
  ];

  return (
    <div className="space-y-6">
      {/* Welcome & Store Identity Banner */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-2 border-b border-brand-border">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
              {currentWorkspace.name}
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-brand-primary-light text-brand-primary">
              Ecommerce Hub
            </span>
          </div>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            {currentWorkspace.area}, {currentWorkspace.city} • WhatsApp AI Automated Sales & Dispatch
          </p>
        </div>

        <div className="flex items-center gap-2.5 flex-wrap">
          <Button
            onClick={() => setAddProductModalOpen(true)}
            className="text-xs h-9 gap-1.5 font-semibold bg-brand-primary hover:bg-brand-primary-hover text-white shadow-sm"
          >
            <Plus className="w-3.5 h-3.5" />
            <span>Add Product</span>
          </Button>
          <Button
            variant="outline"
            onClick={() => navigate('/orders')}
            className="text-xs h-9 gap-1.5 font-semibold text-brand-navy border-brand-border hover:bg-brand-bg"
          >
            <Package className="w-3.5 h-3.5 text-brand-primary" />
            <span>View All Orders</span>
          </Button>
        </div>
      </div>

      {/* Primary KPIs */}
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <KPIStatCard
          title="Orders Today"
          value={analytics?.ordersToday ?? orders.length}
          change="+14.8%"
          changeType="positive"
          subtitle="vs yesterday"
          icon={Package}
        />
        <KPIStatCard
          title="Revenue Today"
          value={formatPKR(analytics?.revenueToday ?? 17120)}
          change="+22.4%"
          changeType="positive"
          subtitle="vs yesterday"
          icon={Banknote}
        />
        <KPIStatCard
          title="Customers Today"
          value={analytics?.customersToday ?? 5}
          change="+8.5%"
          changeType="positive"
          subtitle="vs yesterday"
          icon={Users}
        />
        <KPIStatCard
          title="Pending Orders"
          value={pendingOrdersCount}
          subtitle="needs fulfillment"
          icon={Clock}
        />
      </div>

      {/* Secondary Row: Revenue Overview & Orders Over Time Charts */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {/* Revenue Overview (AreaChart) */}
        <Card className="lg:col-span-2 border-brand-border bg-white shadow-subtle">
          <CardHeader className="flex flex-row items-center justify-between pb-2 border-b border-brand-border">
            <div>
              <CardTitle className="text-base font-bold text-brand-navy">
                Revenue Overview
              </CardTitle>
              <p className="text-xs text-brand-muted">
                Daily order volume and cashflow (PKR)
              </p>
            </div>
            <div className="flex items-center gap-1.5 text-xs text-brand-primary font-semibold">
              <TrendingUp className="w-3.5 h-3.5" />
              <span>+18.5% Growth</span>
            </div>
          </CardHeader>
          <CardContent className="pt-4">
            <div className="h-64 w-full">
              <ResponsiveContainer width="100%" height="100%">
                <AreaChart data={revenueData} margin={{ top: 10, right: 10, left: 0, bottom: 0 }}>
                  <defs>
                    <linearGradient id="colorRevenue" x1="0" y1="0" x2="0" y2="1">
                      <stop offset="5%" stopColor="#16A34A" stopOpacity={0.25} />
                      <stop offset="95%" stopColor="#16A34A" stopOpacity={0.0} />
                    </linearGradient>
                  </defs>
                  <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#F1F5F9" />
                  <XAxis dataKey="date" tickLine={false} axisLine={false} tick={{ fontSize: 11, fill: '#64748B' }} />
                  <YAxis tickLine={false} axisLine={false} tick={{ fontSize: 11, fill: '#64748B' }} tickFormatter={(v) => `₨${v / 1000}k`} />
                  <Tooltip
                    formatter={(val: any) => [formatPKR(val), 'Revenue']}
                    contentStyle={{ backgroundColor: '#081D2A', borderRadius: '8px', border: 'none', color: '#fff', fontSize: '12px' }}
                  />
                  <Area type="monotone" dataKey="revenue" stroke="#16A34A" strokeWidth={2.5} fillOpacity={1} fill="url(#colorRevenue)" />
                </AreaChart>
              </ResponsiveContainer>
            </div>
          </CardContent>
        </Card>

        {/* Orders Over Time (BarChart) */}
        <Card className="border-brand-border bg-white shadow-subtle">
          <CardHeader className="pb-2 border-b border-brand-border">
            <CardTitle className="text-base font-bold text-brand-navy">
              Orders Over Time
            </CardTitle>
            <p className="text-xs text-brand-muted">
              Weekly confirmed orders
            </p>
          </CardHeader>
          <CardContent className="pt-4">
            <div className="h-64 w-full">
              <ResponsiveContainer width="100%" height="100%">
                <BarChart data={revenueData} margin={{ top: 10, right: 10, left: -20, bottom: 0 }}>
                  <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#F1F5F9" />
                  <XAxis dataKey="date" tickLine={false} axisLine={false} tick={{ fontSize: 11, fill: '#64748B' }} />
                  <YAxis tickLine={false} axisLine={false} tick={{ fontSize: 11, fill: '#64748B' }} />
                  <Tooltip
                    formatter={(val: any) => [val, 'Orders']}
                    contentStyle={{ backgroundColor: '#081D2A', borderRadius: '8px', border: 'none', color: '#fff', fontSize: '12px' }}
                  />
                  <Bar dataKey="orders" fill="#081D2A" radius={[4, 4, 0, 0]} />
                </BarChart>
              </ResponsiveContainer>
            </div>
          </CardContent>
        </Card>
      </div>

      {/* Tertiary Row: Recent Orders, Top Products & WhatsApp AI Activity */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {/* Recent Orders (2 cols) */}
        <Card className="lg:col-span-2 border-brand-border bg-white shadow-subtle">
          <CardHeader className="flex flex-row items-center justify-between pb-3 border-b border-brand-border">
            <div>
              <CardTitle className="text-base font-bold text-brand-navy">
                Recent Ecommerce Orders
              </CardTitle>
              <p className="text-xs text-brand-muted">
                Incoming orders from WhatsApp storefront
              </p>
            </div>
            <Button
              variant="ghost"
              size="sm"
              onClick={() => navigate('/orders')}
              className="text-xs text-brand-primary gap-1 font-semibold"
            >
              <span>View Table</span>
              <ArrowRight className="w-3 h-3" />
            </Button>
          </CardHeader>
          <CardContent className="p-0">
            <div className="divide-y divide-slate-100">
              {recentOrders.map((order) => (
                <div
                  key={order.id}
                  onClick={() => openOrderDetail(order.id)}
                  className="p-4 flex items-center justify-between hover:bg-brand-bg/50 cursor-pointer transition-colors"
                >
                  <div className="flex items-center gap-3 min-w-0">
                    <div className="w-10 h-10 rounded-xl bg-brand-primary-light flex items-center justify-center text-brand-primary shrink-0">
                      <Package className="w-5 h-5" />
                    </div>
                    <div className="min-w-0">
                      <div className="flex items-center gap-2">
                        <span className="font-bold text-xs text-brand-navy">
                          {order.orderNumber}
                        </span>
                        <span
                          className={`text-[10px] font-semibold px-2 py-0.5 rounded-full ${
                            order.status === 'new'
                              ? 'bg-blue-50 text-blue-700'
                              : order.status === 'confirmed'
                              ? 'bg-emerald-50 text-emerald-700'
                              : 'bg-amber-50 text-amber-700'
                          }`}
                        >
                          {order.status}
                        </span>
                      </div>
                      <p className="text-xs text-brand-muted truncate mt-0.5">
                        {order.customerName} • {order.items.map((i) => `${i.quantity}x ${i.name}`).join(', ')}
                      </p>
                    </div>
                  </div>

                  <div className="text-right shrink-0 ml-4">
                    <span className="font-bold text-xs text-brand-navy block">
                      {formatPKR(order.total)}
                    </span>
                    <span className="text-[10px] text-brand-muted">
                      {timeAgo(order.createdAt)}
                    </span>
                  </div>
                </div>
              ))}
            </div>
          </CardContent>
        </Card>

        {/* WhatsApp AI Activity Feed (1 col) */}
        <Card className="border-brand-border bg-white shadow-subtle flex flex-col justify-between">
          <CardHeader className="pb-3 border-b border-brand-border">
            <div className="flex items-center justify-between">
              <CardTitle className="text-base font-bold text-brand-navy flex items-center gap-2">
                <Bot className="w-4 h-4 text-brand-primary" />
                <span>WhatsApp AI Activity</span>
              </CardTitle>
              <span className="w-2 h-2 rounded-full bg-status-success animate-pulse" />
            </div>
            <p className="text-xs text-brand-muted">
              Live automated interactions for {currentWorkspace.name}
            </p>
          </CardHeader>
          <CardContent className="p-4 space-y-3.5 flex-1">
            {liveAiFeed.map((item) => {
              const Icon = item.icon;
              return (
                <div key={item.id} className="flex items-start gap-2.5">
                  <div className={`p-1.5 rounded-lg ${item.iconBg} shrink-0 mt-0.5`}>
                    <Icon className="w-3.5 h-3.5" />
                  </div>
                  <div className="min-w-0 flex-1">
                    <div className="flex items-center justify-between gap-1">
                      <p className="text-xs font-bold text-brand-navy leading-tight">
                        {item.title}
                      </p>
                      <span className="text-[10px] text-brand-muted shrink-0">
                        {item.time}
                      </span>
                    </div>
                    <p className="text-[11px] text-brand-muted mt-0.5 leading-relaxed">
                      {item.desc}
                    </p>
                  </div>
                </div>
              );
            })}
          </CardContent>
          <div className="p-4 pt-0 border-t border-brand-border bg-brand-bg/20 rounded-b-xl">
            <Button
              variant="outline"
              size="sm"
              onClick={() => navigate('/inbox')}
              className="w-full text-xs font-semibold h-8 bg-white"
            >
              <MessageSquare className="w-3 h-3 mr-1 text-brand-primary" />
              Open WhatsApp Inbox
            </Button>
          </div>
        </Card>
      </div>

      {/* Top Selling Products List */}
      <Card className="border-brand-border bg-white shadow-subtle">
        <CardHeader className="flex flex-row items-center justify-between pb-3 border-b border-brand-border">
          <div>
            <CardTitle className="text-base font-bold text-brand-navy">
              Top Selling Products
            </CardTitle>
            <p className="text-xs text-brand-muted">
              Fastest moving catalog inventory on WhatsApp
            </p>
          </div>
          <Button
            variant="ghost"
            size="sm"
            onClick={() => navigate('/products')}
            className="text-xs text-brand-primary gap-1 font-semibold"
          >
            <span>View Catalog ({products.length})</span>
            <ArrowRight className="w-3 h-3" />
          </Button>
        </CardHeader>
        <CardContent className="p-4">
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
            {topProducts.map((prod, idx) => (
              <div
                key={idx}
                className="p-3.5 rounded-xl border border-brand-border bg-brand-bg/30 flex items-center justify-between"
              >
                <div>
                  <p className="text-xs font-bold text-brand-navy truncate">
                    {prod.name}
                  </p>
                  <p className="text-[11px] text-brand-muted mt-0.5">
                    {prod.unitsSold} units dispatched
                  </p>
                </div>
                <div className="text-right shrink-0">
                  <span className="text-xs font-bold text-brand-primary block">
                    {formatPKR(prod.revenue)}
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
