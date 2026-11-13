import { lazy, Suspense } from 'react';
import { Outlet } from 'react-router-dom';
import { Eye, ArrowLeft, AlertTriangle } from 'lucide-react';
import { Sidebar } from './Sidebar';
import { Topbar } from './Topbar';
import { RouteLoadingFallback } from '../shared/RouteLoadingFallback';
import { OrderAlertCenter } from '../../features/alerts/OrderAlertCenter';
import { WhatsAppReconnectBanner } from './WhatsAppReconnectBanner';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useSubscription } from '../../hooks/useSubscription';
import { useAccessStatus } from '../../hooks/useAccessStatus';
import { accessView, formatInZone } from '../../lib/billingDisplay';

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

export function AppShell() {
  const { currentWorkspace, currentUser } = useWorkspaceStore();
  const { subscription } = useSubscription();
  const { access } = useAccessStatus();
  const isPrepaid = access?.billing_mode === 'prepaid';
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
  const canOpenBilling = ['owner', 'manager'].includes(String(currentUser?.role || '').toLowerCase());
  const isImpersonating = Boolean(
    currentUser?.is_superadmin && localStorage.getItem('orderpilot_impersonating_from_admin') === 'true'
  );

  return (
    <div className="min-h-screen bg-brand-bg text-brand-slate flex">
      {/* Dynamic Unified Sidebar */}
      <Sidebar />

      {/* Main App Container */}
      <div className="flex-1 flex flex-col min-w-0 lg:pl-64">
        {showWalletBanner && !isImpersonating && (
          <div role="status" data-testid="wallet-banner" className="px-4 py-2 text-xs flex flex-wrap items-center justify-between gap-2 z-40 sticky top-0 border-b font-medium bg-amber-50 text-amber-900 border-amber-200">
            <div className="flex items-start gap-2">
              <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
              <span>
                <strong>WhatsApp AI is paused — wallet top-up required.</strong>{' '}
                <span className="font-normal">Your orders, inbox and QR/Web ordering remain available.</span>
              </span>
            </div>
            {canOpenBilling && (
              <a
                href="/settings?tab=billing_usage"
                className="px-3 py-1 bg-amber-600 text-white rounded-lg text-xs font-bold hover:bg-amber-700 transition-colors shrink-0"
              >
                Add Wallet Funds
              </a>
            )}
          </div>
        )}
        {commercial && !isImpersonating && (
          <div
            role="status"
            data-testid="commercial-access-banner"
            data-state={commercial.state}
            className={`px-4 py-2 text-xs flex flex-wrap items-center justify-between gap-2 z-40 sticky top-0 border-b font-medium ${
              commercial.state === 'paused' ? 'bg-rose-50 text-rose-900 border-rose-200' : 'bg-amber-50 text-amber-900 border-amber-200'
            }`}
          >
            <div className="flex items-start gap-2">
              <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
              <span>
                <strong>
                  {commercial.state === 'paused'
                    ? (commercial.closedPhrase ? `New ${commercial.closedPhrase} orders are paused — wallet top-up required.` : 'Wallet top-up required.')
                    : commercial.deadlineIso
                      ? `Add wallet funds by ${formatInZone(commercial.deadlineIso, currentWorkspace.timezone)} to keep online ordering open.`
                      : 'Add wallet funds to keep online ordering open.'}
                </strong>{' '}
                <span className="font-normal">New WhatsApp AI orders need verified funds. Your dashboard, existing orders and billing stay available.</span>
              </span>
            </div>
            {canOpenBilling && (
              <a href="/settings?tab=billing_usage" className="px-3 py-1 bg-amber-600 text-white rounded-lg text-xs font-bold hover:bg-amber-700 transition-colors shrink-0">
                Add Wallet Funds
              </a>
            )}
          </div>
        )}
        {subscription && !isPrepaid && (subscription.status === 'grace_period' || subscription.status === 'expired') && !isImpersonating && (
          <div className={`px-4 py-2 text-xs flex items-center justify-between z-40 sticky top-0 border-b font-medium shadow-xs ${
            subscription.status === 'expired'
              ? 'bg-rose-600 text-white border-rose-700'
              : 'bg-amber-500 text-white border-amber-600'
          }`}>
            <div className="flex items-center gap-2">
              <AlertTriangle className="w-4 h-4 shrink-0" />
              <span>
                {subscription.status === 'expired'
                  ? 'Your SaaS subscription has expired. AI automation is paused.'
                  : 'Your subscription is in grace period. Please renew to avoid service disruption.'}
              </span>
            </div>
            <a
              href="/settings?tab=billing_usage"
              className="px-3 py-1 bg-white text-slate-900 rounded-lg text-xs font-bold hover:bg-slate-100 transition-colors shrink-0 shadow-xs"
            >
              Renew / Manage Plan
            </a>
          </div>
        )}
        {isImpersonating && (
          <div className="bg-gradient-to-r from-purple-800 via-indigo-800 to-purple-900 text-white px-4 py-2 text-xs flex flex-wrap items-center justify-between shadow-md z-40 sticky top-0 border-b border-purple-700/50">
            <div className="flex items-center gap-2 font-medium">
              <Eye className="w-4 h-4 text-purple-200 shrink-0 animate-pulse" />
              <span>
                Viewing <strong>{currentWorkspace.name || 'Store'}</strong> as <strong>Super Admin</strong>
              </span>
              <span className="px-2 py-0.5 rounded-full bg-purple-600/60 text-purple-100 text-[10px] font-bold uppercase tracking-wider border border-purple-400/30">
                Support View
              </span>
            </div>
            <button
              type="button"
              onClick={() => {
                localStorage.removeItem('orderpilot_impersonating_from_admin');
                localStorage.removeItem('orderpilot_impersonated_business_name');
                window.location.href = currentWorkspace.id ? `/admin/businesses/${currentWorkspace.id}` : '/admin/businesses';
              }}
              className="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-white/15 hover:bg-white/25 text-white font-semibold transition-colors border border-white/20 text-xs shadow-xs"
            >
              <ArrowLeft className="w-3.5 h-3.5" />
              Return to Super Admin Console
            </button>
          </div>
        )}
        <Topbar />
        <WhatsAppReconnectBanner />
        <main className="flex-1 p-4 sm:p-6 max-w-7xl w-full mx-auto">
          <Suspense fallback={<RouteLoadingFallback />}>
            <Outlet />
          </Suspense>
        </main>
      </div>

      {/* New orders, payments and customers waiting for staff: stays until the owner acts */}
      <OrderAlertCenter />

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
  );
}
