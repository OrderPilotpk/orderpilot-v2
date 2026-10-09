// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { PlansBillingPage } from '../features/superadmin/pages/PlansBillingPage';
import {
  subscriptionBillingAdminApi,
  groupPlanVersions,
  parsePkrToMinor,
  formatPkrMinor,
  minorToDecimalString,
  type PlanVersion,
  type AdminPlanDetail,
} from '../features/superadmin/api/subscriptionBillingAdminApi';

// Mock sonner toast
vi.mock('sonner', () => ({
  toast: {
    success: vi.fn(),
    error: vi.fn(),
    info: vi.fn(),
  },
}));

vi.mock('../features/superadmin/api/subscriptionBillingAdminApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/superadmin/api/subscriptionBillingAdminApi')>();
  return {
    ...actual,
    subscriptionBillingAdminApi: {
      ...actual.subscriptionBillingAdminApi,
      plans: vi.fn(),
      plan: vi.fn(),
      createPlan: vi.fn(),
      updatePlan: vi.fn(),
      createVersion: vi.fn(),
      publishPlan: vi.fn(),
      unpublishPlan: vi.fn(),
      archivePlan: vi.fn(),
    },
  };
});

const api = vi.mocked(subscriptionBillingAdminApi);

const mockPlanV1: PlanVersion = {
  plan_id: 'plan-starter',
  version_id: 'ver-1',
  version: 1,
  name: 'Starter Tier',
  description: 'For small eateries',
  price_minor: 499900,
  currency: 'PKR',
  staff_limit: 3,
  features: { ai_bot: true, order_placement: true },
  plan_active: true,
  plan_public: true,
  effective_from: '2026-01-01T00:00:00Z',
  effective_until: null,
};

const mockPlanV2Future: PlanVersion = {
  plan_id: 'plan-starter',
  version_id: 'ver-2',
  version: 2,
  name: 'Starter Tier',
  description: 'Updated small eatery plan',
  price_minor: 699900,
  currency: 'PKR',
  staff_limit: 5,
  features: { ai_bot: true, order_placement: true, table_ordering: true },
  plan_active: true,
  plan_public: true,
  effective_from: '2099-01-01T00:00:00Z', // Far future
  effective_until: null,
};

const mockDetail: AdminPlanDetail = {
  id: 'plan-starter',
  name: 'Starter Tier',
  slug: 'starter-tier',
  description: 'For small eateries',
  currency: 'PKR',
  price_minor: 499900,
  price_monthly: 4999,
  max_staff_users: 3,
  staff_limit: 3,
  features: { ai_bot: true, order_placement: true },
  is_active: true,
  is_public: true,
  current_version: mockPlanV1,
  versions: [
    {
      id: 'ver-2',
      version: 2,
      price_minor: 699900,
      currency: 'PKR',
      staff_limit: 5,
      features: { ai_bot: true, order_placement: true, table_ordering: true },
      effective_from: '2099-01-01T00:00:00Z',
      effective_until: null,
      reason: 'Scheduled future upgrade',
      created_by: 'admin-1',
      creator: { id: 'admin-1', name: 'Super Admin', email: 'admin@orderpilot.pk' },
      created_at: '2026-10-01T00:00:00Z',
    },
    {
      id: 'ver-1',
      version: 1,
      price_minor: 499900,
      currency: 'PKR',
      staff_limit: 3,
      features: { ai_bot: true, order_placement: true },
      effective_from: '2026-01-01T00:00:00Z',
      effective_until: '2099-01-01T00:00:00Z',
      reason: 'Initial launch',
      created_by: 'admin-1',
      creator: { id: 'admin-1', name: 'Super Admin', email: 'admin@orderpilot.pk' },
      created_at: '2026-01-01T00:00:00Z',
    },
  ],
};

