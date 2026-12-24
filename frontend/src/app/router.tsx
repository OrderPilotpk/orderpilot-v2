import { lazy, Suspense } from 'react';
import { createBrowserRouter, Navigate } from 'react-router-dom';
import { AppErrorPage } from './AppErrorPage';
import { AppShell } from '../components/layout/AppShell';
import { useWorkspaceStore } from '../store/workspace.store';
import { BusinessVertical } from '../types';
import { Capability } from '../verticals/types';
import { getVerticalConfig } from '../verticals/registry';
import { RouteLoadingFallback } from '../components/shared/RouteLoadingFallback';

// Auth & Onboarding (eagerly loaded for immediate initial render/auth flows)
import { AuthGuard } from '../components/layout/AuthGuard';
import { SuperAdminGuard } from '../components/layout/SuperAdminGuard';
import { LoginPage } from '../features/auth/LoginPage';
import { SignupPage } from '../features/auth/SignupPage';
import { ForgotPasswordPage } from '../features/auth/ForgotPasswordPage';
import { VerifyEmailPage } from '../features/auth/VerifyEmailPage';
import { OnboardingWizard } from '../features/onboarding/OnboardingWizard';

// Super Admin Modules
const SuperAdminLayoutPage = lazy(() =>
  import('../features/superadmin/pages/SuperAdminLayoutPage').then((m) => ({ default: m.SuperAdminLayoutPage }))
);
const DashboardPage = lazy(() =>
  import('../features/superadmin/pages/DashboardPage').then((m) => ({ default: m.DashboardPage }))
);
const BusinessesListPage = lazy(() =>
  import('../features/superadmin/pages/BusinessesListPage').then((m) => ({ default: m.BusinessesListPage }))
);
const Business360DetailPage = lazy(() =>
  import('../features/superadmin/pages/Business360DetailPage').then((m) => ({ default: m.Business360DetailPage }))
);
const UsersListPage = lazy(() =>
  import('../features/superadmin/pages/UsersListPage').then((m) => ({ default: m.UsersListPage }))
);
const PlansBillingPage = lazy(() =>
  import('../features/superadmin/pages/PlansBillingPage').then((m) => ({ default: m.PlansBillingPage }))
);
const WhatsAppMonitoringPage = lazy(() =>
  import('../features/superadmin/pages/WhatsAppMonitoringPage').then((m) => ({ default: m.WhatsAppMonitoringPage }))
);
const AiUsageLegacyRedirect = lazy(() =>
  import('../features/superadmin/pages/AiUsageLegacyRedirect').then((m) => ({ default: m.AiUsageLegacyRedirect }))
);
const EmailLogPage = lazy(() =>
  import('../features/superadmin/pages/EmailLogPage').then((m) => ({ default: m.EmailLogPage }))
);
const AiUsageMonitoringPage = lazy(() =>
  import('../features/superadmin/pages/AiUsageMonitoringPage').then((m) => ({ default: m.AiUsageMonitoringPage }))
);
const CommercialBillingLegacyRedirect = lazy(() =>
  import('../features/superadmin/pages/CommercialBillingLegacyRedirect').then((m) => ({ default: m.CommercialBillingLegacyRedirect }))
);
const FinancePage = lazy(() =>
  import('../features/superadmin/pages/FinancePage').then((m) => ({ default: m.FinancePage }))
);
const RestaurantFinanceProfilePage = lazy(() =>
  import('../features/superadmin/pages/RestaurantFinanceProfilePage').then((m) => ({ default: m.RestaurantFinanceProfilePage }))
);
const BusinessIssuesPage = lazy(() =>
  import('../features/superadmin/pages/BusinessIssuesPage').then((m) => ({ default: m.BusinessIssuesPage }))
);
const ActivityLogsPage = lazy(() =>
  import('../features/superadmin/pages/ActivityLogsPage').then((m) => ({ default: m.ActivityLogsPage }))
);
const PlatformSettingsPage = lazy(() =>
  import('../features/superadmin/pages/PlatformSettingsPage').then((m) => ({ default: m.PlatformSettingsPage }))
);

