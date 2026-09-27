import { useAnalytics } from '../../hooks/useAnalytics';
import { KPIStatCard } from '../../components/shared/KPIStatCard';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
import { formatPKR } from '../../lib/utils';
import {
  Banknote,
  ShoppingBag,
  Sparkles,
  TrendingUp,
  Clock,
  AlertCircle,
  Lock,
  RefreshCw,
  Inbox,
  BarChart3,
  PieChart as PieChartIcon,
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
  const { data, isLoading, error, refetch, filter } = useAnalytics(undefined, { pollingInterval: 30000 });

  // 1. Loading State
  if (isLoading) {
    return (
      <div className="h-96 flex flex-col items-center justify-center text-slate-400 text-sm gap-3">
        <RefreshCw className="w-6 h-6 animate-spin text-emerald-600" />
        <p className="font-medium text-slate-500">Loading operational analytics...</p>
      </div>
    );
  }

  // 2. Error States
  const isForbidden = Boolean(
    error &&
    ((error as any)?.status === 403 ||
     (error as any)?.response?.status === 403 ||
     (error as any)?.message?.includes('403') ||
     (error as any)?.message?.toLowerCase()?.includes('unauthorized') ||
     (error as any)?.message?.toLowerCase()?.includes('forbidden'))
  );

  if (isForbidden) {
    return (
      <div className="p-8 sm:p-12 text-center bg-white rounded-2xl border border-slate-200 shadow-xs max-w-xl mx-auto my-12 space-y-4">
        <div className="w-12 h-12 bg-amber-50 text-amber-600 rounded-2xl flex items-center justify-center mx-auto border border-amber-200">
          <Lock className="w-6 h-6" />
        </div>
        <div>
          <h2 className="text-lg font-bold text-slate-900">Permission Denied</h2>
          <p className="text-sm text-slate-500 mt-1">
            Your role does not have permission to view financial and operational analytics for this workspace.
          </p>
        </div>
      </div>
    );
  }

  if (error || !data) {
    return (
      <div className="p-8 sm:p-12 text-center bg-white rounded-2xl border border-rose-200 shadow-xs max-w-xl mx-auto my-12 space-y-4">
        <div className="w-12 h-12 bg-rose-50 text-rose-600 rounded-2xl flex items-center justify-center mx-auto border border-rose-200">
          <AlertCircle className="w-6 h-6" />
        </div>
        <div>
          <h2 className="text-lg font-bold text-slate-900">Failed to Load Analytics</h2>
          <p className="text-sm text-slate-500 mt-1">
            An error occurred while calculating restaurant metrics. Please verify your connection and try again.
          </p>
        </div>
        <Button
          onClick={() => refetch()}
          variant="outline"
          className="gap-2 rounded-xl text-slate-700 hover:bg-slate-50"
        >
          <RefreshCw className="w-4 h-4" />
          <span>Retry</span>
        </Button>
      </div>
    );
  }

  const preset = filter?.preset || 'today';
  const ordersCount = data.ordersToday ?? 0;
  const revenueAmount = data.revenueToday ?? 0;
  const settledCount = data.settledOrdersCount ?? data.settled_orders_count ?? 0;
  const avgOrderValue = settledCount > 0 ? Math.round(revenueAmount / settledCount) : null;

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

  // Truthful growth formatting
  const formatChangeBadge = (
    changePct: number | null | undefined,
    state?: string,
    yesterdayVal: number = 0,
    todayVal: number = 0
  ): { text: string; type: 'positive' | 'negative' | 'neutral' } => {
    if (state === 'new_activity' || (yesterdayVal === 0 && todayVal > 0)) {
      return { text: 'New activity', type: 'positive' };
    }
    if (changePct === null || changePct === undefined || state === 'zero_activity') {
      return { text: '0%', type: 'neutral' };
    }
    if (changePct > 0) {
      return { text: `+${changePct}%`, type: 'positive' };
    }
    if (changePct < 0) {
      return { text: `${changePct}%`, type: 'negative' };
    }
    return { text: '0%', type: 'neutral' };
  };

  const revenueGrowthBadge = formatChangeBadge(
    data.revenueChangePct ?? data.revenue_today?.change_pct,
    data.revenueState ?? data.revenue_today?.state,
    data.revenueYesterday ?? 0,
    data.revenueToday ?? 0
  );

  const hasTimelineActivity = Array.isArray(data.ordersOverTime) && data.ordersOverTime.some((t) => t.orders > 0 || t.revenue > 0);
  const hasChannelSplit = Array.isArray(data.channelSplit) && data.channelSplit.length > 0 && data.channelSplit.some((c) => c.percentage > 0 || (c.count ?? 0) > 0);
  const hasTopItems = Array.isArray(data.topItems) && data.topItems.length > 0;

  return (
    <div className="space-y-6">
      {/* Header */}
      <div>
        <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
          Operational Analytics
        </h1>
        <p className="text-sm text-slate-500 mt-1">
          Financially settled order performance, period revenue, and WhatsApp AI autonomy.
        </p>
      </div>

      {/* 4 KPI Stat Cards */}
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <KPIStatCard
          title={getRevenueTitle()}
          value={formatPKR(revenueAmount)}
          change={revenueGrowthBadge.text}
          changeType={revenueGrowthBadge.type}
          subtitle={getCompareSubtitle()}
          icon={Banknote}
          iconColor="text-[#16A34A]"
        />
        <KPIStatCard
          title={getOrdersTitle()}
          value={`${ordersCount} Orders`}
          change={`${data.activeOrders ?? 0} active backlog`}
          changeType="neutral"
          subtitle={`${data.deliveredToday ?? data.completedToday ?? 0} completed in period`}
          icon={ShoppingBag}
          iconColor="text-blue-600"
        />
        <KPIStatCard
          title="Average Order Value"
          value={avgOrderValue !== null ? formatPKR(avgOrderValue) : 'N/A'}
          change={revenueGrowthBadge.text}
          changeType={revenueGrowthBadge.type}
          subtitle="AOV in period"
          icon={TrendingUp}
          iconColor="text-amber-500"
        />
        <KPIStatCard
          title="AI Automation Rate"
          value={data.aiHandledPercentage !== null && data.aiHandledPercentage !== undefined ? `${data.aiHandledPercentage}%` : 'N/A'}
          change={data.humanTakeoverPercentage !== null && data.humanTakeoverPercentage !== undefined ? `${data.humanTakeoverPercentage}% Takeover` : 'No active chats'}
          changeType={data.aiHandledPercentage !== null ? 'positive' : 'neutral'}
          subtitle={`${data.totalConversations ?? 0} WhatsApp sessions`}
          icon={Sparkles}
          iconColor="text-purple-600"
        />
      </div>

      {/* Secondary Metric Highlight: Fulfillment Time */}
      {data.avgFulfillmentMinutes !== null && data.avgFulfillmentMinutes !== undefined && (
        <div className="flex items-center gap-3 px-4 py-3 bg-emerald-50/60 border border-emerald-200/70 rounded-2xl text-xs text-emerald-900">
          <Clock className="w-4 h-4 text-emerald-700 shrink-0" />
          <span className="font-semibold">Average Kitchen Fulfillment Time:</span>
          <span>{data.avgFulfillmentMinutes} minutes from placement to completion in this period.</span>
        </div>
      )}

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
            {!hasTimelineActivity ? (
              <div className="h-72 w-full flex flex-col items-center justify-center text-slate-400 text-xs gap-2 border border-dashed border-slate-100 rounded-xl">
                <BarChart3 className="w-8 h-8 text-slate-300" />
                <p>No order or revenue activity recorded in this time period.</p>
              </div>
            ) : (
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
            )}
          </CardContent>
        </Card>

        {/* Right: Channel Split (Donut Chart) */}
        <Card className="lg:col-span-5 rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] bg-white">
          <CardHeader className="p-6 pb-2">
            <CardTitle className="text-base sm:text-lg font-bold text-slate-900">Order Channel Split</CardTitle>
            <p className="text-sm text-slate-500 mt-0.5">
              WhatsApp, QR Menu, Web Storefront & Manual POS
            </p>
          </CardHeader>
          <CardContent className="p-6 pt-4 flex flex-col items-center justify-center">
            {!hasChannelSplit ? (
              <div className="h-56 w-full flex flex-col items-center justify-center text-slate-400 text-xs gap-2 border border-dashed border-slate-100 rounded-xl">
                <PieChartIcon className="w-8 h-8 text-slate-300" />
                <p>No channel order data in this period.</p>
              </div>
            ) : (
              <>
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

                <div className="w-full grid grid-cols-2 sm:grid-cols-4 gap-2 mt-2 pt-3 border-t border-slate-100 text-center text-xs">
                  {data.channelSplit.map((ch) => (
                    <div key={ch.channel}>
                      <div className="flex items-center justify-center gap-1.5 mb-1">
                        <span
                          className="w-2.5 h-2.5 rounded-full shrink-0"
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
              </>
            )}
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
            {!hasTopItems ? (
              <div className="h-48 w-full flex flex-col items-center justify-center text-slate-400 text-xs gap-2 border border-dashed border-slate-100 rounded-xl">
                <Inbox className="w-8 h-8 text-slate-300" />
                <p>No menu item sales recorded in this time period.</p>
              </div>
            ) : (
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
            )}
          </CardContent>
        </Card>
      </div>
    </div>
  );
}
