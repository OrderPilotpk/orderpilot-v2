import { lazy, Suspense } from 'react';
import { Outlet } from 'react-router-dom';
import { Eye, ArrowLeft } from 'lucide-react';
import { Sidebar } from './Sidebar';
import { Topbar } from './Topbar';
import { RouteLoadingFallback } from '../shared/RouteLoadingFallback';
import { useSoundAlerts } from '../../hooks/useSoundAlerts';
import { useWorkspaceStore } from '../../store/workspace.store';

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
  useSoundAlerts();
  const { currentWorkspace, currentUser } = useWorkspaceStore();
  const isImpersonating = Boolean(
    currentUser?.is_superadmin && localStorage.getItem('orderpilot_impersonating_from_admin') === 'true'
  );

  return (
    <div className="min-h-screen bg-brand-bg text-brand-slate flex">
      {/* Dynamic Unified Sidebar */}
      <Sidebar />

      {/* Main App Container */}
      <div className="flex-1 flex flex-col min-w-0 lg:pl-64">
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
        <main className="flex-1 p-4 sm:p-6 max-w-7xl w-full mx-auto">
          <Suspense fallback={<RouteLoadingFallback />}>
            <Outlet />
          </Suspense>
        </main>
      </div>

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
