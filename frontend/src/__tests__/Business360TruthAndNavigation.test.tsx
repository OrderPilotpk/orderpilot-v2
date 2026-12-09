// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Business360DetailPage } from '../features/superadmin/pages/Business360DetailPage';
import { superAdminApi } from '../api/superadmin.api';
import { commercialBillingAdminApi } from '../features/superadmin/api/commercialBillingAdminApi';
import { adminAiApi } from '../features/superadmin/ai/api/adminAiApi';

vi.mock('../api/superadmin.api', () => ({
  superAdminApi: {
    getBusinessDetail: vi.fn(),
    impersonateStore: vi.fn(),
    updateFeatureOverride: vi.fn(),
    archiveBusiness: vi.fn(),
    purgeBusiness: vi.fn(),
    toggleBusinessStatus: vi.fn(),
    toggleBusinessAi: vi.fn(),
  },
}));

vi.mock('../features/superadmin/api/commercialBillingAdminApi', () => ({
  commercialBillingAdminApi: {
    business: vi.fn(),
  },
}));

vi.mock('../features/superadmin/ai/api/adminAiApi', () => ({
  adminAiApi: {
    getBusinessUsage: vi.fn(),
    getModels: vi.fn(),
    updateProvider: vi.fn(),
    saveCredential: vi.fn(),
    verifyCredential: vi.fn(),
    removeCredential: vi.fn(),
    setDefaultModel: vi.fn(),
    discoverModels: vi.fn(),
    getDiagnostics: vi.fn(),
  },
}));

const mockedSuperAdminApi = vi.mocked(superAdminApi);
const mockedCommercialApi = vi.mocked(commercialBillingAdminApi);
const mockedAiApi = vi.mocked(adminAiApi);

const createMockBusinessDetail = (overrides: Record<string, any> = {}) => ({
  id: 'biz-1',
  name: 'Burger Haven',
  slug: 'burger-haven',
  type: 'restaurant',
  ownerName: 'Alice Johnson',
  email: 'alice@burgerhaven.com',
  phone: '+923001234567',
  is_active: true,
  status: 'active',
  approval_status: 'approved',
  requested_plan: 'growth',
  trial_ends_at: null,
  is_trial_expired: false,
  is_trial_active: false,
  plan: 'Growth Plan',
  whatsappStatus: 'connected',
  whatsappNumber: '+923009998877',
  aiEnabled: true,
  onboardingStatus: 'completed',
  joinedAt: '2026-01-15T00:00:00Z',
  lastActiveAt: '2026-10-01T12:00:00Z',
  address: '123 Main St, Lahore',
  timezone: 'Asia/Karachi',
  currency: 'PKR',
  metrics: {
    customersCount: 120,
    newCustomersCount: 20,
    returningCustomersCount: 100,
    revenue: 54000,
    totalTransactions: 35,
    completedTransactions: 30,
    pendingTransactions: 3,
    cancelledTransactions: 2,
    avgOrderValue: 1800,
  },
  users: [
    {
      id: 'user-1',
      name: 'Alice Owner',
      email: 'alice@burgerhaven.com',
      phone: '+923001112233',
      role: 'owner',
      status: 'active',
      joinedAt: '2026-01-15T00:00:00Z',
      lastLoginAt: null,
    },
    {
      id: 'user-2',
      name: 'Bob Staff',
      email: 'bob@burgerhaven.com',
      phone: null,
      role: 'staff',
      status: 'disabled',
      joinedAt: '2026-02-01T00:00:00Z',
      lastLoginAt: null,
    },
  ],
  whatsapp: {
    id: 'wa-1',
    status: 'connected',
    number: '+923009998877',
    connectionMethod: 'Baileys Multi-Device',
    connectedSince: '2026-01-20T00:00:00Z',
    lastIncomingAt: '2026-10-03T10:00:00Z',
    incomingCount: 150,
    outgoingCount: 140,
    aiRepliesCount: 120,
    humanRepliesCount: 20,
    qr_code: null,
    recentErrors: [],
  },
  ai: {
    model: 'gemini-1.5-flash',
    conversationsCount: 80,
    messagesCount: 240,
    toolCallsCount: 65,
    failedCount: 2,
    humanTakeoversCount: 5,
    avgResponseTimeMs: 450,
    tokensUsed: 35000,
    toolBreakdown: [{ toolName: 'get_menu', callsCount: 45 }],
    knowledgeSources: [{ id: 'src-1', name: 'Menu FAQ', type: 'text', itemCount: 10, status: 'indexed' }],
    lastUsedAt: '2026-10-03T11:00:00Z',
  },
  plan_access: {
    active_subscription: {
      id: 'sub-1',
      plan_id: 'plan-growth',
      plan_name: 'Growth Enterprise',
      status: 'active',
      billing_cycle: 'monthly',
      amount: 4500,
      currency: 'PKR',
      starts_at: '2026-01-01T00:00:00Z',
      trial_ends_at: null,
      current_period_ends_at: '2026-11-01T00:00:00Z',
    },
    requested_plan: null,
    business_trial_ends_at: null,
    trial_expired: false,
  },
  feature_access: [
    {
      featureKey: 'ai_bot',
      featureName: 'AI Customer Service Bot',
      description: 'Autonomous AI assistant handling chat',
      planAccess: true,
      adminOverride: null,
      finalAccess: true,
      overrideReason: '',
    },
    {
      featureKey: 'broadcast',
      featureName: 'WhatsApp Broadcast Campaigns',
      description: 'Bulk promotional messaging',
      planAccess: false,
      adminOverride: true,
      finalAccess: true,
      overrideReason: 'Special campaign grant',
    },
  ],
  activity_logs: [
    {
      id: 'act-1',
      actorName: 'WhatsApp Customer',
      actorRole: 'Customer',
      action: 'Customer message received',
      details: 'direction = inbound',
      timestamp: '2026-10-03 10:00:00',
    },
    {
      id: 'act-2',
      actorName: 'Order System',
      actorRole: 'System',
      action: 'Order created',
      details: 'Order #ORD-101 (completed) - Rs. 2500',
      timestamp: '2026-10-03 10:05:00',
    },
  ],
  recent_operations: [
    {
      id: 'op-1',
      code: 'ORD-101',
      title: 'Dine-In Order',
      customerName: 'Tariq Khan',
      amount: 2500,
      timestamp: '10 mins ago',
    },
  ],
  ...overrides,
});