// Lazy-loaded Restaurant Modules
const RestaurantDashboard = lazy(() =>
  import('../features/dashboard/RestaurantDashboard').then((m) => ({ default: m.RestaurantDashboard }))
);
const OrdersPage = lazy(() =>
  import('../features/orders/OrdersPage').then((m) => ({ default: m.OrdersPage }))
);
const KitchenPage = lazy(() =>
  import('../features/kitchen/KitchenPage').then((m) => ({ default: m.KitchenPage }))
);
const KdsPage = lazy(() =>
  import('../features/kds/KdsPage').then((m) => ({ default: m.KdsPage }))
);
const MenuPage = lazy(() =>
  import('../features/catalog/MenuPage').then((m) => ({ default: m.MenuPage }))
);
const TableOrderingPage = lazy(() =>
  import('../features/tables/TableOrderingPage').then((m) => ({ default: m.TableOrderingPage }))
);
const WebsitePage = lazy(() =>
  import('../features/website/WebsitePage').then((m) => ({ default: m.WebsitePage }))
);
const RestaurantAnalytics = lazy(() =>
  import('../features/analytics/RestaurantAnalytics').then((m) => ({ default: m.RestaurantAnalytics }))
);

// Lazy-loaded Salon Modules
const SalonDashboard = lazy(() =>
  import('../features/dashboard/SalonDashboard').then((m) => ({ default: m.SalonDashboard }))
);
const BookingsPage = lazy(() =>
  import('../features/salon/BookingsPage').then((m) => ({ default: m.BookingsPage }))
);
const ServicesPage = lazy(() =>
  import('../features/salon/ServicesPage').then((m) => ({ default: m.ServicesPage }))
);
const SalonAnalytics = lazy(() =>
  import('../features/analytics/SalonAnalytics').then((m) => ({ default: m.SalonAnalytics }))
);

// Lazy-loaded Ecommerce Modules
const EcommerceDashboard = lazy(() =>
  import('../features/dashboard/EcommerceDashboard').then((m) => ({ default: m.EcommerceDashboard }))
);
const EcommerceOrdersPage = lazy(() =>
  import('../features/ecommerce/EcommerceOrdersPage').then((m) => ({ default: m.EcommerceOrdersPage }))
);
const ProductsPage = lazy(() =>
  import('../features/ecommerce/ProductsPage').then((m) => ({ default: m.ProductsPage }))
);
const EcommerceAnalytics = lazy(() =>
  import('../features/analytics/EcommerceAnalytics').then((m) => ({ default: m.EcommerceAnalytics }))
);

// Lazy-loaded Clinic Modules
const ClinicDashboard = lazy(() =>
  import('../features/dashboard/ClinicDashboard').then((m) => ({ default: m.ClinicDashboard }))
);
const AppointmentsPage = lazy(() =>
  import('../features/clinic/AppointmentsPage').then((m) => ({ default: m.AppointmentsPage }))
);
const ClinicServicesPage = lazy(() =>
  import('../features/clinic/ClinicServicesPage').then((m) => ({ default: m.ClinicServicesPage }))
);
const ClinicAnalytics = lazy(() =>
  import('../features/analytics/ClinicAnalytics').then((m) => ({ default: m.ClinicAnalytics }))
);

// Lazy-loaded Shared Inquiries (Agency & Other)
const InquiriesPage = lazy(() =>
  import('../features/inquiries/InquiriesPage').then((m) => ({ default: m.InquiriesPage }))
);

// Lazy-loaded Agency Modules
const AgencyDashboard = lazy(() =>
  import('../features/dashboard/AgencyDashboard').then((m) => ({ default: m.AgencyDashboard }))
);
const AgencyServicesPage = lazy(() =>
  import('../features/agency/AgencyServicesPage').then((m) => ({ default: m.AgencyServicesPage }))
);
const AgencyAnalytics = lazy(() =>
  import('../features/analytics/AgencyAnalytics').then((m) => ({ default: m.AgencyAnalytics }))
);

