import { useState, useMemo } from 'react';
import { useQuery } from '@tanstack/react-query';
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
  BusinessType,
} from '../mock/mockAdminData';

import { useSuperAdminOverview, useSuperAdminHealth } from '../../../hooks/useSuperAdmin';
import { commercialBillingAdminApi } from '../api/commercialBillingAdminApi';
import { useAdminNotifications } from '../../../hooks/useAdminNotifications';
import { TrialAlertItem } from '../../../api/superadmin.api';

export function DashboardPage() {
  const navigate = useNavigate();
  const { pendingPaymentCount, pendingPayments, pendingWalletTopUpCount, pendingWalletTopUps } = useAdminNotifications();
  const [dateRange, setDateRange] = useState('last_30');
  const [selectedType, setSelectedType] = useState<BusinessType | 'all'>('all');
  const [growthTimeframe, setGrowthTimeframe] = useState<'7d' | '14d' | '30d'>('30d');

  // Real API Queries
  const { data: overviewData, isLoading: isOverviewLoading } = useSuperAdminOverview();
  const { data: healthData } = useSuperAdminHealth();
  const { data: commercialOverview } = useQuery({ queryKey: ['admin-commercial-overview'], queryFn: () => commercialBillingAdminApi.overview() });

  const apiKpis = overviewData?.kpis;
  const apiTypeCounts = (overviewData as any)?.businesses_by_type;
  const apiGrowthTrend = (overviewData as any)?.growth_trend;
  const apiPlatformActivity = (overviewData as any)?.platform_activity;

  // Real recent businesses from backend
  const displayRecentBusinesses = useMemo(() => {
    if (overviewData?.recent_businesses && overviewData.recent_businesses.length > 0) {
      return overviewData.recent_businesses.map((b: any) => ({
        id: b.id,
        name: b.name,
        type: (b.type || 'restaurant') as BusinessType,
        ownerName: b.owner_name || 'N/A',
        plan: (b.plan || 'Unassigned') as any,
        whatsappStatus: (b.whatsapp_status || 'disconnected') as any,
        status: (b.status || (b.is_active ? 'active' : 'suspended')) as any,
        joinedAt: b.created_at ? new Date(b.created_at).toLocaleDateString() : 'N/A',
      }));
    }
    return [];
  }, [overviewData]);

  // Dynamic KPI Aggregations (Strictly real API data)
  const totalBusinessesCount = apiKpis?.total_businesses ?? 0;
  const activeCount = apiKpis?.active_businesses ?? 0;
  const trialCount = apiKpis?.trial_active_businesses ?? 0;
  const suspendedCount = apiKpis?.suspended_businesses ?? 0;
  const expiredCount = apiKpis?.trial_expired_businesses ?? 0;

  const totalUsersCount = apiKpis?.total_users ?? 0;
  const totalTransactionsCount = apiKpis?.total_orders ?? 0;
  const commercialRevenue = commercialOverview?.net_revenue?.formatted ?? 'Not configured';
  const whatsappConnectedCount = apiKpis?.whatsapp_connected ?? 0;
  const aiConversationsCount = apiKpis?.ai_conversations ?? 0;

  // Growth Line Chart Data (Dynamic API stream)
  const growthData = useMemo(() => {
    if (apiGrowthTrend && apiGrowthTrend.length > 0) {
      const daysCount = growthTimeframe === '7d' ? 7 : growthTimeframe === '14d' ? 14 : 30;
      return apiGrowthTrend.slice(-daysCount).map((item: any) => ({
        date: item.date,
        businesses: item.businesses,
      }));
    }
    return [];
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

  // Strictly Real Trial Alerts from backend
  const trialAlerts = useMemo<TrialAlertItem[]>(() => {
    return (overviewData as any)?.trial_alerts ?? [];
  }, [overviewData]);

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

      {/* Prepaid wallet top-ups waiting for verification */}
        {pendingWalletTopUpCount > 0 && (
          <div className="bg-white rounded-2xl border border-amber-200 p-5 shadow-xs space-y-3" data-testid="pending-wallet-topups-panel">
            <div className="flex items-center justify-between gap-3">
              <div>
                <div className="flex items-center gap-2">
                  <h2 className="text-base font-bold text-brand-navy">Wallet Top-ups to verify</h2>
                  <span className="px-2 py-0.5 text-[10px] font-bold bg-amber-100 text-amber-800 rounded-full">
                    {pendingWalletTopUpCount} waiting
                  </span>
                </div>
                <p className="text-xs text-brand-muted">Prepaid restaurants that sent money to their wallet and are waiting for you to confirm it</p>
              </div>
              <button
                onClick={() => navigate('/admin/finance?section=wallets')}
                className="text-xs font-semibold text-brand-primary hover:text-brand-primary-hover flex items-center gap-1 shrink-0"
              >
                Open top-ups
                <ArrowRight className="w-3.5 h-3.5" />
              </button>
            </div>
            <div className="space-y-2">
              {pendingWalletTopUps.map((topUp) => (
                <div
                  key={topUp.id}
                  className="p-3 rounded-xl bg-amber-50/60 border border-amber-200/70 text-xs flex flex-col sm:flex-row sm:items-center justify-between gap-2"
                >
                  <div className="space-y-0.5">
                    <p className="font-bold text-brand-navy">
                      {topUp.business_name} sent {topUp.amount_formatted}
                    </p>
                    <p className="text-brand-muted text-[11px]">
                      {topUp.payment_method.replace('_', ' ')}
                      {topUp.reference ? ` \u2022 Ref ${topUp.reference}` : ''}
                      {topUp.submitted_at ? ` \u2022 ${new Date(topUp.submitted_at).toLocaleString()}` : ''}
                    </p>
                  </div>
                  <button
                    onClick={() => navigate('/admin/finance?section=wallets')}
                    className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg text-xs font-semibold text-amber-800 bg-amber-100 hover:bg-amber-200 border border-amber-300 shrink-0 self-start sm:self-auto"
                  >
                    Review
                    <ArrowRight className="w-3 h-3" />
                  </button>
                </div>
              ))}
              {pendingWalletTopUpCount > pendingWalletTopUps.length && (
                <p className="text-[11px] text-brand-muted">and {pendingWalletTopUpCount - pendingWalletTopUps.length} more in Wallet Top-ups</p>
              )}
            </div>
          </div>
        )}

      {/* Restaurant payments waiting for verification */}
        {pendingPaymentCount > 0 && (
          <div className="bg-white rounded-2xl border border-amber-200 p-5 shadow-xs space-y-3" data-testid="pending-payments-panel">
            <div className="flex items-center justify-between gap-3">
              <div>
                <div className="flex items-center gap-2">
                  <h2 className="text-base font-bold text-brand-navy">Payments to verify</h2>
                  <span className="px-2 py-0.5 text-[10px] font-bold bg-amber-100 text-amber-800 rounded-full">
                    {pendingPaymentCount} waiting
                  </span>
                </div>
                <p className="text-xs text-brand-muted">Restaurants that have paid their weekly bill and are waiting for you to confirm it</p>
              </div>
              <button
                onClick={() => navigate('/admin/finance?section=legacy&view=payments')}
                className="text-xs font-semibold text-brand-primary hover:text-brand-primary-hover flex items-center gap-1 shrink-0"
              >
                Open payments
                <ArrowRight className="w-3.5 h-3.5" />
              </button>
            </div>
            <div className="space-y-2">
              {pendingPayments.map((payment) => (
                <div
                  key={payment.id}
                  className="p-3 rounded-xl bg-amber-50/60 border border-amber-200/70 text-xs flex flex-col sm:flex-row sm:items-center justify-between gap-2"
                >
                  <div className="space-y-0.5">
                    <p className="font-bold text-brand-navy">
                      {payment.business_name} paid {payment.amount_formatted}
                    </p>
                    <p className="text-brand-muted text-[11px]">
                      {payment.payment_method.replace('_', ' ')}
                      {payment.external_reference ? ` \u2022 Ref ${payment.external_reference}` : ''}
                      {payment.submitted_at ? ` \u2022 ${new Date(payment.submitted_at).toLocaleString()}` : ''}
                    </p>
                  </div>
                  <button
                    onClick={() => navigate('/admin/finance?section=legacy&view=payments')}
                    className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg text-xs font-semibold text-amber-800 bg-amber-100 hover:bg-amber-200 border border-amber-300 shrink-0 self-start sm:self-auto"
                  >
                    Verify payment
                    <ArrowRight className="w-3 h-3" />
                  </button>
                </div>
              ))}
              {pendingPaymentCount > pendingPayments.length && (
                <p className="text-[11px] text-brand-muted">and {pendingPaymentCount - pendingPayments.length} more in Payments</p>
              )}
            </div>
          </div>
        )}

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
              <button
                type="button"
                onClick={(e) => {
                  e.stopPropagation();
                  navigate('/admin/businesses?status=active');
                }}
                className="text-emerald-600 font-semibold hover:underline"
              >
                {activeCount} Active
              </button>
              <button
                type="button"
                onClick={(e) => {
                  e.stopPropagation();
                  navigate('/admin/businesses?status=trial');
                }}
                className="text-amber-600 font-semibold hover:underline"
              >
                {trialCount} Trial
              </button>
              <button
                type="button"
                onClick={(e) => {
                  e.stopPropagation();
                  navigate('/admin/businesses?status=suspended');
                }}
                className="text-rose-600 font-semibold hover:underline"
              >
                {suspendedCount} Suspended
              </button>
              <button
                type="button"
                onClick={(e) => {
                  e.stopPropagation();
                  navigate('/admin/businesses?status=expired');
                }}
                className="text-slate-500 font-semibold hover:underline"
              >
                {expiredCount} Expired
              </button>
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
          title="Commercial Revenue"
          value={commercialRevenue}
          subtitle="Open OrderPilot commercial revenue ledger"
          icon={CircleDollarSign}
          iconColor="text-emerald-600"
          onClick={() => navigate('/admin/finance?section=overview')}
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

        {/* Needs Attention / Real Trial Expiry Alerts */}
        <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
          <div className="border-b border-brand-border/60 pb-3 flex items-center justify-between">
            <div>
              <div className="flex items-center gap-2">
                <h2 className="text-base font-bold text-brand-navy">Needs Attention</h2>
                {trialAlerts.length > 0 && (
                  <span className="px-2 py-0.5 text-[10px] font-bold bg-rose-100 text-rose-700 rounded-full">
                    {trialAlerts.length} Expired
                  </span>
                )}
              </div>
              <p className="text-xs text-brand-muted">Active operations requiring SuperAdmin intervention</p>
            </div>
            <button
              onClick={() => navigate('/admin/businesses?status=expired')}
              className="text-xs font-semibold text-brand-primary hover:text-brand-primary-hover flex items-center gap-1"
            >
              View all expired trials
              <ArrowRight className="w-3.5 h-3.5" />
            </button>
          </div>

          <div className="space-y-3">
            {trialAlerts.length === 0 ? (
              <div className="p-5 rounded-xl bg-slate-50 border border-slate-200/60 text-center text-xs text-brand-muted">
                <CheckCircle2 className="w-5 h-5 text-emerald-500 mx-auto mb-1.5" />
                <span className="font-semibold text-brand-navy block text-sm">All Clear</span>
                No expired trials or urgent operational alerts at this time.
              </div>
            ) : (
              trialAlerts.map((alert: TrialAlertItem) => (
                <div
                  key={alert.business_id}
                  className="p-3.5 rounded-xl bg-rose-50/50 border border-rose-200/70 text-xs flex flex-col sm:flex-row sm:items-center justify-between gap-3 transition-colors hover:bg-rose-50"
                >
                  <div className="space-y-1">
                    <div className="flex items-center gap-2">
                      <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-rose-100 text-rose-800">
                        <AlertCircle className="w-3 h-3 text-rose-600" />
                        Trial Expired
                      </span>
                      <span className="font-bold text-brand-navy">{alert.business_name}</span>
                    </div>
                    <p className="text-brand-muted text-[11px]">
                      Trial ended {alert.trial_ends_at ? new Date(alert.trial_ends_at).toLocaleDateString() : 'recently'} &bull; Owner: {alert.owner_name}
                    </p>
                  </div>
                  <button
                    onClick={() => navigate(`/admin/businesses/${alert.business_id}`)}
                    className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg text-xs font-semibold text-rose-700 bg-rose-100/80 hover:bg-rose-200 border border-rose-300 transition-colors shrink-0 self-start sm:self-auto"
                  >
                    View Business
                    <ArrowRight className="w-3 h-3" />
                  </button>
                </div>
              ))
            )}
          </div>
        </div>
      </div>
    </div>
  );
}