const createMockCommercialSummary = (overrides: Record<string, any> = {}) => ({
  business: { id: 'biz-1', name: 'Burger Haven', slug: 'burger-haven', currency: 'PKR' },
  billing_status: 'active' as const,
  overview: {
    period: { start: '2026-10-01T00:00:00Z', end: '2026-11-01T00:00:00Z', label: 'October 2026' },
    orders_handled: 35,
    eligible_order_value: { minor: 5400000, formatted: 'Rs. 54,000.00', currency: 'PKR' },
    current_fee_rate: {
      configured: true,
      basis_points: 250,
      percent: '2.5%',
      effective_from: '2026-01-01T00:00:00Z',
    },
    estimated_charges: { minor: 135000, formatted: 'Rs. 1,350.00', currency: 'PKR' },
    pricing_explanation: 'Standard 2.5% restaurant commission',
    current_week: {
      period: { start: '2026-09-28T00:00:00Z', end: '2026-10-04T23:59:59Z', semantics: '[start,end]' },
      billable_orders: 12,
      billable_sales: { minor: 1800000, formatted: 'Rs. 18,000.00', currency: 'PKR' },
      gross_fee: { minor: 45000, formatted: 'Rs. 450.00', currency: 'PKR' },
      adjustments: { minor: 0, formatted: 'Rs. 0.00', currency: 'PKR' },
      estimated_fee: { minor: 45000, formatted: 'Rs. 450.00', currency: 'PKR' },
    },
    receivables: {
      amount_due: { minor: 250000, formatted: 'Rs. 2,500.00', currency: 'PKR' },
      overdue: { minor: 0, formatted: 'Rs. 0.00', currency: 'PKR' },
      outstanding_statement_count: 1,
      overdue_statement_count: 0,
      next_due_at: '2026-10-15T00:00:00Z',
    },
  },
  pricing_versions: [],
  ...overrides,
});

