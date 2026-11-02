// @vitest-environment happy-dom
import { describe, expect, it, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, cleanup, fireEvent } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { computeBusinessDisplayStatus, BusinessesListPage } from '../features/superadmin/pages/BusinessesListPage';
import { StatusBadge } from '../features/superadmin/components/StatusBadge';
import { DashboardPage } from '../features/superadmin/pages/DashboardPage';
import { Business360DetailPage } from '../features/superadmin/pages/Business360DetailPage';
import { SuspendBusinessModal } from '../features/superadmin/modals/SuspendBusinessModal';
import * as superadminHooks from '../hooks/useSuperAdmin';

// Mock recharts so charts render without svg/canvas errors in happy-dom
vi.mock('recharts', () => ({
  ResponsiveContainer: ({ children }: any) => <div>{children}</div>,
  LineChart: () => <div data-testid="line-chart" />,
  Line: () => null,
  XAxis: () => null,
  YAxis: () => null,
  CartesianGrid: () => null,
  Tooltip: () => null,
  PieChart: () => <div data-testid="pie-chart" />,
  Pie: () => null,
  Cell: () => null,
  BarChart: () => <div data-testid="bar-chart" />,
  Bar: () => null,
  Legend: () => null,
}));

// Mock commercialBillingAdminApi
vi.mock('../features/superadmin/api/commercialBillingAdminApi', () => ({
  commercialBillingAdminApi: {
    overview: vi.fn().mockResolvedValue({
      net_revenue: { formatted: 'Rs. 0' },
    }),
  },
}));

