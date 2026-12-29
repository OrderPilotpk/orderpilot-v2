import { lazy, Suspense, useRef, useState } from 'react';
import { Outlet, Link, useLocation } from 'react-router-dom';
import { Eye, ArrowLeft, AlertTriangle, RefreshCw } from 'lucide-react';
import { Sidebar } from './Sidebar';
import { Topbar } from './Topbar';
import { HeaderDateFilter } from './HeaderDateFilter';
import { MobileBottomNav } from './MobileBottomNav';
import { RouteLoadingFallback } from '../shared/RouteLoadingFallback';
import { OrderAlertCenter } from '../../features/alerts/OrderAlertCenter';
import { WhatsAppReconnectBanner } from './WhatsAppReconnectBanner';
import { MetaPaymentBanner } from './MetaPaymentBanner';
import { MonthlySubscriptionBanner } from './MonthlySubscriptionShell';
import { isMonthlyAccess } from '../../lib/monthlyShell';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useUIStore } from '../../store/ui.store';
import { getVerticalConfig } from '../../verticals/registry';
import {
  isPrimaryMobileTabPath,
  normalizeAppPath,
  resolvePageTitle,
} from './navConfig';
import { AppShellContext, TopWalletBannerContext } from './appShellContext';
import { cn } from '../../lib/utils';
import { useSubscription } from '../../hooks/useSubscription';
import { useAccessStatus } from '../../hooks/useAccessStatus';
import { useWorkspaceLiveSync } from '../../hooks/useWorkspaceLiveSync';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { accessView, formatInZone, walletBannerView } from '../../lib/billingDisplay';
import { BILLING_SUMMARY_STALE_MS, billingSummaryApi, billingSummaryKey } from '../../features/settings/api/billingSummaryApi';

// Lazy-loaded global operational drawers
const OrderDetailDrawer = lazy(() =>
  import('../../features/orders/OrderDetailDrawer').then((m) => ({ default: m.OrderDetailDrawer }))
);
const CustomerDetailDrawer = lazy(() =>
  import('../../features/customers/CustomerDetailDrawer').then((m) => ({ default: m.CustomerDetailDrawer }))
);
const BookingDetailDrawer = lazy(() =>
  import('../../features/salon/BookingDetailDrawer').then((m) => ({ default: m.BookingDetailDrawer }))
);
const EcommerceOrderDetailDrawer = lazy(() =>
  import('../../features/ecommerce/EcommerceOrderDetailDrawer').then((m) => ({
    default: m.EcommerceOrderDetailDrawer,
  }))
);
const ClinicAppointmentDetailDrawer = lazy(() =>
  import('../../features/clinic/ClinicAppointmentDetailDrawer').then((m) => ({
    default: m.ClinicAppointmentDetailDrawer,
  }))
);
const InquiryDetailDrawer = lazy(() =>
  import('../../features/inquiries/InquiryDetailDrawer').then((m) => ({
    default: m.InquiryDetailDrawer,
  }))
);

/** The one call to action in a banner: the same accent button as everywhere else. */
const bannerAction = 'inline-flex min-h-[44px] shrink-0 items-center rounded-lg bg-accent px-3 text-sm font-semibold text-accent-on transition-colors hover:bg-accent-strong sm:min-h-[36px]';

