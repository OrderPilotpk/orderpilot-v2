import { useState, useMemo } from 'react';
import { useNavigate } from 'react-router-dom';
import {
  Building2,
  Users,
  Receipt,
  CircleDollarSign,
  MessageSquare,
  Cpu,
  TrendingUp,
  AlertCircle,
  ArrowRight,
  ShieldCheck,
  CheckCircle2,
} from 'lucide-react';
import {
  LineChart,
  Line,
  XAxis,
  YAxis,
  CartesianGrid,
  Tooltip,
  ResponsiveContainer,
  PieChart,
  Pie,
  Cell,
  BarChart,
  Bar,
  Legend,
} from 'recharts';
import { AdminHeader } from '../components/AdminHeader';
import { AdminStatCard } from '../components/AdminStatCard';
import { StatusBadge } from '../components/StatusBadge';
import { BusinessTypeBadge } from '../components/BusinessTypeBadge';
import {
  MOCK_BUSINESSES,
  MOCK_USERS,
  MOCK_WHATSAPP_CONNECTIONS,
  MOCK_AI_USAGES,
  MOCK_ACTIVITY_LOGS,
  BusinessType,
} from '../mock/mockAdminData';

import { useSuperAdminOverview, useSuperAdminHealth } from '../../../hooks/useSuperAdmin';