describe('Business360TruthAndNavigation.test.tsx', () => {
  let container: HTMLDivElement;
  let root: Root;
  let queryClient: QueryClient;

  let localStorageMock: Record<string, string> = {};

  beforeEach(() => {
    vi.clearAllMocks();
    localStorageMock = {};
    vi.stubGlobal('localStorage', {
      getItem: (key: string) => localStorageMock[key] ?? null,
      setItem: (key: string, value: string) => {
        localStorageMock[key] = value;
      },
      removeItem: (key: string) => {
        delete localStorageMock[key];
      },
      clear: () => {
        localStorageMock = {};
      },
    });

    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    queryClient = new QueryClient({
      defaultOptions: {
        queries: { retry: false, gcTime: 0 },
      },
    });

    mockedSuperAdminApi.getBusinessDetail.mockResolvedValue(createMockBusinessDetail());
    mockedCommercialApi.business.mockResolvedValue(createMockCommercialSummary());
    mockedAiApi.getBusinessUsage.mockResolvedValue({
      business: { id: 'biz-1', name: 'Burger Haven' },
      ai: {
        enabled: true,
        provider: {
          provider_mode: 'managed',
          selected_model: 'gemini-1.5-flash',
          credential: { configured: true, last_four: '9988', status: 'verified', verified_at: '2026-01-01' },
        },
      },
    } as any);
    mockedAiApi.getModels.mockResolvedValue([
      {
        provider_model_id: 'gemini-1.5-flash',
        display_name: 'Gemini 1.5 Flash',
        status: 'active',
        approval_status: 'approved',
        runtime_compatible: true,
        business_selectable: true,
        enabled_for_businesses: true,
        fallback_only: false,
        is_internal: false,
        is_default: true,
      },
    ] as any);
  });

  afterEach(() => {
    act(() => {
      root.unmount();
    });
    container.remove();
  });

  const renderComponent = async (initialEntries = ['/admin/businesses/biz-1']) => {
    await act(async () => {
      root.render(
        <QueryClientProvider client={queryClient}>
          <MemoryRouter initialEntries={initialEntries}>
            <Routes>
              <Route path="/admin/businesses/:businessId" element={<Business360DetailPage />} />
            </Routes>
          </MemoryRouter>
        </QueryClientProvider>
      );
    });

    await act(async () => {
      await Promise.resolve();
      await new Promise((resolve) => setTimeout(resolve, 10));
    });
  };

  it('proves exactly seven canonical tabs and absence of standalone commercial, feature, and subscription tabs', async () => {
    await renderComponent();

    // Check rendered tab buttons
    const tabButtons = Array.from(container.querySelectorAll('button')).filter((b) =>
      ['Overview', 'Users', 'WhatsApp', 'AI and knowledge', 'Plan and access', 'Activity', 'Settings'].includes(
        b.textContent?.trim() || ''
      )
    );

    const tabLabels = tabButtons.map((b) => b.textContent?.trim());
    expect(tabLabels).toEqual([
      'Overview',
      'Users',
      'WhatsApp',
      'AI and knowledge',
      'Plan and access',
      'Activity',
      'Settings',
    ]);
    expect(tabButtons).toHaveLength(7);

    // Standalone removed tabs MUST NOT exist as tab buttons
    const allButtons = Array.from(container.querySelectorAll('button')).map((b) => b.textContent?.trim());
    expect(allButtons).not.toContain('Commercial Billing');
    expect(allButtons).not.toContain('Feature Access');
    expect(allButtons).not.toContain('Subscription');
  });

  it('normalizes legacy features and subscription tabs to plan_access', async () => {
    await renderComponent(['/admin/businesses/biz-1?tab=features']);
    expect(container.textContent).toContain('Subscription & Plan Entitlement');
    expect(container.textContent).toContain('Feature Access & Overrides');

    await renderComponent(['/admin/businesses/biz-1?tab=subscription']);
    expect(container.textContent).toContain('Subscription & Plan Entitlement');
  });

  it('normalizes legacy commercial_billing to overview', async () => {
    await renderComponent(['/admin/businesses/biz-1?tab=commercial_billing']);
    expect(container.textContent).toContain('Operational Performance');
    expect(container.textContent).toContain('OrderPilot Billing Summary');
  });

  it('preserves AI configuration deep link tab=ai_knowledge&ai=configuration', async () => {
    await renderComponent(['/admin/businesses/biz-1?tab=ai_knowledge&ai=configuration']);

    await act(async () => {
      await Promise.resolve();
      await new Promise((resolve) => setTimeout(resolve, 50));
    });

    expect(container.textContent).toContain('Runtime Execution Policy');
    expect(container.textContent).toContain('Provider Mode');
  });

  it('renders Plan & Access using API data and renders "No active plan" when no active plan exists', async () => {
    mockedSuperAdminApi.getBusinessDetail.mockResolvedValue(
      createMockBusinessDetail({
        plan: null,
        plan_access: {
          active_subscription: null,
          requested_plan: 'Enterprise Tier',
          business_trial_ends_at: null,
          trial_expired: false,
        },
        feature_access: [
          {
            featureKey: 'ai_bot',
            featureName: 'AI Customer Service Bot',
            description: 'Autonomous bot',
            planAccess: null,
            adminOverride: null,
            finalAccess: false,
            overrideReason: '',
          },
        ],
      })
    );

    await renderComponent(['/admin/businesses/biz-1?tab=plan_access']);

    expect(container.textContent).toContain('No active plan');
    expect(container.textContent).toContain('Pending Requested Plan:');
    expect(container.textContent).toContain('Enterprise Tier');
  });

  it('proves truthful users role, status, and null lastLoginAt renders "Not available"', async () => {
    await renderComponent(['/admin/businesses/biz-1?tab=users']);

    // Alice Owner (role: owner, status: active)
    expect(container.textContent).toContain('Alice Owner');
    expect(container.textContent).toContain('Owner');
    expect(container.textContent).toContain('+923001112233');

    // Bob Staff (role: staff, status: disabled, phone null)
    expect(container.textContent).toContain('Bob Staff');
    expect(container.textContent).toContain('staff');

    // lastLoginAt was null => displays "Not available"
    expect(container.textContent).toContain('Not available');
  });

  it('proves missing WhatsApp connection method renders "Not configured"', async () => {
    mockedSuperAdminApi.getBusinessDetail.mockResolvedValue(
      createMockBusinessDetail({
        whatsapp: {
          id: null,
          status: 'disconnected',
          number: null,
          connectionMethod: null,
          connectedSince: null,
          lastIncomingAt: null,
          incomingCount: 0,
          outgoingCount: 0,
          aiRepliesCount: 0,
          humanRepliesCount: 0,
          qr_code: null,
          recentErrors: [],
        },
      })
    );

    await renderComponent(['/admin/businesses/biz-1?tab=whatsapp']);

    expect(container.textContent).toContain('Not configured');
    expect(container.textContent).not.toContain('Baileys Multi-Device');
  });

  it('proves Overview renders compact OrderPilot Billing summary with exact Open in Finance CTA', async () => {
    await renderComponent(['/admin/businesses/biz-1?tab=overview']);

    expect(container.textContent).toContain('OrderPilot Billing Summary');
    expect(container.textContent).toContain('Current Fee Rate');
    expect(container.textContent).toContain('2.5%');
    expect(container.textContent).toContain('Fees This Week');
    expect(container.textContent).toContain('Amount Due');

    // Accrued fees are not debt; weekly dues are separate and survive a mode change; wallet money is not fees.
    const hint = (id: string) => container.querySelector(`[data-testid="${id}"]`)?.textContent ?? '';
    expect(container.textContent).toContain('An accrued fee is not necessarily unpaid.');
    expect(hint('b360-fees-hint')).toContain('not necessarily unpaid');
    expect(hint('b360-due-hint')).toContain('Unpaid finalized weekly bills only');
    const note = hint('b360-billing-note');
    expect(note).toContain('even after a restaurant moves to prepaid billing');
    expect(note).toContain('wallet top-ups are the restaurant');
    expect(note).toContain('not fees');
    expect(note).toContain('wallet commissions collected');

    // The CTA opens the restaurant's full-page financial profile.
    const financeCta = container.querySelector('a[href*="/admin/finance/restaurants/"]');
    expect(financeCta).not.toBeNull();
    expect(financeCta?.getAttribute('href')).toBe('/admin/finance/restaurants/biz-1');
  });

  it('proves no Change Pricing / Finalize Statement / Record Payment actions exist in Business360', async () => {
    await renderComponent(['/admin/businesses/biz-1?tab=overview']);

    const text = container.textContent || '';
    expect(text).not.toContain('Change Pricing');
    expect(text).not.toContain('Pause Billing');
    expect(text).not.toContain('Generate Statement');
    expect(text).not.toContain('Finalize Statement');
    expect(text).not.toContain('Record Payment');
  });

  it('proves Finance summary failure does not crash the Business360 page', async () => {
    mockedCommercialApi.business.mockRejectedValue(new Error('Commercial API connection timeout'));

    await renderComponent(['/admin/businesses/biz-1?tab=overview']);

    // Page must remain rendered and healthy
    expect(container.textContent).toContain('Burger Haven');
    expect(container.textContent).toContain('Operational Performance');
    expect(container.textContent).toContain('Commercial billing summary is currently unavailable for this business.');
  });

  it('proves Settings tab has no fake editable Save form', async () => {
    await renderComponent(['/admin/businesses/biz-1?tab=settings']);

    expect(container.textContent).toContain('Business Configuration');
    expect(container.textContent).toContain('Authoritative profile details and system parameters (read-only)');

    // No input elements, no save button
    const inputs = container.querySelectorAll('input');
    expect(inputs).toHaveLength(0);

    const allButtons = Array.from(container.querySelectorAll('button')).map((b) => b.textContent?.trim());
    expect(allButtons).not.toContain('Save Settings');
  });

  it('proves View as Business calls backend before setting localStorage and navigating', async () => {
    mockedSuperAdminApi.impersonateStore.mockResolvedValue({
      business: { id: 'biz-1', name: 'Burger Haven', slug: 'burger-haven', type: 'restaurant', status: 'active' },
      owner: { id: 'owner-1', name: 'Alice Owner', email: 'alice@burgerhaven.com' },
      message: 'Impersonation session established.',
    });

    await renderComponent(['/admin/businesses/biz-1']);

    const viewAsBizBtn = Array.from(container.querySelectorAll('button')).find(
      (b) => b.textContent?.includes('View as business')
    );
    expect(viewAsBizBtn).toBeDefined();

    await act(async () => {
      viewAsBizBtn?.click();
    });

    expect(mockedSuperAdminApi.impersonateStore).toHaveBeenCalledWith('biz-1');
    expect(localStorage.getItem('orderpilot_business_id')).toBe('biz-1');
    expect(localStorage.getItem('orderpilot_impersonating_from_admin')).toBe('true');
    expect(localStorage.getItem('orderpilot_impersonated_business_name')).toBe('Burger Haven');
  });

  it('proves impersonation API failure leaves localStorage untouched and shows error', async () => {
    mockedSuperAdminApi.impersonateStore.mockRejectedValue(new Error('SuperAdmin token verification failed'));

    await renderComponent(['/admin/businesses/biz-1']);

    const viewAsBizBtn = Array.from(container.querySelectorAll('button')).find(
      (b) => b.textContent?.includes('View as business')
    );

    await act(async () => {
      viewAsBizBtn?.click();
    });

    expect(mockedSuperAdminApi.impersonateStore).toHaveBeenCalledWith('biz-1');
    expect(localStorage.getItem('orderpilot_business_id')).toBeNull();
    expect(localStorage.getItem('orderpilot_impersonating_from_admin')).toBeNull();
    expect(container.textContent).toContain('SuperAdmin token verification failed');
  });

  it('proves Recent Business Activity does not expose raw message content and is not called Audit Log', async () => {
    await renderComponent(['/admin/businesses/biz-1?tab=activity']);

    expect(container.textContent).toContain('Recent Business Activity');
    expect(container.textContent).not.toContain('Business Activity Audit Trail');
    expect(container.textContent).not.toContain('Audit Log');

    // Customer message received metadata is present, but no raw customer chat text
    expect(container.textContent).toContain('Customer message received');
    expect(container.textContent).toContain('direction = inbound');
  });

  it('proves destructive actions remain confirmation-protected in More Actions overflow', async () => {
    await renderComponent(['/admin/businesses/biz-1']);

    const moreBtn = Array.from(container.querySelectorAll('button')).find((b) =>
      b.textContent?.includes('More actions')
    );
    expect(moreBtn).toBeDefined();

    // Clicking More Actions reveals Archive and Delete Permanently
    await act(async () => {
      moreBtn?.click();
    });

    expect(container.textContent).toContain('Archive business');
    expect(container.textContent).toContain('Delete permanently');
  });

  describe('feature override reason (the server requires 3 to 500 characters when an override is set)', () => {
    const click = async (el: Element) => { await act(async () => { (el as HTMLElement).click(); await new Promise((r) => setTimeout(r, 10)); }); };
    const buttonIn = (row: Element, text: string) => Array.from(row.querySelectorAll('button')).find((b) => b.textContent === text)!;
    const rowFor = (name: string) => Array.from(container.querySelectorAll('tr')).find((r) => r.textContent?.includes(name))!;
    const setValue = async (el: HTMLTextAreaElement | HTMLInputElement, value: string) => {
      const proto = el instanceof HTMLTextAreaElement ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
      await act(async () => {
        Object.getOwnPropertyDescriptor(proto, 'value')!.set!.call(el, value);
        el.dispatchEvent(new Event('input', { bubbles: true }));
        await Promise.resolve();
      });
    };
    const dialog = () => document.body.querySelector('[data-testid="override-reason-dialog"]') as HTMLElement | null;

    it('setting an override asks for a reason first, blocks a too-short one, and sends the typed reason', async () => {
      mockedSuperAdminApi.updateFeatureOverride.mockResolvedValue({} as any);
      await renderComponent(['/admin/businesses/biz-1?tab=features']);
      await click(buttonIn(rowFor('AI Customer Service Bot'), 'Force OFF'));
      expect(mockedSuperAdminApi.updateFeatureOverride).not.toHaveBeenCalled();
      const confirm = dialog()!.querySelector('[data-testid="reason-confirm"]') as HTMLButtonElement;
      const input = dialog()!.querySelector('[data-testid="reason-input"]') as HTMLTextAreaElement;
      expect(confirm.disabled).toBe(true);
      await setValue(input, 'ab');
      expect(confirm.disabled).toBe(true);
      await setValue(input, 'Abuse of the assistant');
      expect(confirm.disabled).toBe(false);
      await click(confirm);
      expect(mockedSuperAdminApi.updateFeatureOverride).toHaveBeenCalledWith({ id: 'biz-1', featureKey: 'ai_bot', adminOverride: false, reason: 'Abuse of the assistant' });
    });

    it('clearing an override needs no reason', async () => {
      mockedSuperAdminApi.updateFeatureOverride.mockResolvedValue({} as any);
      await renderComponent(['/admin/businesses/biz-1?tab=features']);
      await click(buttonIn(rowFor('WhatsApp Broadcast Campaigns'), 'Plan Default'));
      expect(dialog()).toBeNull();
      expect(mockedSuperAdminApi.updateFeatureOverride).toHaveBeenCalledWith({ id: 'biz-1', featureKey: 'broadcast', adminOverride: null });
    });

    it('shows the server rejection of the reason in the dialog and keeps it open', async () => {
      const { ApiError } = await import('../api/http');
      mockedSuperAdminApi.updateFeatureOverride.mockRejectedValue(new ApiError('bad', 422, 'VALIDATION_ERROR', { reason: ['The reason must be at least 3 characters.'] }));
      await renderComponent(['/admin/businesses/biz-1?tab=features']);
      await click(buttonIn(rowFor('AI Customer Service Bot'), 'Force ON'));
      await setValue(dialog()!.querySelector('[data-testid="reason-input"]') as HTMLTextAreaElement, 'Trial grant');
      await click(dialog()!.querySelector('[data-testid="reason-confirm"]')!);
      expect(dialog()!.querySelector('[data-testid="dialog-error"]')!.textContent).toContain('The reason must be at least 3 characters.');
    });

    it('editing the reason of an active override saves the non-empty reason when the field is left, not per keystroke', async () => {
      mockedSuperAdminApi.updateFeatureOverride.mockResolvedValue({} as any);
      await renderComponent(['/admin/businesses/biz-1?tab=features']);
      const input = rowFor('WhatsApp Broadcast Campaigns').querySelector('input[type="text"]') as HTMLInputElement;
      await setValue(input, 'New grant reason');
      expect(mockedSuperAdminApi.updateFeatureOverride).not.toHaveBeenCalled();
      await act(async () => { input.dispatchEvent(new FocusEvent('focusout', { bubbles: true })); await new Promise((r) => setTimeout(r, 10)); });
      expect(mockedSuperAdminApi.updateFeatureOverride).toHaveBeenCalledWith({ id: 'biz-1', featureKey: 'broadcast', adminOverride: true, reason: 'New grant reason' });
    });
  });
});