// Lazy-loaded Other Modules
const OtherDashboard = lazy(() =>
  import('../features/dashboard/OtherDashboard').then((m) => ({ default: m.OtherDashboard }))
);
const OtherServicesPage = lazy(() =>
  import('../features/other/OtherServicesPage').then((m) => ({ default: m.OtherServicesPage }))
);
const OtherAnalytics = lazy(() =>
  import('../features/analytics/OtherAnalytics').then((m) => ({ default: m.OtherAnalytics }))
);

// Lazy-loaded Universal Modules
const CustomersPage = lazy(() =>
  import('../features/customers/CustomersPage').then((m) => ({ default: m.CustomersPage }))
);
const WhatsAppInbox = lazy(() =>
  import('../features/inbox/WhatsAppInbox').then((m) => ({ default: m.WhatsAppInbox }))
);
const BroadcastPage = lazy(() =>
  import('../features/broadcast/BroadcastPage').then((m) => ({ default: m.BroadcastPage }))
);
const KnowledgePage = lazy(() =>
  import('../features/knowledge/KnowledgePage').then((m) => ({ default: m.KnowledgePage }))
);
const SettingsPage = lazy(() =>
  import('../features/settings/SettingsRoute').then((m) => ({ default: m.SettingsRoute }))
);
const BillingPage = lazy(() =>
  import('../features/billing/BillingPage').then((m) => ({ default: m.BillingPage }))
);

// Vertical Component Module Registry
interface VerticalModuleDefinition {
  dashboard: React.LazyExoticComponent<React.ComponentType<any>>;
  analytics: React.LazyExoticComponent<React.ComponentType<any>>;
  orders?: React.LazyExoticComponent<React.ComponentType<any>>;
  services?: React.LazyExoticComponent<React.ComponentType<any>>;
}

const verticalModules: Partial<Record<BusinessVertical, VerticalModuleDefinition>> = {
  restaurant: {
    dashboard: RestaurantDashboard,
    analytics: RestaurantAnalytics,
    orders: OrdersPage,
  },
  salon: {
    dashboard: SalonDashboard,
    analytics: SalonAnalytics,
    services: ServicesPage,
  },
  ecommerce: {
    dashboard: EcommerceDashboard,
    analytics: EcommerceAnalytics,
    orders: EcommerceOrdersPage,
  },
  clinic: {
    dashboard: ClinicDashboard,
    analytics: ClinicAnalytics,
    services: ClinicServicesPage,
  },
  agency: {
    dashboard: AgencyDashboard,
    analytics: AgencyAnalytics,
    services: AgencyServicesPage,
  },
  other: {
    dashboard: OtherDashboard,
    analytics: OtherAnalytics,
    services: OtherServicesPage,
  },
};

// Dynamic Vertical Resolvers with Suspense fallback
function DynamicDashboard() {
  // Hooks first: the login redirect below depends on a localStorage flag that can flip between renders.
  const currentUser = useWorkspaceStore((s) => s.currentUser);
  const { currentWorkspace, workspaceStatus } = useWorkspaceStore();
  if (!authApi.isAuthenticated()) {
    return <Navigate to="/login" replace />;
  }
  const isImpersonating = typeof window !== 'undefined' && localStorage.getItem('orderpilot_impersonating_from_admin') === 'true';

  if (currentUser?.is_superadmin && !isImpersonating) {
    return <Navigate to="/admin" replace />;
  }
  if (workspaceStatus !== 'ready' || !currentWorkspace.vertical) {
    return <RouteLoadingFallback />;
  }
  const module = verticalModules[currentWorkspace.vertical];
  if (!module || !module.dashboard) {
    return (
      <div className="p-8 text-center bg-white rounded-xl border border-red-200 text-red-700">
        <h3 className="font-bold text-lg mb-1">Configuration Error</h3>
        <p className="text-sm">Unknown or unsupported business vertical: &quot;{currentWorkspace.vertical}&quot;.</p>
      </div>
    );
  }
  const DashboardComponent = module.dashboard;
  return (
    <Suspense fallback={<RouteLoadingFallback />}>
      <DashboardComponent />
    </Suspense>
  );
}

