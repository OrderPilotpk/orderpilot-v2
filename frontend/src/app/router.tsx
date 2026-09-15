import { lazy, Suspense } from 'react';
import { createBrowserRouter, Navigate } from 'react-router-dom';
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
import { OnboardingWizard } from '../features/onboarding/OnboardingWizard';

// Super Admin Modules
const SuperAdminDashboard = lazy(() =>
  import('../features/superadmin/SuperAdminDashboard').then((m) => ({ default: m.SuperAdminDashboard }))
);
const TenantsManagementPage = lazy(() =>
  import('../features/superadmin/TenantsManagementPage').then((m) => ({ default: m.TenantsManagementPage }))
);
const GatewayMonitorPage = lazy(() =>
  import('../features/superadmin/GatewayMonitorPage').then((m) => ({ default: m.GatewayMonitorPage }))
);
const AiUsagePage = lazy(() =>
  import('../features/superadmin/AiUsagePage').then((m) => ({ default: m.AiUsagePage }))
);

// Lazy-loaded Restaurant Modules
const RestaurantDashboard = lazy(() =>
  import('../features/dashboard/RestaurantDashboard').then((m) => ({ default: m.RestaurantDashboard }))
);
const OrdersPage = lazy(() =>
  import('../features/orders/OrdersPage').then((m) => ({ default: m.OrdersPage }))
);
const MenuPage = lazy(() =>
  import('../features/catalog/MenuPage').then((m) => ({ default: m.MenuPage }))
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
  import('../features/settings/SettingsPage').then((m) => ({ default: m.SettingsPage }))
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
  const vertical = useWorkspaceStore((s) => s.currentWorkspace.vertical);
  const DashboardComponent = verticalModules[vertical]?.dashboard || RestaurantDashboard;
  return (
    <Suspense fallback={<RouteLoadingFallback />}>
      <DashboardComponent />
    </Suspense>
  );
}

function DynamicOrders() {
  const vertical = useWorkspaceStore((s) => s.currentWorkspace.vertical);
  const OrdersComponent = verticalModules[vertical]?.orders || OrdersPage;
  return (
    <Suspense fallback={<RouteLoadingFallback />}>
      <OrdersComponent />
    </Suspense>
  );
}

function DynamicServices() {
  const vertical = useWorkspaceStore((s) => s.currentWorkspace.vertical);
  const ServicesComponent = verticalModules[vertical]?.services || ServicesPage;
  return (
    <Suspense fallback={<RouteLoadingFallback />}>
      <ServicesComponent />
    </Suspense>
  );
}

function DynamicAnalytics() {
  const vertical = useWorkspaceStore((s) => s.currentWorkspace.vertical);
  const AnalyticsComponent = verticalModules[vertical]?.analytics || RestaurantAnalytics;
  return (
    <Suspense fallback={<RouteLoadingFallback />}>
      <AnalyticsComponent />
    </Suspense>
  );
}

// Capability Guard: Rejects navigation if active vertical lacks required capability
import { authApi } from '../api/auth.api';

export function CapabilityGuard({
  requiredCapability,
  children,
}: {
  requiredCapability: Capability;
  children: React.ReactElement;
}) {
  const vertical = useWorkspaceStore((s) => s.currentWorkspace.vertical);
  const config = getVerticalConfig(vertical);
  if (!config.capabilities.includes(requiredCapability)) {
    return <Navigate to="/dashboard" replace />;
  }
  return children;
}

export function PublicOnlyGuard({ children }: { children: React.ReactElement }) {
  if (authApi.isAuthenticated()) {
    return <Navigate to="/dashboard" replace />;
  }
  return children;
}

export const router = createBrowserRouter([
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
        element: <Navigate to="/dashboard" replace />,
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
      // Operations (Products: Ecommerce capability)
      {
        path: 'products',
        element: (
          <CapabilityGuard requiredCapability="products">
            <ProductsPage />
          </CapabilityGuard>
        ),
      },
      // Operations (Menu: Restaurant capability)
      {
        path: 'menu',
        element: (
          <CapabilityGuard requiredCapability="menu">
            <MenuPage />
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
        element: <BroadcastPage />,
      },
      {
        path: 'analytics',
        element: <DynamicAnalytics />,
      },
      {
        path: 'knowledge',
        element: <KnowledgePage />,
      },
      {
        path: 'settings',
        element: <SettingsPage />,
      },
      // Super Admin Platform Control Tower Modules
      {
        path: 'superadmin',
        element: (
          <SuperAdminGuard>
            <SuperAdminDashboard />
          </SuperAdminGuard>
        ),
      },
      {
        path: 'superadmin/tenants',
        element: (
          <SuperAdminGuard>
            <TenantsManagementPage />
          </SuperAdminGuard>
        ),
      },
      {
        path: 'superadmin/gateway',
        element: (
          <SuperAdminGuard>
            <GatewayMonitorPage />
          </SuperAdminGuard>
        ),
      },
      {
        path: 'superadmin/ai',
        element: (
          <SuperAdminGuard>
            <AiUsagePage />
          </SuperAdminGuard>
        ),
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
            element: <BroadcastPage />,
          },
          {
            path: 'analytics',
            element: <DynamicAnalytics />,
          },
          {
            path: 'knowledge',
            element: <KnowledgePage />,
          },
          {
            path: 'settings',
            element: <SettingsPage />,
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
]);