export function AppShell() {
  const { currentWorkspace, currentUser } = useWorkspaceStore();
  useWorkspaceLiveSync();
  const sidebarCollapsed = useUIStore((s) => s.sidebarCollapsed);
  const { subscription } = useSubscription();
  const { access } = useAccessStatus();
  const isPrepaid = access?.billing_mode === 'prepaid';
  // A monthly restaurant gets the subscription banner below and never the legacy plan banner or any wallet banner.
  const isMonthly = isMonthlyAccess(access);
  // A prepaid restaurant whose trial ended and whose wallet cannot cover an order: the bot is paused until funds are added.
  // Not shown when the owner switched AI off, or the plan has no AI, because a top-up alone would not turn it on.
  // Phase 8: ANY reported reason other than the wallet (owner switch, OrderPilot switch-off, unreadable pricing, plan) means a
  // top-up alone would not turn AI back on, so the banner never claims it would.
  const aiReason = String(currentWorkspace.aiDisabledReason || '');
  const aiOffForOtherReason = currentWorkspace.features?.ai_bot === false || (aiReason !== '' && aiReason !== 'PREPAID_TOP_UP_REQUIRED');
  // Phase 8: when Laravel really applies the commercial access policy (grace or paused, enforced), the banner says what is
  // restricted and when, from the server's own deadline. Otherwise QR/web ordering is open and the wallet banner is unchanged.
  const commercial = isPrepaid ? accessView(currentWorkspace.commercialAccess, currentWorkspace.timezone) : null;
  const showWalletBanner = !commercial && isPrepaid && access?.trial_state === 'expired' && access?.reason_code === 'PREPAID_TOP_UP_REQUIRED' && !aiOffForOtherReason;
  // Which channels are paused comes from the same snapshot the Wallet & Billing page reads. Until it arrives (or if it fails) the banner
  // keeps its WhatsApp wording.
  const walletSummary = useQuery({
    queryKey: billingSummaryKey(currentWorkspace.id),
    queryFn: billingSummaryApi.get,
    enabled: showWalletBanner && Boolean(currentWorkspace.id),
    staleTime: BILLING_SUMMARY_STALE_MS,
    retry: false,
  });
  const walletBanner = walletBannerView(walletSummary.data);
  const canOpenBilling = ['owner', 'manager'].includes(String(currentUser?.role || '').toLowerCase());
  const location = useLocation();
  const queryClient = useQueryClient();
  const pullStartY = useRef<number | null>(null);
  const [pullDistance, setPullDistance] = useState(0);
  const [pullRefreshing, setPullRefreshing] = useState(false);

  const cleanPath = normalizeAppPath(location.pathname);
  const config = getVerticalConfig(currentWorkspace.vertical);
  const firstName = currentUser?.name ? currentUser.name.split(' ')[0] : '';
  const mobileTitle = resolvePageTitle(cleanPath, config, firstName, access);
  const isPrimaryMobileTab = isPrimaryMobileTabPath(cleanPath, config.navItems, currentUser?.role);

  const showMobileDateFilter =
    cleanPath === '/orders' ||
    cleanPath.startsWith('/analytics') ||
    cleanPath === '/customers';
  const mobileSubtitle =
    cleanPath === '/' || cleanPath === '/dashboard'
      ? new Date().toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'short' })
      : null;

  const handleTouchStart = (e: React.TouchEvent) => {
    if (typeof window !== 'undefined' && window.scrollY <= 0 && !pullRefreshing) {
      pullStartY.current = e.touches[0]?.clientY ?? null;
    } else {
      pullStartY.current = null;
    }
  };

  const handleTouchMove = (e: React.TouchEvent) => {
    if (pullStartY.current === null || pullRefreshing) return;
    const currentY = e.touches[0]?.clientY ?? pullStartY.current;
    const delta = currentY - pullStartY.current;
    if (delta > 12 && typeof window !== 'undefined' && window.scrollY <= 0) {
      setPullDistance(Math.min(72, Math.round(delta * 0.45)));
    } else if (delta <= 0) {
      setPullDistance(0);
    }
  };

  const handleTouchEnd = async () => {
    if (pullStartY.current === null) return;
    const shouldRefresh = pullDistance >= 48 && !pullRefreshing;
    pullStartY.current = null;
    setPullDistance(0);
    if (shouldRefresh) {
      setPullRefreshing(true);
      try {
        await Promise.allSettled([
          queryClient.invalidateQueries({ refetchType: 'active' }),
          new Promise((resolve) => setTimeout(resolve, 400)),
        ]);
      } finally {
        setPullRefreshing(false);
      }
    }
  };

  const isImpersonating = Boolean(
    currentUser?.is_superadmin && localStorage.getItem('orderpilot_impersonating_from_admin') === 'true'
  );

  return (
    <AppShellContext.Provider value={true}>
    <TopWalletBannerContext.Provider value={!isImpersonating && (Boolean(commercial) || showWalletBanner)}>
    <div className="min-h-screen bg-counter text-ink flex">
      {/* Dynamic Unified Sidebar */}
      <Sidebar />

      {/* Main App Container */}
      <div className={cn('flex-1 flex flex-col min-w-0 transition-[padding] duration-200', sidebarCollapsed ? 'lg:pl-16' : 'lg:pl-64')}>
        {showWalletBanner && !isImpersonating && (
          <div role="status" data-testid="wallet-banner" className="flex flex-wrap items-center justify-between gap-2 border-b border-warning/30 bg-warning-soft px-4 py-2 text-sm text-ink">
            <div className="flex items-start gap-2">
              <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-warning" aria-hidden="true" />
              <span>
                <strong>{walletBanner.headline}</strong>{' '}
                <span className="hidden font-normal text-ink-muted md:inline">{walletBanner.detail}</span>
              </span>
            </div>
            {canOpenBilling && (
              <Link to="/billing" className={bannerAction}>
                Add funds
              </Link>
            )}
          </div>
        )}
        {commercial && !isImpersonating && (
          <div
            role="status"
            data-testid="commercial-access-banner"
            data-state={commercial.state}
            className={`flex flex-wrap items-center justify-between gap-2 border-b px-4 py-2 text-sm text-ink ${
              commercial.state === 'paused' ? 'border-danger/30 bg-danger-soft' : 'border-warning/30 bg-warning-soft'
            }`}
          >
            <div className="flex items-start gap-2">
              <AlertTriangle className={`mt-0.5 h-4 w-4 shrink-0 ${commercial.state === 'paused' ? 'text-danger' : 'text-warning'}`} aria-hidden="true" />
              <span>
                <strong>
                  {commercial.state === 'paused'
                    ? (commercial.closedPhrase ? `New ${commercial.closedPhrase} orders are paused — wallet top-up required.` : 'Wallet top-up required.')
                    : commercial.deadlineIso
                      ? `Add wallet funds by ${formatInZone(commercial.deadlineIso, currentWorkspace.timezone)} to keep online ordering open.`
                      : 'Add wallet funds to keep online ordering open.'}
                </strong>{' '}
                <span className="hidden font-normal text-ink-muted md:inline">{commercial.closedPhrase ? 'New orders on the charged channels need verified funds.' : 'New WhatsApp AI orders need verified funds.'} Your dashboard, existing orders and billing stay available.</span>
              </span>
            </div>
            {canOpenBilling && (
              <Link to="/billing" className={bannerAction}>
                Add funds
              </Link>
            )}
          </div>
        )}
        {subscription && !isPrepaid && !isMonthly && (subscription.status === 'grace_period' || subscription.status === 'expired') && !isImpersonating && (
          <div className={`flex flex-wrap items-center justify-between gap-2 border-b px-4 py-2 text-sm text-ink ${
            subscription.status === 'expired' ? 'border-danger/30 bg-danger-soft' : 'border-warning/30 bg-warning-soft'
          }`}>
            <div className="flex items-center gap-2">
              <AlertTriangle className={`h-4 w-4 shrink-0 ${subscription.status === 'expired' ? 'text-danger' : 'text-warning'}`} aria-hidden="true" />
              <span>
                {subscription.status === 'expired'
                  ? 'Your SaaS subscription has expired. AI automation is paused.'
                  : 'Your subscription is in grace period. Please renew to avoid service disruption.'}
              </span>
            </div>
            <Link to="/billing" className={bannerAction}>
              Renew / Manage Plan
            </Link>
          </div>
        )}
        {isImpersonating && (
          <div className="flex flex-wrap items-center justify-between gap-2 border-b border-ink-muted bg-ink px-4 py-2 text-sm text-white">
            <div className="flex items-center gap-2 font-medium">
              <Eye className="h-4 w-4 shrink-0 text-white/70" aria-hidden="true" />
              <span>
                Viewing <strong>{currentWorkspace.name || 'Store'}</strong> as <strong>Super Admin</strong>
              </span>
              <span className="rounded-full border border-white/30 px-2 py-0.5 text-xs font-semibold text-white/80">
                Support view
              </span>
            </div>
            <button
              type="button"
              onClick={() => {
                localStorage.removeItem('orderpilot_impersonating_from_admin');
                localStorage.removeItem('orderpilot_impersonated_business_name');
                window.location.href = currentWorkspace.id ? `/admin/businesses/${currentWorkspace.id}` : '/admin/businesses';
              }}
              className="inline-flex items-center gap-1.5 rounded-lg border border-white/30 px-3 py-1.5 text-sm font-semibold text-white transition-colors hover:bg-paper/10"
            >
              <ArrowLeft className="h-4 w-4" aria-hidden="true" />
              Return to Super Admin Console
            </button>
          </div>
        )}
        <Topbar />
        {/* The subscription banner sits under the page header (never above it), where the reference puts it. */}
        {isMonthly && !isImpersonating && <MonthlySubscriptionBanner />}
        <WhatsAppReconnectBanner />
        <MetaPaymentBanner />
        <main
          onTouchStart={handleTouchStart}
          onTouchMove={handleTouchMove}
          onTouchEnd={() => void handleTouchEnd()}
          className="flex-1 p-4 pb-24 sm:px-6 sm:py-4 lg:pb-6 max-w-7xl w-full mx-auto"
        >
          {(pullDistance >= 20 || pullRefreshing) && (
            <div
              role="status"
              className="mb-2 flex items-center justify-center gap-2 rounded-lg border border-line bg-accent-soft px-3 py-1.5 text-xs font-semibold text-accent-strong lg:hidden"
            >
              <RefreshCw className={cn('h-3.5 w-3.5 stroke-[2]', pullRefreshing && 'animate-spin')} aria-hidden="true" />
              <span>
                {pullRefreshing
                  ? 'Refreshing…'
                  : pullDistance >= 48
                    ? 'Release to refresh'
                    : 'Pull down to refresh'}
              </span>
            </div>
          )}
          {(isPrimaryMobileTab || showMobileDateFilter) && (
            <div className="mb-2.5 flex items-center justify-between gap-2 lg:hidden">
              <div className="min-w-0">
                {isPrimaryMobileTab && (
                  <h1 className="text-xl font-bold tracking-tight text-ink truncate">
                    {mobileTitle}
                  </h1>
                )}
                {mobileSubtitle && (
                  <p className="text-xs text-ink-muted">{mobileSubtitle}</p>
                )}
              </div>
              {showMobileDateFilter && <HeaderDateFilter />}
            </div>
          )}
          {/* New orders, payments and customers waiting for staff: a strip in the page, never a layer over it */}
          <OrderAlertCenter />
          <Suspense fallback={<RouteLoadingFallback />}>
            <Outlet />
          </Suspense>
        </main>
      </div>

      {/* Thumb-reach Mobile Bottom Navigation (< lg) */}
      <MobileBottomNav />

      {/* Global Drawers */}
      <Suspense fallback={null}>
        <OrderDetailDrawer />
        <EcommerceOrderDetailDrawer />
        <BookingDetailDrawer />
        <ClinicAppointmentDetailDrawer />
        <InquiryDetailDrawer />
        <CustomerDetailDrawer />
      </Suspense>
    </div>
    </TopWalletBannerContext.Provider>
    </AppShellContext.Provider>
  );
}
