import { useNavigate } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { commercialBillingApi } from '../settings/api/commercialBillingApi';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useOrders } from '../../hooks/useOrders';
import { useAnalytics } from '../../hooks/useAnalytics';
import { ordersApi } from '../../api/orders.api';
import { conversationsApi } from '../../api/conversations.api';
import { useUIStore } from '../../store/ui.store';
import { Button } from '../../components/ui/button';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { timeAgo } from '../../lib/utils';
import {
  Banknote,
  ShoppingBag,
  Users,
  Bell,
  Sparkles,
  ArrowRight,
  MessageSquare,
  Bot,
  UserCheck,
  ChevronRight,
  AlertCircle,
  RefreshCw,
  Lock,
  Clock,
} from 'lucide-react';

function MetricChangeBadge({ changePct, state }: { changePct?: number | null; state?: string }) {
  if (state === 'new_activity' || (changePct === null && state && state !== 'neutral')) {
    return (
      <div className="flex flex-wrap items-center gap-1.5 mt-2">
        <span className="inline-flex items-center gap-0.5 px-2 py-0.5 rounded-md text-[11px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200/50 whitespace-nowrap">
          <span>New activity</span>
        </span>
        <span className="text-[11px] text-slate-400 font-medium whitespace-nowrap">vs yesterday</span>
      </div>
    );
  }

  if (changePct === undefined || changePct === null) {
    return (
      <div className="flex flex-wrap items-center gap-1.5 mt-2">
        <span className="text-[11px] text-slate-400 font-medium whitespace-nowrap">vs yesterday</span>
      </div>
    );
  }

  if (changePct > 0) {
    return (
      <div className="flex flex-wrap items-center gap-1.5 mt-2">
        <span className="inline-flex items-center gap-0.5 px-2 py-0.5 rounded-md text-[11px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200/50 whitespace-nowrap">
          <span>↑</span>
          <span>+{changePct}%</span>
        </span>
        <span className="text-[11px] text-slate-400 font-medium whitespace-nowrap">vs yesterday</span>
      </div>
    );
  }

  if (changePct < 0) {
    return (
      <div className="flex flex-wrap items-center gap-1.5 mt-2">
        <span className="inline-flex items-center gap-0.5 px-2 py-0.5 rounded-md text-[11px] font-bold bg-rose-50 text-rose-700 border border-rose-200/50 whitespace-nowrap">
          <span>↓</span>
          <span>{changePct}%</span>
        </span>
        <span className="text-[11px] text-slate-400 font-medium whitespace-nowrap">vs yesterday</span>
      </div>
    );
  }

  return (
    <div className="flex flex-wrap items-center gap-1.5 mt-2">
      <span className="inline-flex items-center gap-0.5 px-2 py-0.5 rounded-md text-[11px] font-bold bg-slate-100 text-slate-600 border border-slate-200/50 whitespace-nowrap">
        <span>0%</span>
      </span>
      <span className="text-[11px] text-slate-400 font-medium whitespace-nowrap">vs yesterday</span>
    </div>
  );
}

function RecentOrderStatusBadge({ status }: { status: string }) {
  const normalized = status.toLowerCase();
  switch (normalized) {
    case 'new':
      return (
        <span className="bg-blue-50 text-blue-700 border border-blue-200/60 font-semibold px-2.5 py-0.5 rounded-md text-xs whitespace-nowrap">
          New
        </span>
      );
    case 'confirmed':
      return (
        <span className="bg-emerald-50 text-emerald-700 border border-emerald-200/60 font-semibold px-2.5 py-0.5 rounded-md text-xs whitespace-nowrap">
          Confirmed
        </span>
      );
    case 'preparing':
      return (
        <span className="bg-amber-50 text-amber-700 border border-amber-200/60 font-semibold px-2.5 py-0.5 rounded-md text-xs whitespace-nowrap">
          Preparing
        </span>
      );
    case 'ready':
      return (
        <span className="bg-emerald-100 text-emerald-800 border border-emerald-200 font-semibold px-2.5 py-0.5 rounded-md text-xs whitespace-nowrap">
          Ready
        </span>
      );
    case 'completed':
    case 'delivered':
      return (
        <span className="bg-indigo-50 text-indigo-700 border border-indigo-200/60 font-semibold px-2.5 py-0.5 rounded-md text-xs whitespace-nowrap">
          Completed
        </span>
      );
    case 'cancelled':
      return (
        <span className="bg-rose-50 text-rose-700 border border-rose-200/60 font-semibold px-2.5 py-0.5 rounded-md text-xs whitespace-nowrap">
          Cancelled
        </span>
      );
    default:
      return (
        <span className="bg-slate-100 text-slate-700 border border-slate-200 font-semibold px-2.5 py-0.5 rounded-md text-xs whitespace-nowrap capitalize">
          {status}
        </span>
      );
  }
}