describe('SuperAdmin Trial Visibility & Status Precedence Tests', () => {
  let queryClient: QueryClient;

  beforeEach(() => {
    vi.clearAllMocks();
    queryClient = new QueryClient({
      defaultOptions: {
        queries: { retry: false },
      },
    });
  });

  afterEach(() => {
    cleanup();
  });

  const renderWithProviders = (ui: React.ReactElement, initialEntries = ['/']) => {
    return render(
      <QueryClientProvider client={queryClient}>
        <MemoryRouter initialEntries={initialEntries}>
          {ui}
        </MemoryRouter>
      </QueryClientProvider>
    );
  };

  it('1. Status Precedence: is_active=true + is_trial_expired=true renders "Trial Expired", NOT "Active"', () => {
    const expiredBusinessItem = {
      id: 'biz-1',
      name: 'Test Expired Restaurant',
      is_active: true,
      approval_status: 'approved',
      is_trial_expired: true,
      is_trial_active: false,
      trial_ends_at: '2026-10-01T00:00:00Z',
    };

    const computedStatus = computeBusinessDisplayStatus(expiredBusinessItem);
    expect(computedStatus).toBe('trial_expired');

    render(<StatusBadge status={computedStatus} />);
    expect(screen.getByText('Trial Expired')).toBeDefined();
    expect(screen.queryByText('Active')).toBeNull();
  });

  it('2. Status Precedence: active trial renders "Trial Active"', () => {
    const activeTrialBusinessItem = {
      id: 'biz-2',
      name: 'Test Active Trial Restaurant',
      is_active: true,
      approval_status: 'approved',
      is_trial_expired: false,
      is_trial_active: true,
      trial_ends_at: '2026-10-10T00:00:00Z',
    };

    const computedStatus = computeBusinessDisplayStatus(activeTrialBusinessItem);
    expect(computedStatus).toBe('trial_active');

    render(<StatusBadge status={computedStatus} />);
    expect(screen.getByText('Trial Active')).toBeDefined();
  });

  it('3 & 4. BusinessesListPage: URL ?status=expired initializes dropdown and requests status=expired', () => {
    const mockBusinessesApi = vi.spyOn(superadminHooks, 'useSuperAdminBusinesses').mockReturnValue({
      data: {
        data: [
          {
            id: 'biz-exp-1',
            name: 'Test Restaurant1',
            type: 'restaurant',
            is_active: true,
            approval_status: 'approved',
            is_trial_expired: true,
            is_trial_active: false,
            trial_ends_at: '2026-10-01T10:00:00Z',
            owner: { name: 'Abdul Wajid Khan', email: 'wajid@test.com' },
          },
        ],
        meta: { total: 1, current_page: 1, last_page: 1 },
      },
      isLoading: false,
    } as any);

    renderWithProviders(<BusinessesListPage />, ['/admin/businesses?status=expired']);

    // Hook called with status: 'expired'
    expect(mockBusinessesApi).toHaveBeenCalledWith(
      expect.objectContaining({ status: 'expired' })
    );

    // Select dropdown has value 'expired'
    const statusSelect = screen.getByDisplayValue('Expired') as HTMLSelectElement;
    expect(statusSelect).toBeDefined();
    expect(statusSelect.value).toBe('expired');

    // Table displays "Trial Expired" for the business, NOT "Active"
    const trialBadges = screen.getAllByText('Trial Expired');
    expect(trialBadges.length).toBeGreaterThan(0);

    const tableRow = screen.getByRole('row', { name: /Test Restaurant1/i });
    expect(tableRow).toBeDefined();
    expect(tableRow.textContent).toContain('Trial Expired');
    expect(tableRow.textContent).not.toContain('Active');
  });

  it('5. DashboardPage: uses real API trial counts, not hardcoded zeros', () => {
    vi.spyOn(superadminHooks, 'useSuperAdminOverview').mockReturnValue({
      data: {
        kpis: {
          total_businesses: 10,
          active_businesses: 5,
          trial_active_businesses: 3,
          trial_expired_businesses: 2,
          suspended_businesses: 0,
          total_users: 15,
          total_orders: 120,
        },
        trial_alerts: [],
        businesses_by_type: {},
        growth_trend: [],
        platform_activity: [],
        recent_businesses: [],
      },
      isLoading: false,
    } as any);

    vi.spyOn(superadminHooks, 'useSuperAdminHealth').mockReturnValue({
      data: null,
    } as any);

    renderWithProviders(<DashboardPage />);

    // Must display real trial counts
    expect(screen.getByText('3 Trial')).toBeDefined();
    expect(screen.getByText('2 Expired')).toBeDefined();
    expect(screen.getByText('5 Active')).toBeDefined();
  });

  it('6 & 7. DashboardPage: real expired trial alert rendered and no fake subscription alerts exist', () => {
    vi.spyOn(superadminHooks, 'useSuperAdminOverview').mockReturnValue({
      data: {
        kpis: {
          total_businesses: 1,
          active_businesses: 0,
          trial_active_businesses: 0,
          trial_expired_businesses: 1,
          suspended_businesses: 0,
        },
        trial_alerts: [
          {
            business_id: 'biz-target-99',
            business_name: 'Test Restaurant1',
            owner_name: 'Abdul Wajid Khan',
            owner_email: 'wajid@test.com',
            phone: '+923001234567',
            trial_ends_at: '2026-10-01T00:00:00Z',
            expired_for_seconds: 86400,
          },
        ],
        recent_businesses: [],
      },
      isLoading: false,
    } as any);

    vi.spyOn(superadminHooks, 'useSuperAdminHealth').mockReturnValue({
      data: null,
    } as any);

    renderWithProviders(<DashboardPage />);

    // Real alert appears
    const matchingElements = screen.getAllByText('Test Restaurant1');
    expect(matchingElements.length).toBeGreaterThan(0);
    expect(screen.getByText(/Owner: Abdul Wajid Khan/)).toBeDefined();
    expect(screen.getByText('View Business')).toBeDefined();
    expect(screen.getByText('View all expired trials')).toBeDefined();

    // Fake operational alerts must NOT appear
    expect(screen.queryByText('Skin & Glow Clinic')).toBeNull();
    expect(screen.queryByText('The Grand Biryani')).toBeNull();
    expect(screen.queryByText('Creative Studio')).toBeNull();
    expect(screen.queryByText('Subscription expired')).toBeNull();
    expect(screen.queryByText('New business registered')).toBeNull();
  });

  it('8. Business360DetailPage: displays Trial Expired warning banner and correct actions based on is_active', () => {
    // A) approved, is_active=true, trial expired
    const mockDetailHook = vi.spyOn(superadminHooks, 'useSuperAdminBusinessDetail').mockReturnValue({
      data: {
        id: 'biz-detail-1',
        name: 'Test Restaurant1',
        type: 'restaurant',
        status: 'trial_expired',
        approval_status: 'approved',
        is_active: true,
        is_trial_expired: true,
        is_trial_active: false,
        trial_ends_at: '2026-10-01T00:00:00Z',
        ownerName: 'Abdul Wajid Khan',
        email: 'wajid@test.com',
        phone: '+923001234567',
        plan: 'Business Plan',
        metrics: { totalTransactions: 10, revenue: 5000 },
      },
      isLoading: false,
      isError: false,
    } as any);

    const { unmount: unmountA } = renderWithProviders(
      <Routes>
        <Route path="/admin/businesses/:businessId" element={<Business360DetailPage />} />
      </Routes>,
      ['/admin/businesses/biz-detail-1']
    );

    // Warning banner is visible
    expect(screen.getAllByText('Trial Expired').length).toBeGreaterThan(0);
    expect(screen.getByText(/Workspace login is currently blocked/)).toBeDefined();
    // Action button in More Actions is "Security suspend" because is_active is true
    fireEvent.click(screen.getByRole('button', { name: /More Actions/i }));
    expect(screen.getByRole('button', { name: /Security suspend/i })).toBeDefined();
    expect(screen.queryByRole('button', { name: /Review reactivation/i })).toBeNull();
    unmountA();

    // B) is_active=false -> Suspended, Reactivate Business, no warning banner
    mockDetailHook.mockReturnValue({
      data: {
        id: 'biz-detail-2',
        name: 'Test Suspended Restaurant',
        type: 'restaurant',
        status: 'suspended',
        approval_status: 'approved',
        is_active: false,
        is_trial_expired: true,
        is_trial_active: false,
        trial_ends_at: '2026-10-01T00:00:00Z',
        ownerName: 'Abdul Wajid Khan',
        email: 'wajid@test.com',
        phone: '+923001234567',
        plan: 'Business Plan',
        metrics: { totalTransactions: 10, revenue: 5000 },
      },
      isLoading: false,
      isError: false,
    } as any);

    renderWithProviders(
      <Routes>
        <Route path="/admin/businesses/:businessId" element={<Business360DetailPage />} />
      </Routes>,
      ['/admin/businesses/biz-detail-2']
    );

    // Shows Suspended
    expect(screen.getAllByText('Suspended').length).toBeGreaterThan(0);
    // Action button in More Actions is "Review reactivation"
    fireEvent.click(screen.getByRole('button', { name: /More Actions/i }));
    expect(screen.getByRole('button', { name: /Review reactivation/i })).toBeDefined();
    expect(screen.queryByRole('button', { name: /Security suspend/i })).toBeNull();
    // No active trial expiry banner
    expect(screen.queryByText(/Workspace login is currently blocked/)).toBeNull();
  });

  it('9. Operational Suspension Controls: is_active determines Suspend vs Activate, NOT trial status', () => {
    const onConfirmMock = vi.fn();

    // A) is_active=true, status=trial_expired -> Suspend flow
    const { unmount: unmountA } = render(
      <SuspendBusinessModal
        business={{
          id: 'biz-exp-active',
          name: 'Expired Active Cafe',
          status: 'expired' as any,
          isActive: true,
          type: 'restaurant',
          ownerName: 'Wajid',
          email: 'w@test.com',
          phone: '+92300',
          plan: 'Business',
          whatsappStatus: 'disconnected',
          whatsappNumber: 'N/A',
          aiEnabled: false,
          onboardingStatus: 'complete',
          joinedAt: 'now',
          lastActiveAt: 'now',
          address: '',
          timezone: 'UTC',
          currency: 'PKR',
          metrics: {} as any,
          operationalConfig: {},
        }}
        isOpen={true}
        onClose={() => {}}
        onConfirm={onConfirmMock}
      />
    );

    expect(screen.getByRole('heading', { name: 'Suspend Business' })).toBeDefined();
    expect(screen.getByText('Confirm Suspension')).toBeDefined();
    expect(screen.queryByText('Reactivate Business')).toBeNull();
    unmountA();

    // B) is_active=true, status=trial_active -> Suspend flow
    const { unmount: unmountB } = render(
      <SuspendBusinessModal
        business={{
          id: 'biz-trial-active',
          name: 'Active Trial Cafe',
          status: 'trial' as any,
          isActive: true,
          type: 'restaurant',
          ownerName: 'Wajid',
          email: 'w@test.com',
          phone: '+92300',
          plan: 'Business',
          whatsappStatus: 'disconnected',
          whatsappNumber: 'N/A',
          aiEnabled: false,
          onboardingStatus: 'complete',
          joinedAt: 'now',
          lastActiveAt: 'now',
          address: '',
          timezone: 'UTC',
          currency: 'PKR',
          metrics: {} as any,
          operationalConfig: {},
        }}
        isOpen={true}
        onClose={() => {}}
        onConfirm={onConfirmMock}
      />
    );

    expect(screen.getByRole('heading', { name: 'Suspend Business' })).toBeDefined();
    expect(screen.getByText('Confirm Suspension')).toBeDefined();
    unmountB();

    // C) is_active=false, status=suspended -> Activate flow
    render(
      <SuspendBusinessModal
        business={{
          id: 'biz-suspended',
          name: 'Suspended Cafe',
          status: 'suspended' as any,
          isActive: false,
          type: 'restaurant',
          ownerName: 'Wajid',
          email: 'w@test.com',
          phone: '+92300',
          plan: 'Business',
          whatsappStatus: 'disconnected',
          whatsappNumber: 'N/A',
          aiEnabled: false,
          onboardingStatus: 'complete',
          joinedAt: 'now',
          lastActiveAt: 'now',
          address: '',
          timezone: 'UTC',
          currency: 'PKR',
          metrics: {} as any,
          operationalConfig: {},
        }}
        isOpen={true}
        onClose={() => {}}
        onConfirm={onConfirmMock}
      />
    );

    expect(screen.getByRole('heading', { name: 'Activate Business' })).toBeDefined();
    expect(screen.getByText('Reactivate Business')).toBeDefined();
    expect(screen.queryByText('Confirm Suspension')).toBeNull();
  });

  it('10. StatusBadge Dot Colors: Active=green, Trial Active=amber, Trial Expired=rose, Suspended=rose, Pending=amber', () => {
    const { container: cActive } = render(<StatusBadge status="active" />);
    expect(cActive.querySelector('.bg-emerald-500')).not.toBeNull();

    const { container: cTrialActive } = render(<StatusBadge status="trial_active" />);
    expect(cTrialActive.querySelector('.bg-amber-500')).not.toBeNull();
    expect(cTrialActive.querySelector('.bg-emerald-500')).toBeNull();

    const { container: cTrialExpired } = render(<StatusBadge status="trial_expired" />);
    expect(cTrialExpired.querySelector('.bg-rose-500')).not.toBeNull();
    expect(cTrialExpired.querySelector('.bg-amber-500')).toBeNull();

    const { container: cSuspended } = render(<StatusBadge status="suspended" />);
    expect(cSuspended.querySelector('.bg-rose-500')).not.toBeNull();

    const { container: cPending } = render(<StatusBadge status="pending" />);
    expect(cPending.querySelector('.bg-amber-500')).not.toBeNull();
  });

  it('11. Suspended + expired historical date precedence: is_active=false renders Suspended, NOT Trial Expired', () => {
    const suspendedPastTrial = {
      id: 'biz-susp-past',
      name: 'Suspended Old Trial',
      is_active: false,
      approval_status: 'approved',
      is_trial_expired: true,
      trial_ends_at: '2026-09-01T00:00:00Z',
    };

    const computed = computeBusinessDisplayStatus(suspendedPastTrial);
    expect(computed).toBe('suspended');

    render(<StatusBadge status={computed} />);
    expect(screen.getByText('Suspended')).toBeDefined();
    expect(screen.queryByText('Trial Expired')).toBeNull();
  });

  it('12. Regression: paid/non-trial account retaining future trial_ends_at does NOT display Trial Active', () => {
    const paidBusinessWithResidualTrialTimestamp = {
      id: 'biz-paid',
      name: 'Paid Upgraded Business',
      is_active: true,
      approval_status: 'approved',
      is_trial_active: false,
      is_trial_expired: false,
      trial_ends_at: '2026-12-31T00:00:00Z', // future date
    };

    const computed = computeBusinessDisplayStatus(paidBusinessWithResidualTrialTimestamp);
    expect(computed).toBe('active');
    expect(computed).not.toBe('trial_active');

    render(<StatusBadge status={computed} />);
    expect(screen.getByText('Active')).toBeDefined();
    expect(screen.queryByText('Trial Active')).toBeNull();
  });

  it('13. Dashboard Recent Businesses: renders authoritative lifecycle status from backend', () => {
    vi.spyOn(superadminHooks, 'useSuperAdminOverview').mockReturnValue({
      data: {
        kpis: {
          total_businesses: 4,
          active_businesses: 1,
          trial_active_businesses: 1,
          trial_expired_businesses: 1,
          suspended_businesses: 1,
          total_users: 10,
          total_orders: 50,
          total_revenue: 100000,
          total_messages: 500,
          ai_messages: 300,
          human_messages: 200,
          ai_automation_rate: 60,
        },
        trial_alerts: [],
        growth_trend: [],
        platform_activity: [],
        recent_businesses: [
          {
            id: 'biz-rec-exp',
            name: 'Recent Expired Cafe',
            type: 'restaurant',
            owner_name: 'Wajid',
            plan: 'Business Plan',
            whatsapp_status: 'connected',
            is_active: true,
            is_trial_expired: true,
            is_trial_active: false,
            status: 'trial_expired',
            created_at: '2026-10-01T00:00:00Z',
          },
          {
            id: 'biz-rec-trial',
            name: 'Recent Active Trial Salon',
            type: 'salon',
            owner_name: 'Sara',
            plan: 'Business Plan',
            whatsapp_status: 'disconnected',
            is_active: true,
            is_trial_expired: false,
            is_trial_active: true,
            status: 'trial_active',
            created_at: '2026-10-02T00:00:00Z',
          },
          {
            id: 'biz-rec-active',
            name: 'Recent Active Store',
            type: 'ecommerce',
            owner_name: 'Bilal',
            plan: 'Pro Plan',
            whatsapp_status: 'connected',
            is_active: true,
            is_trial_expired: false,
            is_trial_active: false,
            status: 'active',
            created_at: '2026-10-02T12:00:00Z',
          },
          {
            id: 'biz-rec-susp',
            name: 'Recent Suspended Clinic',
            type: 'clinic',
            owner_name: 'Dr. Ali',
            plan: 'Starter Plan',
            whatsapp_status: 'disconnected',
            is_active: false,
            is_trial_expired: false,
            is_trial_active: false,
            status: 'suspended',
            created_at: '2026-10-03T00:00:00Z',
          },
        ],
      },
      isLoading: false,
    } as any);

    renderWithProviders(<DashboardPage />);

    expect(screen.getByText('Recent Businesses')).toBeDefined();
    expect(screen.getByText('Recent Expired Cafe')).toBeDefined();
    expect(screen.getByText('Recent Active Trial Salon')).toBeDefined();
    expect(screen.getByText('Recent Active Store')).toBeDefined();
    expect(screen.getByText('Recent Suspended Clinic')).toBeDefined();

    // Verify status badges are rendered correctly
    expect(screen.getByText('Trial Expired')).toBeDefined();
    expect(screen.getByText('Trial Active')).toBeDefined();
    expect(screen.getAllByText('Active').length).toBeGreaterThan(0);
    expect(screen.getByText('Suspended')).toBeDefined();
  });
});