function DynamicOrders() {
  // Hooks first: the login redirect below depends on a localStorage flag that can flip between renders.
  const { currentWorkspace, workspaceStatus } = useWorkspaceStore();
  if (!authApi.isAuthenticated()) {
    return <Navigate to="/login" replace />;
  }
  if (workspaceStatus !== 'ready' || !currentWorkspace.vertical) {
    return <RouteLoadingFallback />;
  }
  const module = verticalModules[currentWorkspace.vertical];
  if (!module || !module.orders) {
    return (
      <div className="p-8 text-center bg-white rounded-xl border border-red-200 text-red-700">
        <h3 className="font-bold text-lg mb-1">Configuration Error</h3>
        <p className="text-sm">Orders module not available for vertical: &quot;{currentWorkspace.vertical}&quot;.</p>
      </div>
    );
  }
  const OrdersComponent = module.orders;
  return (
    <Suspense fallback={<RouteLoadingFallback />}>
      <OrdersComponent />
    </Suspense>
  );
}

function DynamicServices() {
  // Hooks first: the login redirect below depends on a localStorage flag that can flip between renders.
  const { currentWorkspace, workspaceStatus } = useWorkspaceStore();
  if (!authApi.isAuthenticated()) {
    return <Navigate to="/login" replace />;
  }
  if (workspaceStatus !== 'ready' || !currentWorkspace.vertical) {
    return <RouteLoadingFallback />;
  }
  const module = verticalModules[currentWorkspace.vertical];
  if (!module || !module.services) {
    return (
      <div className="p-8 text-center bg-white rounded-xl border border-red-200 text-red-700">
        <h3 className="font-bold text-lg mb-1">Configuration Error</h3>
        <p className="text-sm">Services/catalog module not available for vertical: &quot;{currentWorkspace.vertical}&quot;.</p>
      </div>
    );
  }
  const ServicesComponent = module.services;
  return (
    <Suspense fallback={<RouteLoadingFallback />}>
      <ServicesComponent />
    </Suspense>
  );
}

function DynamicAnalytics() {
  // Hooks first: the login redirect below depends on a localStorage flag that can flip between renders.
  const { currentWorkspace, workspaceStatus } = useWorkspaceStore();
  if (!authApi.isAuthenticated()) {
    return <Navigate to="/login" replace />;
  }
  if (workspaceStatus !== 'ready' || !currentWorkspace.vertical) {
    return <RouteLoadingFallback />;
  }
  const module = verticalModules[currentWorkspace.vertical];
  if (!module || !module.analytics) {
    return (
      <div className="p-8 text-center bg-white rounded-xl border border-red-200 text-red-700">
        <h3 className="font-bold text-lg mb-1">Configuration Error</h3>
        <p className="text-sm">Analytics module not available for vertical: &quot;{currentWorkspace.vertical}&quot;.</p>
      </div>
    );
  }
  const AnalyticsComponent = module.analytics;
  return (
    <Suspense fallback={<RouteLoadingFallback />}>
      <AnalyticsComponent />
    </Suspense>
  );
}

import { PremiumFeatureGuard } from '../components/shared/PremiumFeatureGuard';

// Capability Guard: Rejects navigation if active vertical lacks required capability
import { authApi } from '../api/auth.api';

export function CapabilityGuard({
  requiredCapability,
  children,
}: {
  requiredCapability: Capability;
  children: React.ReactElement;
}) {
  // Hooks first: the login redirect below depends on a localStorage flag that can flip between renders.
  const currentWorkspace = useWorkspaceStore((s) => s.currentWorkspace);
  if (!authApi.isAuthenticated()) {
    return <Navigate to="/login" replace />;
  }
  const vertical = currentWorkspace.vertical;
  const config = getVerticalConfig(vertical);
  if (!config.capabilities.includes(requiredCapability)) {
    return <Navigate to="/dashboard" replace />;
  }
  return children;
}

function RootIndexRedirect() {
  // Hooks first: the login redirect below depends on a localStorage flag that can flip between renders.
  const currentUser = useWorkspaceStore((s) => s.currentUser);
  if (!authApi.isAuthenticated()) {
    return <Navigate to="/login" replace />;
  }
  const isImpersonating = typeof window !== 'undefined' && localStorage.getItem('orderpilot_impersonating_from_admin') === 'true';

  if (currentUser?.is_superadmin && !isImpersonating) {
    return <Navigate to="/admin" replace />;
  }
  return <Navigate to="/dashboard" replace />;
}