export function RestaurantDashboard() {
  const navigate = useNavigate();
  const { currentUser, currentWorkspace } = useWorkspaceStore();

  // Commercial billing reminders (Owner/Manager only)
  const isOwnerOrManager = ['owner', 'manager'].includes(String(currentUser?.role || '').toLowerCase());
  const { data: reminderState } = useQuery({
    queryKey: ['commercial-billing-reminders', currentWorkspace?.id],
    queryFn: commercialBillingApi.getReminders,
    enabled: isOwnerOrManager,
    retry: false,
  });

  const showBillingAlert = Boolean(
    isOwnerOrManager &&
    reminderState &&
    ['action_required', 'payment_partially_submitted', 'payment_awaiting_verification'].includes(reminderState.state)
  );
  
  // FIX 8: Fetch only limited (5) recent orders on dashboard polling
  const { orders, isLoading: ordersLoading, error: ordersError } = useOrders({ limit: 5, pollingInterval: 15000 });
  const { data: analytics, isLoading: analyticsLoading, error: analyticsError, refetch: refetchAnalytics } = useAnalytics({ preset: 'today' }, { pollingInterval: 30000 });
  
  // Check for 403 Forbidden on analytics (e.g. staff role restricted)
  const isAnalyticsForbidden = Boolean(
    analyticsError &&
    ((analyticsError as any)?.status === 403 ||
     (analyticsError as any)?.response?.status === 403 ||
     (analyticsError as any)?.message?.includes('403') ||
     (analyticsError as any)?.message?.toLowerCase()?.includes('unauthorized') ||
     (analyticsError as any)?.message?.toLowerCase()?.includes('forbidden'))
  );

  // Authorized staff (or when analytics restricted/failed) fetches authoritative active backlog count
  const {
    data: activeOrdersCount,
    isLoading: activeOrdersCountLoading,
    error: activeOrdersCountError,
  } = useQuery({
    queryKey: ['active-orders-count', currentWorkspace?.id],
    queryFn: ordersApi.getActiveOrdersCount,
    enabled: Boolean(currentWorkspace?.id && (!isOwnerOrManager || isAnalyticsForbidden)),
    refetchInterval: 15000,
  });

  // Fetch up to 5 conversation summaries for WhatsApp activity feed
  const {
    data: recentConversations = [],
    isLoading: conversationsLoading,
    error: conversationsError,
  } = useQuery({
    queryKey: ['recent-conversations-summary', currentWorkspace?.id],
    queryFn: () => conversationsApi.getConversations({ page: 1, per_page: 5 }),
    enabled: Boolean(currentWorkspace?.id),
    staleTime: 30000,
  });

  const { openOrderDetail } = useUIStore();

  const firstName = currentUser?.name ? currentUser.name.split(' ')[0] : '';

  // Dynamic metrics directly from API or current state
  const ordersTodayCount = analytics?.orders_today?.count 
    ?? analytics?.ordersTodayData?.count 
    ?? analytics?.ordersToday 
    ?? 0;
  const ordersGrowth = analytics?.orders_today?.change_pct 
    ?? analytics?.ordersTodayData?.changePct 
    ?? analytics?.ordersChangePct 
    ?? null;
  const ordersState = analytics?.orders_today?.state
    ?? analytics?.ordersTodayData?.state
    ?? analytics?.ordersState;

  const revenueTodayAmount = analytics?.revenue_today?.amount 
    ?? analytics?.revenueTodayData?.amount 
    ?? analytics?.revenueToday 
    ?? 0;
  const revenueGrowth = analytics?.revenue_today?.change_pct 
    ?? analytics?.revenueTodayData?.changePct 
    ?? analytics?.revenueChangePct 
    ?? null;
  const revenueState = analytics?.revenue_today?.state
    ?? analytics?.revenueTodayData?.state
    ?? analytics?.revenueState;

  const customersTodayCount = analytics?.customers_today?.count 
    ?? analytics?.customersTodayData?.count 
    ?? analytics?.customersToday 
    ?? 0;
  const customersGrowth = analytics?.customers_today?.change_pct 
    ?? analytics?.customersTodayData?.changePct 
    ?? analytics?.customersChangePct 
    ?? null;
  const customersState = analytics?.customers_today?.state
    ?? analytics?.customersTodayData?.state
    ?? analytics?.customersState;

  // Authoritative pending/active operational orders count
  const hasAnalyticsPendingCount = typeof analytics?.pending_orders_count === 'number'
    || typeof analytics?.pendingOrdersCount === 'number';
  const analyticsPendingCount = analytics?.pending_orders_count ?? analytics?.pendingOrdersCount;

  const isPendingCountLoading = isOwnerOrManager && !isAnalyticsForbidden
    ? analyticsLoading
    : activeOrdersCountLoading;

  const isPendingCountError = isOwnerOrManager && !isAnalyticsForbidden
    ? Boolean(analyticsError)
    : Boolean(activeOrdersCountError);

  const pendingOrdersCountDisplay = hasAnalyticsPendingCount && !isAnalyticsForbidden
    ? analyticsPendingCount
    : typeof activeOrdersCount === 'number'
    ? activeOrdersCount
    : null;

  const recentOrders = orders.slice(0, 5);

  const recentAiFeed = recentConversations.slice(0, 5).map((c) => {
    const isStaffMode = Boolean(c.isTakeoverActive || c.handlingMode === 'human' || c.handlingMode === 'ai_paused');
    const isAiMode = Boolean(c.isAiHandled || c.handlingMode === 'ai');

    let title: string;
    if (c.isTakeoverActive) {
      title = `Staff took over conversation with ${c.customerName || 'Customer'}`;
    } else if (isStaffMode) {
      title = `Staff handled conversation with ${c.customerName || 'Customer'}`;
    } else if (isAiMode) {
      title = `AI handled conversation with ${c.customerName || 'Customer'}`;
    } else {
      title = `Conversation with ${c.customerName || 'Customer'}`;
    }

    return {
      id: c.id,
      isStaff: isStaffMode,
      icon: isStaffMode ? UserCheck : isAiMode ? Bot : MessageSquare,
      iconBoxClass: isStaffMode
        ? 'bg-blue-50 text-blue-600 border border-blue-200/60 p-2 rounded-xl shrink-0'
        : isAiMode
        ? 'bg-emerald-50 text-[#16A34A] border border-emerald-200/60 p-2 rounded-xl shrink-0'
        : 'bg-slate-50 text-slate-600 border border-slate-200/60 p-2 rounded-xl shrink-0',
      title,
      desc: c.lastMessage || 'Active WhatsApp conversation',
      time: c.lastMessageTime || 'Recently',
    };
  });

  return (
    <div className="space-y-6">
      {/* Top Greeting Header */}
      <div>
        <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900 flex items-center gap-2">
          Assalam-o-Alaikum{firstName ? `, ${firstName}` : ''}! 👋
        </h1>
        <p className="text-sm text-slate-500 mt-1">
          Here's what's happening with your business today.
        </p>
      </div>

      {/* Commercial Billing Alert for Owner/Manager */}
      {showBillingAlert && reminderState && (
        <div
          data-testid="dashboard-billing-alert"
          className={`p-3.5 sm:p-4 rounded-xl border flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs ${
            reminderState.state === 'action_required'
              ? 'bg-amber-50/90 border-amber-300 text-amber-950'
              : reminderState.state === 'payment_partially_submitted'
              ? 'bg-amber-50/80 border-amber-200 text-amber-900'
              : 'bg-blue-50/80 border-blue-200 text-blue-900'
          }`}
        >
          <div className="flex items-start sm:items-center gap-2.5">
            {reminderState.state === 'action_required' ? (
              <AlertCircle className="w-4.5 h-4.5 text-amber-600 shrink-0 mt-0.5 sm:mt-0" />
            ) : reminderState.state === 'payment_partially_submitted' ? (
              <Clock className="w-4.5 h-4.5 text-amber-600 shrink-0 mt-0.5 sm:mt-0" />
            ) : (
              <Clock className="w-4.5 h-4.5 text-blue-600 shrink-0 mt-0.5 sm:mt-0" />
            )}
            <div>
              <div className="font-bold text-xs sm:text-sm">
                {reminderState.state === 'action_required'
                  ? reminderState.latest_event?.title || 'Action Required on Weekly Bill'
                  : reminderState.state === 'payment_partially_submitted'
                  ? 'Payment Partially Submitted'
                  : 'Payment Awaiting Verification'}
              </div>
              <p className="mt-0.5 opacity-90">
                {reminderState.state === 'action_required'
                  ? reminderState.latest_event?.message || 'You have outstanding weekly bills requiring payment.'
                  : reminderState.state === 'payment_partially_submitted'
                  ? 'Part of your balance has been submitted for verification. The remaining balance requires attention.'
                  : 'OrderPilot has received your payment claim. Outstanding balance remains unchanged until verified.'}
              </p>
            </div>
          </div>
          <Button
            size="sm"
            onClick={() => navigate('/settings?tab=billing_usage')}
            className={`h-8 px-3 text-xs font-semibold shrink-0 whitespace-nowrap self-start sm:self-auto ${
              reminderState.state === 'action_required' || reminderState.state === 'payment_partially_submitted'
                ? 'bg-amber-700 hover:bg-amber-800 text-white'
                : 'bg-blue-700 hover:bg-blue-800 text-white'
            }`}
          >
            Open OrderPilot Billing
          </Button>
        </div>
      )}

      {/* Permission Restriction Banner (Fix 7) */}
      {isAnalyticsForbidden && (
        <div className="p-3.5 rounded-xl bg-slate-50 border border-slate-200 flex items-center gap-3 text-xs text-slate-600">
          <Lock className="w-4 h-4 text-slate-500 shrink-0" />
          <span>Financial and customer analytics overview is restricted to Owner and Manager roles. Operational orders remain active below.</span>
        </div>
      )}

      {/* General Analytics Error Banner (Fix 4 & 7) */}
      {analyticsError && !isAnalyticsForbidden && (
        <div className="p-3.5 rounded-xl bg-rose-50 border border-rose-200 flex items-center justify-between gap-3 text-xs text-rose-800">
          <div className="flex items-center gap-2">
            <AlertCircle className="w-4 h-4 text-rose-600 shrink-0" />
            <span>Unable to load today's analytics metrics. Please check server connectivity.</span>
          </div>
          <Button
            size="sm"
            variant="outline"
            onClick={() => refetchAnalytics()}
            className="h-7 px-2.5 text-[11px] border-rose-300 text-rose-700 hover:bg-rose-100"
          >
            <RefreshCw className="w-3 h-3 mr-1" />
            Retry
          </Button>
        </div>
      )}

      {/* 4 Core KPI Stat Cards */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4">
        {/* Card 1: Orders Today */}
        <div className="bg-white rounded-2xl p-4 sm:p-5 border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] hover:border-slate-300 transition-all flex flex-col justify-between min-w-0">
          <div>
            <div className="flex items-center justify-between gap-1">
              <span className="text-[11px] sm:text-xs font-bold uppercase tracking-wider text-slate-400 truncate">Orders Today</span>
              <div className="w-8 h-8 sm:w-9 sm:h-9 rounded-xl p-1.5 sm:p-2 bg-emerald-50 text-[#16A34A] border border-emerald-200/60 flex items-center justify-center shrink-0">
                <ShoppingBag className="w-4 h-4 sm:w-4.5 sm:h-4.5 stroke-[2]" />
              </div>
            </div>
            <div className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900 mt-2">
              {analyticsLoading ? (
                <div className="h-8 w-16 bg-slate-100 animate-pulse rounded" />
              ) : analyticsError ? (
                <span className="text-slate-400 text-lg font-normal">Unavailable</span>
              ) : (
                ordersTodayCount
              )}
            </div>
          </div>
          {!analyticsLoading && !analyticsError && <MetricChangeBadge changePct={ordersGrowth} state={ordersState} />}
        </div>

        {/* Card 2: Revenue Today */}
        <div className="bg-white rounded-2xl p-4 sm:p-5 border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] hover:border-slate-300 transition-all flex flex-col justify-between min-w-0">
          <div>
            <div className="flex items-center justify-between gap-1">
              <span className="text-[11px] sm:text-xs font-bold uppercase tracking-wider text-slate-400 truncate">Revenue Today</span>
              <div className="w-8 h-8 sm:w-9 sm:h-9 rounded-xl p-1.5 sm:p-2 bg-emerald-50 text-[#16A34A] border border-emerald-200/60 flex items-center justify-center shrink-0">
                <Banknote className="w-4 h-4 sm:w-4.5 sm:h-4.5 stroke-[2]" />
              </div>
            </div>
            <div className="mt-2">
              <div className="text-[11px] font-bold text-slate-400">PKR</div>
              <div className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
                {analyticsLoading ? (
                  <div className="h-8 w-24 bg-slate-100 animate-pulse rounded mt-1" />
                ) : analyticsError ? (
                  <span className="text-slate-400 text-lg font-normal">Unavailable</span>
                ) : (
                  revenueTodayAmount.toLocaleString()
                )}
              </div>
            </div>
          </div>
          {!analyticsLoading && !analyticsError && <MetricChangeBadge changePct={revenueGrowth} state={revenueState} />}
        </div>

        {/* Card 3: Customers Today */}
        <div className="bg-white rounded-2xl p-4 sm:p-5 border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] hover:border-slate-300 transition-all flex flex-col justify-between min-w-0">
          <div>
            <div className="flex items-center justify-between gap-1">
              <span className="text-[11px] sm:text-xs font-bold uppercase tracking-wider text-slate-400 truncate">Customers Today</span>
              <div className="w-8 h-8 sm:w-9 sm:h-9 rounded-xl p-1.5 sm:p-2 bg-blue-50 text-blue-600 border border-blue-200/60 flex items-center justify-center shrink-0">
                <Users className="w-4 h-4 sm:w-4.5 sm:h-4.5 stroke-[2]" />
              </div>
            </div>
            <div className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900 mt-2">
              {analyticsLoading ? (
                <div className="h-8 w-16 bg-slate-100 animate-pulse rounded" />
              ) : analyticsError ? (
                <span className="text-slate-400 text-lg font-normal">Unavailable</span>
              ) : (
                customersTodayCount
              )}
            </div>
          </div>
          {!analyticsLoading && !analyticsError && <MetricChangeBadge changePct={customersGrowth} state={customersState} />}
        </div>

        {/* Card 4: Pending Orders */}
        <div className="bg-white rounded-2xl p-4 sm:p-5 border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] hover:border-slate-300 transition-all flex flex-col justify-between min-w-0">
          <div>
            <div className="flex items-center justify-between gap-1">
              <span className="text-[11px] sm:text-xs font-bold uppercase tracking-wider text-slate-400 truncate">Pending Orders</span>
              <div className="w-8 h-8 sm:w-9 sm:h-9 rounded-xl p-1.5 sm:p-2 bg-amber-50 text-amber-600 border border-amber-200/60 flex items-center justify-center shrink-0">
                <Bell className="w-4 h-4 sm:w-4.5 sm:h-4.5 stroke-[2]" />
              </div>
            </div>
            <div className="text-2xl sm:text-3xl font-bold tracking-tight text-amber-600 mt-2">
              {isPendingCountLoading ? (
                <div className="h-8 w-16 bg-slate-100 animate-pulse rounded" />
              ) : isPendingCountError || pendingOrdersCountDisplay === null ? (
                <span className="text-slate-400 text-lg font-normal">Unavailable</span>
              ) : (
                pendingOrdersCountDisplay
              )}
            </div>
          </div>
          <div className="mt-2">
            <button
              onClick={() => navigate('/orders')}
              className="text-xs sm:text-sm font-semibold text-[#16A34A] hover:text-emerald-700 flex items-center gap-1 truncate hover:underline transition-colors"
            >
              <span className="truncate">View all pending</span>
              <ArrowRight className="w-3.5 h-3.5 shrink-0" />
            </button>
          </div>
        </div>
      </div>

      {/* Main Operational Split: Recent Orders & Recent WhatsApp Activity */}
      <div className="grid grid-cols-1 lg:grid-cols-12 gap-6">
        {/* Left Column: Recent Orders Mini Table */}
        <div className="lg:col-span-7">
          <Card className="h-full flex flex-col bg-white rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
            <CardHeader className="flex flex-row items-center justify-between p-6 pb-3">
              <div>
                <CardTitle className="text-base sm:text-lg font-bold text-slate-900">
                  Recent Orders
                </CardTitle>
                <p className="text-sm text-slate-500 mt-0.5">
                  Recent incoming orders from all active sales channels
                </p>
              </div>
              <button
                onClick={() => navigate('/orders')}
                className="text-xs sm:text-sm font-semibold text-[#16A34A] hover:text-emerald-700 flex items-center gap-0.5 transition-colors shrink-0"
              >
                <span>View all</span>
                <ChevronRight className="w-4 h-4" />
              </button>
            </CardHeader>

            <CardContent className="p-6 pt-0 flex-1">
              {ordersLoading ? (
                <div className="py-12 text-center text-xs text-slate-400 space-y-2">
                  <div className="w-6 h-6 border-2 border-emerald-600 border-t-transparent rounded-full animate-spin mx-auto" />
                  <p>Loading recent orders...</p>
                </div>
              ) : ordersError ? (
                <div className="py-10 text-center text-xs text-rose-600 space-y-2">
                  <AlertCircle className="w-6 h-6 text-rose-500 mx-auto" />
                  <p className="font-semibold">Unable to load recent orders</p>
                  <p className="text-slate-400">Please check your network connection or try again.</p>
                </div>
              ) : recentOrders.length === 0 ? (
                <div className="py-12 text-center text-xs sm:text-sm text-slate-400">
                  <ShoppingBag className="w-8 h-8 text-slate-300 mx-auto mb-2" />
                  <p className="font-semibold text-slate-600">No recent orders placed yet.</p>
                  <p className="text-slate-400 text-xs mt-0.5">Orders received via WhatsApp or manual entry will appear here.</p>
                </div>
              ) : (
                <div className="overflow-x-auto w-full -mx-6 sm:mx-0 px-6 sm:px-0">
                  <div className="min-w-[540px]">
                    <table className="w-full text-left border-collapse">
                      <thead>
                        <tr className="border-b border-slate-200/80 text-[11px] font-bold uppercase tracking-wider text-slate-400">
                          <th className="pb-3 uppercase">ORDER ID</th>
                          <th className="pb-3 uppercase">CUSTOMER</th>
                          <th className="pb-3 uppercase">AMOUNT</th>
                          <th className="pb-3 uppercase">STATUS</th>
                          <th className="pb-3 uppercase text-right">TIME</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-slate-100">
                        {recentOrders.map((order) => (
                          <tr
                            key={order.id}
                            onClick={() => openOrderDetail(order.id)}
                            className="hover:bg-slate-50/60 transition-colors cursor-pointer"
                          >
                            <td className="py-3.5 font-semibold text-[#16A34A] whitespace-nowrap text-xs sm:text-sm">
                              {order.orderNumber}
                            </td>
                            <td className="py-3.5 whitespace-nowrap">
                              <div className="font-semibold text-slate-900 text-xs sm:text-sm">
                                {order.customerName || 'Customer'}
                              </div>
                              <div className="text-xs text-slate-400">
                                {order.area || order.deliveryAddress || '—'}
                              </div>
                            </td>
                            <td className="py-3.5 font-bold text-slate-900 whitespace-nowrap text-xs sm:text-sm">
                              PKR {order.total.toLocaleString()}
                            </td>
                            <td className="py-3.5 whitespace-nowrap">
                              <RecentOrderStatusBadge status={order.status} />
                            </td>
                            <td className="py-3.5 text-xs text-slate-400 whitespace-nowrap text-right">
                              {timeAgo(order.createdAt)}
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                </div>
              )}
            </CardContent>
          </Card>
        </div>

        {/* Right Column: Recent WhatsApp Activity Stream (FIX 11) */}
        <div className="lg:col-span-5">
          <Card className="h-full flex flex-col bg-white rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
            <CardHeader className="p-6 pb-3 flex flex-row items-center justify-between">
              <div>
                <CardTitle className="text-base sm:text-lg font-bold text-slate-900 flex items-center gap-2">
                  <Sparkles className="w-5 h-5 text-[#16A34A]" />
                  Recent WhatsApp Activity
                </CardTitle>
                <p className="text-xs sm:text-sm text-slate-500 mt-0.5">
                  Autonomous AI responses and staff handoffs
                </p>
              </div>
              <button
                onClick={() => navigate('/inbox')}
                className="text-xs sm:text-sm font-semibold text-[#16A34A] hover:text-emerald-700 flex items-center gap-0.5 transition-colors shrink-0"
              >
                <span>Inbox</span>
                <ChevronRight className="w-4 h-4" />
              </button>
            </CardHeader>

            <CardContent className="p-6 pt-2 flex-1 flex flex-col justify-between space-y-4">
              <div className="space-y-3">
                {conversationsLoading ? (
                  <div className="py-12 text-center text-xs text-slate-400 space-y-2">
                    <div className="w-6 h-6 border-2 border-emerald-600 border-t-transparent rounded-full animate-spin mx-auto" />
                    <p>Loading recent activity...</p>
                  </div>
                ) : conversationsError ? (
                  <div className="py-10 text-center text-xs text-rose-600 space-y-2">
                    <AlertCircle className="w-6 h-6 text-rose-500 mx-auto" />
                    <p className="font-semibold">Unable to load recent WhatsApp activity</p>
                    <p className="text-slate-400">Please check your permissions or network connection.</p>
                  </div>
                ) : recentAiFeed.length === 0 ? (
                  <div className="py-12 text-center text-xs sm:text-sm text-slate-400">
                    <MessageSquare className="w-8 h-8 text-slate-300 mx-auto mb-2" />
                    <p className="font-semibold text-slate-600">No active conversations yet.</p>
                    <p className="text-slate-400 text-xs mt-0.5">Customer chats will display here once received.</p>
                  </div>
                ) : (
                  recentAiFeed.map((event) => {
                    const Icon = event.icon;
                    return (
                      <div
                        key={event.id}
                        onClick={() => navigate('/inbox')}
                        className="flex items-start gap-3 text-xs p-2.5 rounded-xl hover:bg-slate-50/80 transition-colors cursor-pointer"
                      >
                        <div className={event.iconBoxClass}>
                          <Icon className="w-4 h-4" />
                        </div>
                        <div className="flex-1 min-w-0">
                          <div className="flex items-center justify-between gap-1">
                            <span className="font-semibold text-slate-900 truncate">
                              {event.title}
                            </span>
                            <span className="text-[10px] sm:text-xs text-slate-400 shrink-0 ml-1 whitespace-nowrap">
                              {event.time}
                            </span>
                          </div>
                          <p className="text-slate-500 mt-0.5 leading-relaxed truncate text-xs">
                            {event.desc}
                          </p>
                        </div>
                      </div>
                    );
                  })
                )}
              </div>

              <div className="pt-3 border-t border-slate-100 mt-auto">
                <Button
                  variant="outline"
                  onClick={() => navigate('/inbox')}
                  className="w-full text-xs font-semibold text-slate-700 hover:text-[#16A34A] hover:border-emerald-200"
                >
                  <MessageSquare className="w-3.5 h-3.5 mr-1.5 text-[#16A34A]" />
                  Open WhatsApp Inbox
                </Button>
              </div>
            </CardContent>
          </Card>
        </div>
      </div>
    </div>
  );
}