export function DashboardPage() {
  const navigate = useNavigate();
  const [dateRange, setDateRange] = useState('last_30');
  const [selectedType, setSelectedType] = useState<BusinessType | 'all'>('all');
  const [growthTimeframe, setGrowthTimeframe] = useState<'7d' | '14d' | '30d'>('30d');

  // Real API Queries
  const { data: overviewData } = useSuperAdminOverview();
  const { data: healthData } = useSuperAdminHealth();

  const apiKpis = overviewData?.kpis;
  const apiTypeCounts = (overviewData as any)?.businesses_by_type;
  const apiGrowthTrend = (overviewData as any)?.growth_trend;
  const apiPlatformActivity = (overviewData as any)?.platform_activity;

  // Filter businesses by selected business type
  const filteredBusinesses = useMemo(() => {
    if (selectedType === 'all') return MOCK_BUSINESSES;
    return MOCK_BUSINESSES.filter((b) => b.type === selectedType);
  }, [selectedType]);

  // Real recent businesses from backend or fallback to local set
  const displayRecentBusinesses = useMemo(() => {
    if (overviewData?.recent_businesses && overviewData.recent_businesses.length > 0) {
      return overviewData.recent_businesses.map((b: any) => ({
        id: b.id,
        name: b.name,
        type: (b.type || 'restaurant') as BusinessType,
        ownerName: b.owner_name || 'N/A',
        plan: 'Pro',
        whatsappStatus: (b.whatsapp_status || 'connected') as any,
        status: b.is_active ? ('active' as const) : ('suspended' as const),
        joinedAt: b.created_at ? new Date(b.created_at).toLocaleDateString() : 'Recent',
      }));
    }
    return filteredBusinesses.slice(0, 6);
  }, [overviewData, filteredBusinesses]);

  // Dynamic KPI Aggregations (Merging Real API data with UI fallback)
  const totalBusinessesCount = apiKpis?.total_businesses ?? (selectedType === 'all' ? 127 : filteredBusinesses.length * 10);
  const activeCount = apiKpis?.active_businesses ?? (selectedType === 'all' ? 112 : Math.round(totalBusinessesCount * 0.88));
  const trialCount = selectedType === 'all' ? 8 : Math.round(totalBusinessesCount * 0.06);
  const suspendedCount = apiKpis?.suspended_businesses ?? (selectedType === 'all' ? 4 : Math.round(totalBusinessesCount * 0.03));
  const expiredCount = selectedType === 'all' ? 3 : Math.round(totalBusinessesCount * 0.03);

  const totalUsersCount = apiKpis?.total_users ?? (selectedType === 'all' ? 421 : filteredBusinesses.length * 35);
  const totalTransactionsCount = apiKpis?.total_orders ?? (selectedType === 'all' ? 3842 : filteredBusinesses.reduce((acc, b) => acc + b.metrics.totalTransactions, 0));
  const monthlyRevenue = apiKpis?.total_revenue ?? (selectedType === 'all' ? 635000 : filteredBusinesses.length * 52000);
  const whatsappConnectedCount = apiKpis?.whatsapp_connected ?? (selectedType === 'all' ? 103 : Math.round(totalBusinessesCount * 0.81));
  const aiConversationsCount = apiKpis?.ai_conversations ?? (selectedType === 'all' ? 14820 : filteredBusinesses.reduce((acc, b) => acc + b.metrics.customersCount * 4, 0));

  // Growth Line Chart Data (Dynamic API stream or fallback)
  const growthData = useMemo(() => {
    if (apiGrowthTrend && apiGrowthTrend.length > 0) {
      const daysCount = growthTimeframe === '7d' ? 7 : growthTimeframe === '14d' ? 14 : 30;
      return apiGrowthTrend.slice(-daysCount).map((item: any) => ({
        date: item.date,
        businesses: item.businesses,
      }));
    }
    if (growthTimeframe === '7d') {
      return [
        { date: 'Sep 09', businesses: 120 },
        { date: 'Sep 10', businesses: 122 },
        { date: 'Sep 11', businesses: 123 },
        { date: 'Sep 12', businesses: 124 },
        { date: 'Sep 13', businesses: 125 },
        { date: 'Sep 14', businesses: 126 },
        { date: 'Sep 15', businesses: 127 },
      ];
    }
    if (growthTimeframe === '14d') {
      return [
        { date: 'Sep 02', businesses: 112 },
        { date: 'Sep 04', businesses: 115 },
        { date: 'Sep 06', businesses: 118 },
        { date: 'Sep 08', businesses: 120 },
        { date: 'Sep 10', businesses: 122 },
        { date: 'Sep 12', businesses: 124 },
        { date: 'Sep 15', businesses: 127 },
      ];
    }
    return [
      { date: 'Aug 16', businesses: 94 },
      { date: 'Aug 21', businesses: 101 },
      { date: 'Aug 26', businesses: 108 },
      { date: 'Aug 31', businesses: 114 },
      { date: 'Sep 05', businesses: 119 },
      { date: 'Sep 10', businesses: 122 },
      { date: 'Sep 15', businesses: 127 },
    ];
  }, [apiGrowthTrend, growthTimeframe]);

  // Businesses by Type Donut Chart Data (Dynamic API Data with Fallback)
  const typeDonutData = useMemo(() => {
    if (apiTypeCounts) {
      return [
        { name: 'Restaurant', value: apiTypeCounts.restaurant ?? 0, color: '#f97316' },
        { name: 'Salon', value: apiTypeCounts.salon ?? 0, color: '#ec4899' },
        { name: 'Clinic', value: apiTypeCounts.clinic ?? 0, color: '#14b8a6' },
        { name: 'Ecommerce', value: apiTypeCounts.ecommerce ?? 0, color: '#3b82f6' },
        { name: 'Agency', value: apiTypeCounts.agency ?? 0, color: '#a855f7' },
        { name: 'Other', value: apiTypeCounts.other ?? 0, color: '#64748b' },
      ];
    }
    return [
      { name: 'Restaurant', value: 54, color: '#f97316' },
      { name: 'Salon', value: 18, color: '#ec4899' },
      { name: 'Clinic', value: 16, color: '#14b8a6' },
      { name: 'Ecommerce', value: 14, color: '#3b82f6' },
      { name: 'Agency', value: 8, color: '#a855f7' },
      { name: 'Other', value: 17, color: '#64748b' },
    ];
  }, [apiTypeCounts]);

  // Platform Activity Bar Chart Data (Dynamic API stream or fallback)
  const platformActivityData = useMemo(() => {
    if (apiPlatformActivity && apiPlatformActivity.length > 0) {
      return apiPlatformActivity;
    }
    return [
      { day: 'Mon', aiConversations: 1820, whatsappMessages: 3200, transactions: 510 },
      { day: 'Tue', aiConversations: 2100, whatsappMessages: 3650, transactions: 580 },
      { day: 'Wed', aiConversations: 1950, whatsappMessages: 3400, transactions: 530 },
      { day: 'Thu', aiConversations: 2300, whatsappMessages: 3980, transactions: 620 },
      { day: 'Fri', aiConversations: 2450, whatsappMessages: 4100, transactions: 690 },
      { day: 'Sat', aiConversations: 2200, whatsappMessages: 3800, transactions: 610 },
      { day: 'Sun', aiConversations: 2000, whatsappMessages: 3500, transactions: 540 },
    ];
  }, [apiPlatformActivity]);

  // Meaningful System Alerts
  const systemAlerts = [
    { id: 'alt-1', title: 'New business registered', desc: 'Creative Studio (Agency) signed up for 14-day trial', type: 'info', time: '20 min ago' },
    { id: 'alt-2', title: 'WhatsApp disconnected', desc: 'TechStore PK session unlinked from handset handset', type: 'warning', time: '3 hours ago' },
    { id: 'alt-3', title: 'Plan upgraded', desc: 'The Grand Biryani upgraded from Starter to Pro plan', type: 'success', time: '4 hours ago' },
    { id: 'alt-4', title: 'Subscription expired', desc: 'Skin & Glow Clinic subscription lapsed without renewal', type: 'danger', time: '1 day ago' },
  ];

  return (
    <div className="space-y-6">
      {/* Header */}
      <AdminHeader
        title="Welcome back, Super Admin"
        subtitle="Here's what's happening across all businesses."
        dateRange={dateRange}
        onDateRangeChange={setDateRange}
        selectedType={selectedType}
        onTypeChange={setSelectedType}
      />

      {/* 6 KPI Cards Grid */}
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
        <AdminStatCard
          title="Total Businesses"
          value={totalBusinessesCount}
          icon={Building2}
          iconColor="text-brand-primary"
          onClick={() => navigate('/admin/businesses')}
          breakdown={
            <div className="flex items-center justify-between text-xs">
              <span className="text-emerald-600 font-semibold">{activeCount} Active</span>
              <span className="text-amber-600 font-semibold">{trialCount} Trial</span>
              <span className="text-rose-600 font-semibold">{suspendedCount} Suspended</span>
              <span className="text-slate-500 font-semibold">{expiredCount} Expired</span>
            </div>
          }
        />

        <AdminStatCard
          title="Total Users"
          value={totalUsersCount}
          subtitle="Staff & owner accounts platform-wide"
          icon={Users}
          iconColor="text-blue-600"
          onClick={() => navigate('/admin/users')}
        />

        <AdminStatCard
          title="Transactions / Requests"
          value={totalTransactionsCount.toLocaleString()}
          subtitle="Orders (Rest/Ecom) &bull; Bookings &bull; Appointments &bull; Inquiries"
          icon={Receipt}
          iconColor="text-purple-600"
          onClick={() => navigate('/admin/businesses')}
        />

        <AdminStatCard
          title="Monthly Subscription Revenue"
          value={`Rs. ${monthlyRevenue.toLocaleString()}`}
          subtitle="Platform subscription revenue from businesses"
          icon={CircleDollarSign}
          iconColor="text-emerald-600"
          onClick={() => navigate('/admin/plans')}
        />

        <AdminStatCard
          title="WhatsApp Connected"
          value={`${whatsappConnectedCount} / ${totalBusinessesCount}`}
          subtitle="Businesses with live Meta/QR WhatsApp gateway"
          icon={MessageSquare}
          iconColor="text-teal-600"
          onClick={() => navigate('/admin/whatsapp')}
        />

        <AdminStatCard
          title="AI Conversations"
          value={aiConversationsCount.toLocaleString()}
          subtitle="Automated customer interactions this month"
          icon={Cpu}
          iconColor="text-indigo-600"
          onClick={() => navigate('/admin/ai-usage')}
        />
      </div>

      {/* Charts Row */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {/* Business Growth Line Chart */}
        <div className="lg:col-span-2 bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
            <div>
              <h2 className="text-base font-bold text-brand-navy flex items-center gap-2">
                <TrendingUp className="w-4 h-4 text-brand-primary" /> Business Growth
              </h2>
              <p className="text-xs text-brand-muted">New registered businesses over time</p>
            </div>
            <div className="flex items-center gap-1 bg-brand-bg border border-brand-border p-0.5 rounded-lg text-xs font-semibold">
              {(['7d', '14d', '30d'] as const).map((tf) => (
                <button
                  key={tf}
                  onClick={() => setGrowthTimeframe(tf)}
                  className={`px-2.5 py-1 rounded-md transition-colors ${
                    growthTimeframe === tf ? 'bg-white text-brand-navy shadow-xs' : 'text-brand-muted hover:text-brand-navy'
                  }`}
                >
                  {tf}
                </button>
              ))}
            </div>
          </div>

          <div className="h-64 w-full">
            <ResponsiveContainer width="100%" height="100%">
              <LineChart data={growthData} margin={{ top: 10, right: 10, left: 0, bottom: 0 }}>
                <CartesianGrid strokeDasharray="3 3" stroke="#f1f5f9" />
                <XAxis dataKey="date" tick={{ fontSize: 11, fill: '#64748b' }} />
                <YAxis tick={{ fontSize: 11, fill: '#64748b' }} domain={['dataMin - 5', 'dataMax + 5']} />
                <Tooltip
                  contentStyle={{
                    backgroundColor: '#ffffff',
                    borderColor: '#e2e8f0',
                    borderRadius: '12px',
                    boxShadow: '0 10px 25px -5px rgba(0,0,0,0.1)',
                    fontSize: '12px',
                    color: '#0f172a',
                  }}
                  itemStyle={{ color: '#0f172a', fontWeight: 600 }}
                  labelStyle={{ color: '#64748b', fontWeight: 700, marginBottom: '4px' }}
                />
                <Line type="monotone" dataKey="businesses" name="Businesses" stroke="#16a34a" strokeWidth={2.5} dot={{ r: 4 }} />
              </LineChart>
            </ResponsiveContainer>
          </div>
        </div>

        {/* Businesses by Type Donut Chart */}
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4 flex flex-col justify-between">
          <div className="border-b border-brand-border/60 pb-3">
            <h2 className="text-base font-bold text-brand-navy">Businesses by Type</h2>
            <p className="text-xs text-brand-muted">Vertical distribution across platform</p>
          </div>

          <div className="h-52 w-full flex items-center justify-center">
            <ResponsiveContainer width="100%" height="100%">
              <PieChart>
                <Pie
                  data={typeDonutData}
                  cx="50%"
                  cy="50%"
                  innerRadius={55}
                  outerRadius={75}
                  paddingAngle={3}
                  dataKey="value"
                >
                  {typeDonutData.map((entry, index) => (
                    <Cell key={`cell-${index}`} fill={entry.color} />
                  ))}
                </Pie>
                <Tooltip
                  contentStyle={{
                    backgroundColor: '#ffffff',
                    borderColor: '#e2e8f0',
                    borderRadius: '12px',
                    boxShadow: '0 10px 25px -5px rgba(0,0,0,0.1)',
                    fontSize: '12px',
                    color: '#0f172a',
                  }}
                  itemStyle={{ color: '#0f172a', fontWeight: 600 }}
                  labelStyle={{ color: '#64748b', fontWeight: 700 }}
                />
              </PieChart>
            </ResponsiveContainer>
          </div>

          <div className="grid grid-cols-2 gap-2 text-xs pt-2 border-t border-brand-border/50">
            {typeDonutData.map((item) => (
              <div key={item.name} className="flex items-center gap-2">
                <span className="w-2.5 h-2.5 rounded-full shrink-0" style={{ backgroundColor: item.color }} />
                <span className="text-brand-muted font-medium truncate">{item.name}:</span>
                <span className="font-bold text-brand-navy">{item.value}</span>
              </div>
            ))}
          </div>
        </div>
      </div>

      {/* Platform Activity Chart */}
      <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
        <div className="border-b border-brand-border/60 pb-3 flex items-center justify-between">
          <div>
            <h2 className="text-base font-bold text-brand-navy">Platform Activity Volume</h2>
            <p className="text-xs text-brand-muted">Daily comparison of AI conversations, WhatsApp messages, and business transactions</p>
          </div>
          <span className="text-xs font-semibold px-2.5 py-1 rounded-lg bg-brand-bg text-brand-navy border border-brand-border">
            This Week
          </span>
        </div>

        <div className="h-64 w-full">
          <ResponsiveContainer width="100%" height="100%">
            <BarChart data={platformActivityData} margin={{ top: 10, right: 10, left: 0, bottom: 0 }}>
              <CartesianGrid strokeDasharray="3 3" stroke="#f1f5f9" />
              <XAxis dataKey="day" tick={{ fontSize: 11, fill: '#64748b' }} />
              <YAxis tick={{ fontSize: 11, fill: '#64748b' }} />
              <Tooltip
                cursor={{ fill: 'rgba(241, 245, 249, 0.7)' }}
                contentStyle={{
                  backgroundColor: '#ffffff',
                  borderColor: '#e2e8f0',
                  borderRadius: '12px',
                  boxShadow: '0 10px 25px -5px rgba(0,0,0,0.1)',
                  fontSize: '12px',
                  color: '#0f172a',
                }}
                itemStyle={{ color: '#0f172a', fontWeight: 600 }}
                labelStyle={{ color: '#64748b', fontWeight: 700, marginBottom: '4px' }}
              />
              <Legend wrapperStyle={{ fontSize: '12px', paddingTop: '10px' }} />
              <Bar dataKey="aiConversations" name="AI Conversations" fill="#6366f1" radius={[4, 4, 0, 0]} />
              <Bar dataKey="whatsappMessages" name="WhatsApp Messages" fill="#14b8a6" radius={[4, 4, 0, 0]} />
              <Bar dataKey="transactions" name="Transactions / Orders" fill="#16a34a" radius={[4, 4, 0, 0]} />
            </BarChart>
          </ResponsiveContainer>
        </div>
      </div>

      {/* Bottom Row: Recent Businesses Table + System Alerts */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {/* Recent Businesses Table */}
        <div className="lg:col-span-2 bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
            <div>
              <h2 className="text-base font-bold text-brand-navy">Recent Businesses</h2>
              <p className="text-xs text-brand-muted">Latest registered business accounts</p>
            </div>
            <button
              onClick={() => navigate('/admin/businesses')}
              className="text-xs font-semibold text-brand-primary hover:text-brand-primary-hover flex items-center gap-1"
            >
              View All Businesses <ArrowRight className="w-3.5 h-3.5" />
            </button>
          </div>

          <div className="overflow-x-auto">
            <table className="w-full text-left text-xs">
              <thead>
                <tr className="border-b border-brand-border text-[11px] font-bold uppercase text-brand-muted">
                  <th className="py-2.5 px-3">Business</th>
                  <th className="py-2.5 px-3">Type</th>
                  <th className="py-2.5 px-3">Owner</th>
                  <th className="py-2.5 px-3">Plan</th>
                  <th className="py-2.5 px-3">WhatsApp</th>
                  <th className="py-2.5 px-3">Status</th>
                  <th className="py-2.5 px-3 text-right">Joined</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-brand-border/50">
                {displayRecentBusinesses.map((b) => (
                  <tr
                    key={b.id}
                    onClick={() => navigate(`/admin/businesses/${b.id}`)}
                    className="hover:bg-brand-bg/60 cursor-pointer transition-colors"
                  >
                    <td className="py-3 px-3 font-semibold text-brand-navy">
                      <div>
                        <span>{b.name}</span>
                        <span className="block text-[10px] font-mono text-brand-muted font-normal">{b.id}</span>
                      </div>
                    </td>
                    <td className="py-3 px-3">
                      <BusinessTypeBadge type={b.type} />
                    </td>
                    <td className="py-3 px-3 text-brand-slate font-medium">{b.ownerName}</td>
                    <td className="py-3 px-3 font-semibold text-purple-700">{b.plan}</td>
                    <td className="py-3 px-3">
                      <StatusBadge status={b.whatsappStatus} />
                    </td>
                    <td className="py-3 px-3">
                      <StatusBadge status={b.status} />
                    </td>
                    <td className="py-3 px-3 text-right text-brand-muted font-medium">{b.joinedAt}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>

        {/* System Alerts / Recent Activity */}
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="border-b border-brand-border/60 pb-3 flex items-center justify-between">
            <div>
              <h2 className="text-base font-bold text-brand-navy">System Alerts</h2>
              <p className="text-xs text-brand-muted">Meaningful platform events</p>
            </div>
            <button
              onClick={() => navigate('/admin/activity')}
              className="text-xs font-semibold text-brand-primary hover:text-brand-primary-hover"
            >
              Logs
            </button>
          </div>

          <div className="space-y-3">
            {systemAlerts.map((alt) => (
              <div key={alt.id} className="p-3 rounded-xl bg-brand-bg/50 border border-brand-border/60 space-y-1 text-xs">
                <div className="flex items-center justify-between">
                  <span className="font-bold text-brand-navy flex items-center gap-1.5">
                    <span
                      className={`w-2 h-2 rounded-full ${
                        alt.type === 'success'
                          ? 'bg-emerald-500'
                          : alt.type === 'warning'
                          ? 'bg-amber-500'
                          : alt.type === 'danger'
                          ? 'bg-rose-500'
                          : 'bg-blue-500'
                      }`}
                    />
                    {alt.title}
                  </span>
                  <span className="text-[10px] text-brand-muted">{alt.time}</span>
                </div>
                <p className="text-brand-muted pl-3.5 leading-relaxed">{alt.desc}</p>
              </div>
            ))}
          </div>
        </div>
      </div>
    </div>
  );
}