export function PublicOnlyGuard({ children }: { children: React.ReactElement }) {
  if (authApi.isAuthenticated()) {
    const currentUser = useWorkspaceStore.getState().currentUser;
    const isImpersonating = typeof window !== 'undefined' && localStorage.getItem('orderpilot_impersonating_from_admin') === 'true';

    if (currentUser?.is_superadmin && !isImpersonating) {
      return <Navigate to="/admin" replace />;
    }
    // A pricing link (?plan= or ?model=) followed by someone who is already signed in goes to Billing (Change plan), never to a second sign-up.
    if (typeof window !== 'undefined' && window.location.pathname === '/signup' && /[?&](plan|model)=/.test(window.location.search)) {
      return <Navigate to="/billing" replace />;
    }
    return <Navigate to="/dashboard" replace />;
  }
  return children;
}


// One root route carries the error page for every page below it: a page that cannot load, or crashes, shows it (and
// reloads itself after a deploy) instead of the router's raw "Unexpected Application Error!". The routes are not
// indented one level deeper on purpose, to keep this change small.
export const router = createBrowserRouter([{
  errorElement: <AppErrorPage />,
  children: [
  {
    path: '/kds',
    element: (
      <Suspense fallback={<RouteLoadingFallback />}>
        <KdsPage />
      </Suspense>
    ),
  },
  // Auth routes
  {
    path: '/login',
    element: (
      <PublicOnlyGuard>
        <LoginPage />
      </PublicOnlyGuard>
    ),
  },
  {
    path: '/signup',
    element: (
      <PublicOnlyGuard>
        <SignupPage />
      </PublicOnlyGuard>
    ),
  },
  {
    path: '/forgot-password',
    element: (
      <PublicOnlyGuard>
        <ForgotPasswordPage />
      </PublicOnlyGuard>
    ),
  },
  {
    // Public: user arrives here from the verification email link.
    // No AuthGuard — the user is not logged in yet.
    path: '/verify-email',
    element: <VerifyEmailPage />,
  },
  {
    path: '/onboarding',
    element: <OnboardingWizard />,
  },

  // App Shell routes
  {
    path: '/',
    element: (
      <AuthGuard>
        <AppShell />
      </AuthGuard>
    ),
    children: [
      {
        index: true,
        element: <RootIndexRedirect />,
      },
      {
        path: 'dashboard',
        element: <DynamicDashboard />,
      },

      // Operations (Orders: Restaurant Kanban or Ecommerce Table)
      {
        path: 'orders',
        element: (
          <CapabilityGuard requiredCapability="orders">
            <DynamicOrders />
          </CapabilityGuard>
        ),
      },
      // Operations (Kitchen Screen: Restaurant orders capability)
      {
        path: 'kitchen',
        element: (
          <CapabilityGuard requiredCapability="orders">
            <KitchenPage />
          </CapabilityGuard>
        ),
      },
      // Operations (Products: Ecommerce capability)
      {
        path: 'products',
        element: (
          <CapabilityGuard requiredCapability="products">
            <ProductsPage />
          </CapabilityGuard>
        ),
      },
      // Operations (Menu & Table Ordering: Restaurant capability)
      {
        path: 'menu',
        element: (
          <CapabilityGuard requiredCapability="menu">
            <MenuPage />
          </CapabilityGuard>
        ),
      },
      {
        path: 'tables',
        element: (
          <CapabilityGuard requiredCapability="menu">
            <TableOrderingPage />
          </CapabilityGuard>
        ),
      },
      {
        path: 'website',
        element: (
          <CapabilityGuard requiredCapability="menu">
            <PremiumFeatureGuard feature="website_customization"><WebsitePage /></PremiumFeatureGuard>
          </CapabilityGuard>
        ),
      },
      // Operations (Salon capabilities)
      {
        path: 'bookings',
        element: (
          <CapabilityGuard requiredCapability="bookings">
            <BookingsPage />
          </CapabilityGuard>
        ),
      },
      // Operations (Clinic capabilities)
      {
        path: 'appointments',
        element: (
          <CapabilityGuard requiredCapability="appointments">
            <AppointmentsPage />
          </CapabilityGuard>
        ),
      },
      // Operations (Agency capabilities)
      {
        path: 'inquiries',
        element: (
          <CapabilityGuard requiredCapability="inquiries">
            <InquiriesPage />
          </CapabilityGuard>
        ),
      },
      // Operations (Services: Salon, Clinic & Agency)
      {
        path: 'services',
        element: (
          <CapabilityGuard requiredCapability="services">
            <DynamicServices />
          </CapabilityGuard>
        ),
      },
      // Universal Modules
      {
        path: 'customers',
        element: <CustomersPage />,
      },
      {
        path: 'inbox',
        element: <WhatsAppInbox />,
      },
      {
        path: 'broadcast',
        element: (
          <CapabilityGuard requiredCapability="broadcast">
            <PremiumFeatureGuard feature="broadcast">
              <BroadcastPage />
            </PremiumFeatureGuard>
          </CapabilityGuard>
        ),
      },
      {
        path: 'analytics',
        element: (
          <PremiumFeatureGuard feature="analytics">
            <DynamicAnalytics />
          </PremiumFeatureGuard>
        ),
      },
      {
        path: 'knowledge',
        element: (
          <PremiumFeatureGuard feature="knowledge_faqs">
            <KnowledgePage />
          </PremiumFeatureGuard>
        ),
      },
      {
        path: 'settings',
        element: <SettingsPage />,
      },
      {
        path: 'billing',
        element: <BillingPage />,
      },

      // Aliased /app/* routes for spec compatibility
      {
        path: 'app',
        children: [
          {
            index: true,
            element: <Navigate to="/dashboard" replace />,
          },
          {
            path: 'dashboard',
            element: <DynamicDashboard />,
          },
          {
            path: 'orders',
            element: (
              <CapabilityGuard requiredCapability="orders">
                <DynamicOrders />
              </CapabilityGuard>
            ),
          },
          {
            path: 'kitchen',
            element: (
              <CapabilityGuard requiredCapability="orders">
                <KitchenPage />
              </CapabilityGuard>
            ),
          },
          {
            path: 'products',
            element: (
              <CapabilityGuard requiredCapability="products">
                <ProductsPage />
              </CapabilityGuard>
            ),
          },
          {
            path: 'menu',
            element: (
              <CapabilityGuard requiredCapability="menu">
                <MenuPage />
              </CapabilityGuard>
            ),
          },
          {
            path: 'tables',
            element: (
              <CapabilityGuard requiredCapability="menu">
                <TableOrderingPage />
              </CapabilityGuard>
            ),
          },
          {
            path: 'website',
            element: (
              <CapabilityGuard requiredCapability="menu">
                <PremiumFeatureGuard feature="website_customization"><WebsitePage /></PremiumFeatureGuard>
              </CapabilityGuard>
            ),
          },
          {
            path: 'bookings',
            element: (
              <CapabilityGuard requiredCapability="bookings">
                <BookingsPage />
              </CapabilityGuard>
            ),
          },
          {
            path: 'appointments',
            element: (
              <CapabilityGuard requiredCapability="appointments">
                <AppointmentsPage />
              </CapabilityGuard>
            ),
          },
          {
            path: 'inquiries',
            element: (
              <CapabilityGuard requiredCapability="inquiries">
                <InquiriesPage />
              </CapabilityGuard>
            ),
          },
          {
            path: 'services',
            element: (
              <CapabilityGuard requiredCapability="services">
                <DynamicServices />
              </CapabilityGuard>
            ),
          },
          {
            path: 'customers',
            element: <CustomersPage />,
          },
          {
            path: 'inbox',
            element: <WhatsAppInbox />,
          },
          {
            path: 'broadcast',
            element: (
              <CapabilityGuard requiredCapability="broadcast">
                <PremiumFeatureGuard feature="broadcast">
                  <BroadcastPage />
                </PremiumFeatureGuard>
              </CapabilityGuard>
            ),
          },
          {
            path: 'analytics',
            element: (
          <PremiumFeatureGuard feature="analytics">
            <DynamicAnalytics />
          </PremiumFeatureGuard>
        ),
          },
          {
            path: 'knowledge',
            element: (
          <PremiumFeatureGuard feature="knowledge_faqs">
            <KnowledgePage />
          </PremiumFeatureGuard>
        ),
          },
          {
            path: 'settings',
            element: <SettingsPage />,
          },
          {
            path: 'billing',
            element: <BillingPage />,
          },
          {
            path: '*',
            element: <Navigate to="/dashboard" replace />,
          },
        ],
      },
      {
        path: '*',
        element: <Navigate to="/dashboard" replace />,
      },
    ],
  },
  // Dedicated Standalone Super Admin Section (Independent of AppShell)
  {
    path: '/admin',
    element: (
      <AuthGuard>
        <SuperAdminGuard>
          <Suspense fallback={<RouteLoadingFallback />}>
            <SuperAdminLayoutPage />
          </Suspense>
        </SuperAdminGuard>
      </AuthGuard>
    ),
    children: [
      {
        index: true,
        element: (
          <Suspense fallback={<RouteLoadingFallback />}>
            <DashboardPage />
          </Suspense>
        ),
      },
      {
        path: 'businesses',
        element: (
          <Suspense fallback={<RouteLoadingFallback />}>
            <BusinessesListPage />
          </Suspense>
        ),
      },
      {
        path: 'businesses/:businessId',
        element: (
          <Suspense fallback={<RouteLoadingFallback />}>
            <Business360DetailPage />
          </Suspense>
        ),
      },
      {
        path: 'users',
        element: (
          <Suspense fallback={<RouteLoadingFallback />}>
            <UsersListPage />
          </Suspense>
        ),
      },
      {
        path: 'plans',
        element: (
          <Suspense fallback={<RouteLoadingFallback />}>
            <PlansBillingPage />
          </Suspense>
        ),
      },
      {
        path: 'whatsapp',
        element: (
          <Suspense fallback={<RouteLoadingFallback />}>
            <WhatsAppMonitoringPage />
          </Suspense>
        ),
      },
      {
        path: 'ai-usage',
        element: (
          <Suspense fallback={<RouteLoadingFallback />}>
            <AiUsageLegacyRedirect />
          </Suspense>
        ),
      },
      {
        path: 'email-log',
        element: (
          <Suspense fallback={<RouteLoadingFallback />}>
            <EmailLogPage />
          </Suspense>
        ),
      },
      {
        path: 'ai-monitoring',
        element: (
          <Suspense fallback={<RouteLoadingFallback />}>
            <AiUsageMonitoringPage />
          </Suspense>
        ),
      },
      {
        path: 'commercial-billing',
        element: (
          <Suspense fallback={<RouteLoadingFallback />}>
            <CommercialBillingLegacyRedirect />
          </Suspense>
        ),
      },
      {
        path: 'finance',
        element: (
          <Suspense fallback={<RouteLoadingFallback />}>
            <FinancePage />
          </Suspense>
        ),
      },
      {
        path: 'finance/restaurants/:businessId',
        element: (
          <Suspense fallback={<RouteLoadingFallback />}>
            <RestaurantFinanceProfilePage />
          </Suspense>
        ),
      },
      {
        path: 'issues',
        element: (
          <Suspense fallback={<RouteLoadingFallback />}>
            <BusinessIssuesPage />
          </Suspense>
        ),
      },
      {
        path: 'activity',
        element: (
          <Suspense fallback={<RouteLoadingFallback />}>
            <ActivityLogsPage />
          </Suspense>
        ),
      },
      {
        path: 'settings',
        element: (
          <Suspense fallback={<RouteLoadingFallback />}>
            <PlatformSettingsPage />
          </Suspense>
        ),
      },
    ],
  },
  // Legacy alias for /superadmin -> /admin
  {
    path: '/superadmin/*',
    element: <Navigate to="/admin" replace />,
  },
]}]);