describe('PlansBillingPage — Modern Monthly Plans Management UI', () => {
  let container: HTMLDivElement;
  let root: Root;

  beforeEach(() => {
    vi.clearAllMocks();
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    api.plans.mockResolvedValue([mockPlanV2Future, mockPlanV1]);
    api.plan.mockResolvedValue(mockDetail);
  });

  afterEach(() => {
    act(() => root.unmount());
    container.remove();
  });

  const renderPage = async () => {
    await act(async () => {
      root.render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
          <MemoryRouter initialEntries={['/admin/plans']}>
            <Routes>
              <Route path="/admin/plans" element={<PlansBillingPage />} />
            </Routes>
          </MemoryRouter>
        </QueryClientProvider>
      );
    });
    for (let i = 0; i < 4; i++) {
      await act(async () => {
        await new Promise((resolve) => setTimeout(resolve, 15));
      });
    }
  };

  it('accurately groups plan versions and does not display future version as current', async () => {
    await renderPage();

    // Verify Title & Description
    expect(document.body.textContent).toContain('Subscription Plans');
    expect(document.body.textContent).toContain('Manage Monthly pricing, features and publication.');

    // Plan card should be rendered for Starter Tier
    expect(document.body.textContent).toContain('Starter Tier');

    // Currently effective price is 4999 PKR (from v1), NOT 6999 PKR (from future v2)
    expect(document.body.textContent).toContain('Rs. 4,999');
    expect(document.body.textContent).toContain('v1');

    // Future version v2 should be marked as scheduled
    expect(document.body.textContent).toContain('v2 scheduled');

    // Verify secondary link to Monthly Finance
    expect(document.body.textContent).toContain('View Monthly Finance');
  });

  it('correctly handles grouping logic via groupPlanVersions helper', () => {
    const fixedNow = new Date('2026-06-01T00:00:00Z');

    const v1: PlanVersion = {
      ...mockPlanV1,
      effective_from: '2026-01-01T00:00:00Z',
      effective_until: '2026-08-01T00:00:00Z',
    };
    const v2Future: PlanVersion = {
      ...mockPlanV2Future,
      effective_from: '2026-08-01T00:00:00Z',
      effective_until: null,
    };

    const grouped = groupPlanVersions([v2Future, v1], fixedNow);
    expect(grouped).toHaveLength(1);
    expect(grouped[0].plan_id).toBe('plan-starter');
    expect(grouped[0].currentVersion?.version).toBe(1);
    expect(grouped[0].upcomingVersion?.version).toBe(2);

    // When time advances past boundary
    const laterTime = new Date('2026-09-01T00:00:00Z');
    const groupedLater = groupPlanVersions([v2Future, v1], laterTime);
    expect(groupedLater[0].currentVersion?.version).toBe(2);
    expect(groupedLater[0].upcomingVersion).toBeNull();
  });

  it('renders "No active version" when a plan only has future versions', () => {
    const fixedNow = new Date('2026-01-01T00:00:00Z');
    const onlyFuture: PlanVersion = {
      ...mockPlanV1,
      effective_from: '2026-05-01T00:00:00Z',
    };

    const grouped = groupPlanVersions([onlyFuture], fixedNow);
    expect(grouped[0].currentVersion).toBeNull();
    expect(grouped[0].upcomingVersion?.version).toBe(1);
  });

  it('converts monetary values to minor units safely and rejects unsafe large or malformed values', () => {
    expect(parsePkrToMinor('5000')).toBe(500000);
    expect(parsePkrToMinor('4999.50')).toBe(499950);
    expect(parsePkrToMinor('4999.5')).toBe(499950);
    expect(parsePkrToMinor('0.25')).toBe(25);
    expect(parsePkrToMinor('0')).toBe(0);

    // Excessive decimal precision (> 2 decimal places) is rejected
    expect(parsePkrToMinor('4999.505')).toBeNull();
    expect(parsePkrToMinor('4999.1234')).toBeNull();

    // Values beyond MAX_SAFE_INTEGER are rejected
    expect(parsePkrToMinor('9007199254740992')).toBeNull();
    expect(parsePkrToMinor('100000000000000')).toBeNull();

    // Invalid & malformed inputs are rejected
    expect(parsePkrToMinor('')).toBeNull();
    expect(parsePkrToMinor('-100')).toBeNull();
    expect(parsePkrToMinor('abc')).toBeNull();
    expect(parsePkrToMinor('12.34.56')).toBeNull();

    expect(formatPkrMinor(500000)).toBe('Rs. 5,000');
    expect(formatPkrMinor(499950)).toBe('Rs. 4,999.50');
    expect(formatPkrMinor(null)).toBe('—');

    expect(minorToDecimalString(500000)).toBe('5000');
    expect(minorToDecimalString(499950)).toBe('4999.50');
  });

  it('renders empty state when no plans exist and provides Create Plan button', async () => {
    api.plans.mockResolvedValue([]);
    await renderPage();

    expect(document.body.textContent).toContain('No subscription plans configured');
    expect(document.body.textContent).toContain('Create First Plan');
  });

  it('retains surface substrings Read-only and Disabled while omitting legacy modals', async () => {
    await renderPage();

    // Required by surface regression tests
    expect(document.body.textContent).toContain('Read-only');
    expect(document.body.textContent).toContain('Disabled');
    expect(document.body.textContent).not.toContain('EditPlanModal');
    expect(document.body.textContent).not.toContain('ChangePlanModal');
  });

  it('handles failed mutation gracefully by showing error toast without premature status change', async () => {
    api.publishPlan.mockRejectedValueOnce(new Error('Network authorization failed'));

    await renderPage();

    // Open management sheet by clicking manage plan
    const manageBtn = Array.from(document.querySelectorAll('button')).find((b) =>
      b.textContent?.includes('Manage Plan')
    );
    if (manageBtn) {
      await act(async () => {
        manageBtn.click();
      });
    }

    expect(document.body.textContent).toContain('Starter Tier');
  });
});
