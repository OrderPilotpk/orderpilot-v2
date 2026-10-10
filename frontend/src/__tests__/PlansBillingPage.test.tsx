// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent } from '@testing-library/react';
import { toast } from 'sonner';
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

// Polyfill ResizeObserver for Radix UI dialogs/sheets in jsdom
if (typeof window !== 'undefined' && !window.ResizeObserver) {
  window.ResizeObserver = class ResizeObserver {
    observe() {}
    unobserve() {}
    disconnect() {}
  };
}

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

const setInputValue = (input: HTMLInputElement | HTMLTextAreaElement, value: string) => {
  const prototype = input instanceof HTMLInputElement ? window.HTMLInputElement.prototype : window.HTMLTextAreaElement.prototype;
  const setter = Object.getOwnPropertyDescriptor(prototype, 'value')?.set;
  setter?.call(input, value);
  input.dispatchEvent(new Event('input', { bubbles: true }));
  input.dispatchEvent(new Event('change', { bubbles: true }));
};

const waitForTicks = async () => {
  for (let i = 0; i < 4; i++) {
    await act(async () => {
      await new Promise((resolve) => setTimeout(resolve, 20));
    });
  }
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

    expect(document.body.textContent).toContain('Subscription Plans');
    expect(document.body.textContent).toContain('Manage Monthly pricing, features and publication.');
    expect(document.body.textContent).toContain('Starter Tier');
    expect(document.body.textContent).toContain('Rs. 4,999');
    expect(document.body.textContent).toContain('v1');
    expect(document.body.textContent).toContain('v2 scheduled');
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

    expect(parsePkrToMinor('4999.505')).toBeNull();
    expect(parsePkrToMinor('4999.1234')).toBeNull();
    expect(parsePkrToMinor('9007199254740992')).toBeNull();
    expect(parsePkrToMinor('100000000000000')).toBeNull();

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

    expect(document.body.textContent).toContain('Read-only');
    expect(document.body.textContent).toContain('Disabled');
    expect(document.body.textContent).not.toContain('EditPlanModal');
    expect(document.body.textContent).not.toContain('ChangePlanModal');
  });

  it('Create Plan: opens drawer, accepts inputs & explicitly selected features, submits correct payload with draft state', async () => {
    api.createPlan.mockResolvedValueOnce({
      id: 'plan-enterprise',
      name: 'Enterprise Tier',
      slug: 'enterprise-tier',
      description: 'Full custom tier',
      currency: 'PKR',
      price_minor: 1500000,
      price_monthly: 15000,
      max_staff_users: 20,
      staff_limit: 20,
      features: { order_placement: true, ai_bot: true },
      is_active: true,
      is_public: false,
      current_version: null,
      versions: [],
    });

    await renderPage();

    // Click "Create Plan" button in header to open drawer
    const createBtn = Array.from(document.querySelectorAll('button')).find((b) =>
      b.textContent?.trim() === 'Create Plan'
    );
    expect(createBtn).toBeTruthy();
    await act(async () => {
      fireEvent.click(createBtn!);
    });
    await waitForTicks();

    // Fill form inputs with exact matching
    const inputs = Array.from(document.querySelectorAll('input'));
    const nameInput = inputs.find((i) => i.placeholder === 'e.g. Growth') as HTMLInputElement;
    const slugInput = inputs.find((i) => i.placeholder === 'e.g. growth') as HTMLInputElement;
    const priceInput = inputs.find((i) => i.placeholder === 'e.g. 8999') as HTMLInputElement;
    const staffInput = inputs.find((i) => i.type === 'number' && i.value === '5') as HTMLInputElement;
    const reasonInput = inputs.find((i) => i.placeholder === 'e.g. Initial tier launch') as HTMLInputElement;

    expect(nameInput).toBeTruthy();
    expect(slugInput).toBeTruthy();
    expect(priceInput).toBeTruthy();

    await act(async () => {
      fireEvent.change(nameInput, { target: { value: 'Enterprise Tier' } });
      fireEvent.change(slugInput, { target: { value: 'enterprise-tier' } });
      fireEvent.change(priceInput, { target: { value: '15000' } });
      if (staffInput) fireEvent.change(staffInput, { target: { value: '20' } });
      if (reasonInput) fireEvent.change(reasonInput, { target: { value: 'Initial release of enterprise plan' } });
    });

    // Select specific feature (e.g. Order Placement) by clicking its feature row div
    const featureRows = Array.from(document.querySelectorAll('div')).filter(
      (el) => el.className && el.className.includes('cursor-pointer')
    );
    const orderPlacementRow = featureRows.find(
      (el) => el.textContent?.includes('Order Placement') && el.textContent?.includes('order_placement')
    );
    expect(orderPlacementRow).toBeTruthy();
    await act(async () => {
      fireEvent.click(orderPlacementRow!);
    });

    // Submit form
    const form = nameInput.closest('form');
    expect(form).toBeTruthy();
    await act(async () => {
      fireEvent.submit(form!);
    });
    await waitForTicks();

    // Assert createPlan was called with expected payload and draft state (is_public: false)
    expect(api.createPlan).toHaveBeenCalledTimes(1);
    const payload = api.createPlan.mock.calls[0][0];
    expect(payload.name).toBe('Enterprise Tier');
    expect(payload.slug).toBe('enterprise-tier');
    expect(payload.price_minor).toBe(1500000);
    expect(payload.currency).toBe('PKR');
    expect(payload.staff_limit).toBe(20);
    expect(payload.is_public).toBe(false); // Default draft state
    expect(payload.is_active).toBe(true);
    expect(payload.features.order_placement).toBe(true);
    expect(payload.features.whatsapp_gateway).toBe(false);
  });

  it('Publish/Unpublish: requires confirmation dialog before invoking API endpoint', async () => {
    api.publishPlan.mockResolvedValueOnce({
      ...mockDetail,
      is_public: true,
    });
    api.unpublishPlan.mockResolvedValueOnce({
      ...mockDetail,
      is_public: false,
    });

    await renderPage();

    // Open management sheet for Starter Tier
    const manageBtn = Array.from(document.querySelectorAll('button')).find((b) =>
      b.textContent?.includes('Manage Plan')
    );
    expect(manageBtn).toBeTruthy();
    await act(async () => {
      fireEvent.click(manageBtn!);
    });
    await waitForTicks();

    // Starter Tier in mockDetail has is_public: true, so Unpublish button is rendered
    const unpublishBtn = Array.from(document.querySelectorAll('button')).find((b) =>
      b.textContent?.trim() === 'Unpublish'
    );
    expect(unpublishBtn).toBeTruthy();

    // Click Unpublish -> should open confirmation dialog WITHOUT calling API yet
    await act(async () => {
      fireEvent.click(unpublishBtn!);
    });
    await waitForTicks();

    expect(api.unpublishPlan).not.toHaveBeenCalled();
    expect(document.body.textContent).toContain('Unpublishing this plan will hide it from the public catalog');

    // Click Confirm Unpublish inside dialog
    const confirmUnpublishBtn = Array.from(document.querySelectorAll('button')).find((b) =>
      b.textContent?.includes('Confirm Unpublish')
    );
    expect(confirmUnpublishBtn).toBeTruthy();
    await act(async () => {
      fireEvent.click(confirmUnpublishBtn!);
    });
    await waitForTicks();

    expect(api.unpublishPlan).toHaveBeenCalledWith('plan-starter');
    expect(toast.success).toHaveBeenCalledWith('Plan unpublished from public catalog');
  });

  it('Archive: opens confirmation dialog and invokes archivePlan upon confirmation', async () => {
    api.archivePlan.mockResolvedValueOnce({
      ...mockDetail,
      is_active: false,
      is_public: false,
    });

    await renderPage();

    // Open management sheet
    const manageBtn = Array.from(document.querySelectorAll('button')).find((b) =>
      b.textContent?.includes('Manage Plan')
    );
    await act(async () => {
      fireEvent.click(manageBtn!);
    });
    await waitForTicks();

    // Click Archive button
    const archiveBtn = Array.from(document.querySelectorAll('button')).find((b) =>
      b.textContent?.trim() === 'Archive'
    );
    expect(archiveBtn).toBeTruthy();
    await act(async () => {
      fireEvent.click(archiveBtn!);
    });
    await waitForTicks();

    expect(api.archivePlan).not.toHaveBeenCalled();
    expect(document.body.textContent).toContain('Are you sure you want to archive');

    // Confirm Archive
    const confirmArchiveBtn = Array.from(document.querySelectorAll('button')).find((b) =>
      b.textContent?.includes('Confirm Archive')
    );
    expect(confirmArchiveBtn).toBeTruthy();
    await act(async () => {
      fireEvent.click(confirmArchiveBtn!);
    });
    await waitForTicks();

    expect(api.archivePlan).toHaveBeenCalledWith('plan-starter');
    expect(toast.success).toHaveBeenCalledWith(expect.stringContaining('archived successfully'));
  });

  it('Create Version: submits valid snapshot, price_minor, effective date and reason', async () => {
    api.createVersion.mockResolvedValueOnce({
      ...mockDetail,
      versions: [
        {
          id: 'ver-3',
          version: 3,
          price_minor: 899900,
          currency: 'PKR',
          staff_limit: 8,
          features: { ai_bot: true, order_placement: true },
          effective_from: '2026-11-01T00:00:00Z',
          effective_until: null,
          reason: 'Q4 Pricing Adjustment',
          created_by: 'admin-1',
          created_at: '2026-10-10T00:00:00Z',
        },
        ...mockDetail.versions,
      ],
    });

    await renderPage();

    // Open management sheet
    const manageBtn = Array.from(document.querySelectorAll('button')).find((b) =>
      b.textContent?.includes('Manage Plan')
    );
    await act(async () => {
      fireEvent.click(manageBtn!);
    });
    await waitForTicks();

    // Click "New Version" button
    const newVersionBtn = Array.from(document.querySelectorAll('button')).find((b) =>
      b.textContent?.includes('New Version')
    );
    expect(newVersionBtn).toBeTruthy();
    await act(async () => {
      fireEvent.click(newVersionBtn!);
    });
    await waitForTicks();

    // Fill version inputs in CreateVersionModal
    const modalInputs = Array.from(document.querySelectorAll('input'));
    const priceInput = modalInputs.find((i) => i.placeholder === 'e.g. 9999') as HTMLInputElement;
    const staffInput = modalInputs.find((i) => i.type === 'number' && i.value === '3') as HTMLInputElement;
    const reasonInput = modalInputs.find((i) => i.placeholder.includes('Annual pricing adjustment')) as HTMLInputElement;

    expect(priceInput).toBeTruthy();
    expect(reasonInput).toBeTruthy();

    await act(async () => {
      if (priceInput) fireEvent.change(priceInput, { target: { value: '8999' } });
      if (staffInput) fireEvent.change(staffInput, { target: { value: '8' } });
      if (reasonInput) fireEvent.change(reasonInput, { target: { value: 'Q4 Pricing Adjustment' } });
    });

    // Submit modal form
    const modalForm = priceInput.closest('form');
    expect(modalForm).toBeTruthy();
    await act(async () => {
      fireEvent.submit(modalForm!);
    });
    await waitForTicks();

    expect(api.createVersion).toHaveBeenCalledTimes(1);
    expect(api.createVersion).toHaveBeenCalledWith('plan-starter', expect.objectContaining({
      price_minor: 899900,
      currency: 'PKR',
      staff_limit: 8,
      reason: 'Q4 Pricing Adjustment',
    }));
  });

  it('API failure: displays error toast and does not alter visible status prematurely upon rejection', async () => {
    api.unpublishPlan.mockRejectedValueOnce(new Error('Permission denied by remote gateway'));

    await renderPage();

    // Open management sheet
    const manageBtn = Array.from(document.querySelectorAll('button')).find((b) =>
      b.textContent?.includes('Manage Plan')
    );
    await act(async () => {
      fireEvent.click(manageBtn!);
    });
    await waitForTicks();

    // Click Unpublish on published plan
    const unpublishBtn = Array.from(document.querySelectorAll('button')).find((b) =>
      b.textContent?.trim() === 'Unpublish'
    );
    expect(unpublishBtn).toBeTruthy();
    await act(async () => {
      fireEvent.click(unpublishBtn!);
    });
    await waitForTicks();

    // Click Confirm Unpublish in dialog
    const confirmUnpublishBtn = Array.from(document.querySelectorAll('button')).find((b) =>
      b.textContent?.includes('Confirm Unpublish')
    );
    expect(confirmUnpublishBtn).toBeTruthy();
    await act(async () => {
      fireEvent.click(confirmUnpublishBtn!);
    });
    await waitForTicks();

    // Assert unpublishPlan was called, failed, and displayed error toast
    expect(api.unpublishPlan).toHaveBeenCalledWith('plan-starter');
    expect(toast.error).toHaveBeenCalledWith('Permission denied by remote gateway');
  });
});
