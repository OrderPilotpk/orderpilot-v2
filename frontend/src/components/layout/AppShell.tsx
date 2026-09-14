import { lazy, Suspense } from 'react';
import { Outlet } from 'react-router-dom';
import { Sidebar } from './Sidebar';
import { Topbar } from './Topbar';
import { RouteLoadingFallback } from '../shared/RouteLoadingFallback';
import { useSoundAlerts } from '../../hooks/useSoundAlerts';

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

  return (
    <div className="min-h-screen bg-brand-bg text-brand-slate flex">
      {/* Dynamic Unified Sidebar */}
      <Sidebar />

      {/* Main App Container */}
      <div className="flex-1 flex flex-col min-w-0 lg:pl-64">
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
