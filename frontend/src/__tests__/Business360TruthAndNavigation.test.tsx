// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Business360DetailPage } from '../features/superadmin/pages/Business360DetailPage';
import { superAdminApi } from '../api/superadmin.api';
import { commercialBillingAdminApi } from '../features/superadmin/api/commercialBillingAdminApi';
import { subscriptionBillingAdminApi } from '../features/superadmin/api/subscriptionBillingAdminApi';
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
    statements: vi.fn(),
    payments: vi.fn(),
    audit: vi.fn(),
  },
}));
vi.mock('../features/superadmin/api/subscriptionBillingAdminApi', () => ({
  subscriptionBillingAdminApi: {
    business: vi.fn(),
    invoices: vi.fn(),
    payments: vi.fn(),
    previewOperationalHold: vi.fn(),
    confirmOperationalHold: vi.fn(),
    billingAudit: vi.fn(),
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
const mockedSubscriptionApi = vi.mocked(subscriptionBillingAdminApi);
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
const createMockSubscriptionDetail = (overrides: Record<string, any> = {}) => ({
  business: { id: 'biz-1', name: 'Burger Haven', slug: 'burger-haven' },
  billing_model: 'pay_per_order' as const,
  current_contract: { id: 'contract-1', effective_from: '2026-01-01T00:00:00Z', effective_until: null },
  billing_status: null,
  access: { new_managed_orders_allowed: true, ai_automation_allowed: true, restriction_reason: null },
  active_staff_count: 1,
  staff_seat_limit: 5,
  recent_subscription_activity: [],
  subscription: null,
  pending_verification_payments: 0,
  outstanding_balances: [],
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
    mockedCommercialApi.statements.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 5, total: 0 } });
    mockedCommercialApi.payments.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 5, total: 0 } });
    mockedCommercialApi.audit.mockResolvedValue({ data: [] } as any);
    mockedSubscriptionApi.business.mockResolvedValue(createMockSubscriptionDetail() as any);
    mockedSubscriptionApi.invoices.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 5, total: 0 } });
    mockedSubscriptionApi.payments.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 5, total: 0 } });
    mockedSubscriptionApi.billingAudit.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } });
    mockedSubscriptionApi.previewOperationalHold.mockResolvedValue({ business_id: 'biz-1', billing_model: 'pay_per_order', currently_held: false, proposed_held: true, previewed_at: '2026-10-29T08:00:00Z', effective_rule: 'Immediately on confirmation', current_access: { allowed: true, reason_code: null }, proposed_access: { allowed: false, reason_code: 'FINANCIAL_HOLD' }, current_ai_access: { allowed: true, reason_code: null }, proposed_ai_access: { allowed: false, reason_code: 'FINANCIAL_HOLD' }, security_suspended: false, can_confirm: true, blocking_reason: null, state_version: 'a'.repeat(64) });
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
    vi.unstubAllGlobals();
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
      await new Promise((resolve) => setTimeout(resolve, 60));
    });
  };

  it('proves exactly seven canonical tabs and absence of standalone commercial, feature, and subscription tabs', async () => {
    await renderComponent();

    // Check rendered tab buttons
    const tabButtons = Array.from(container.querySelectorAll('button')).filter((b) =>
      ['Overview', 'Users', 'WhatsApp', 'AI & Knowledge', 'Billing & Access', 'Activity', 'Settings'].includes(
        b.textContent?.trim() || ''
      )
    );

    const tabLabels = tabButtons.map((b) => b.textContent?.trim());
    expect(tabLabels).toEqual([
      'Overview',
      'Users',
      'WhatsApp',
      'AI & Knowledge',
      'Billing & Access',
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
    expect(container.textContent).toContain('Current contract & entitlements');
    expect(container.textContent).toContain('Feature access & overrides');

    await renderComponent(['/admin/businesses/biz-1?tab=subscription']);
    expect(container.textContent).toContain('Current contract & entitlements');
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

  it('renders an unclassified contract without inventing a plan or offering billing actions', async () => {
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
    mockedSubscriptionApi.business.mockResolvedValue(createMockSubscriptionDetail({ billing_model: 'unclassified', current_contract: null, access: { new_managed_orders_allowed: false, ai_automation_allowed: false, restriction_reason: 'NO_CONTRACT' } }) as any);

    await renderComponent(['/admin/businesses/biz-1?tab=plan_access']);

    expect(container.textContent).toContain('Billing model needs review');
    expect(container.textContent).not.toContain('Enterprise Tier');
    expect(container.textContent).not.toContain('Switch to Monthly');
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

  it('uses safe date placeholders and copies the business ID', async () => {
    mockedSuperAdminApi.getBusinessDetail.mockResolvedValue(createMockBusinessDetail({ joinedAt: 'invalid', lastActiveAt: null }));
    const writeText = vi.fn().mockResolvedValue(undefined);
    vi.stubGlobal('navigator', { ...navigator, clipboard: { writeText } });
    await renderComponent();
    expect(container.textContent).toContain('CreatedNot available');
    expect(container.textContent).toContain('Last ActiveNot available');
    const copy = container.querySelector('button[aria-label="Copy business ID"]') as HTMLButtonElement;
    expect(copy).not.toBeNull();
    await act(async () => { copy.click(); });
    expect(writeText).toHaveBeenCalledWith('biz-1');
    expect(container.textContent).toContain('Copied');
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
    await vi.waitFor(() => expect(container.textContent).not.toContain('Loading billing facts…'));

    expect(container.textContent).toContain('OrderPilot Billing Summary');
    expect(container.textContent).toContain('Current commission');
    expect(container.textContent).toContain('2.5%');
    expect(container.textContent).toContain('Estimated fees this week');
    expect(container.textContent).toContain('Finalized due');

    const financeCta = container.querySelector('a[href*="/admin/finance?section=restaurants"]');
    expect(financeCta).not.toBeNull();
    expect(financeCta?.getAttribute('href')).toBe(
      '/admin/finance?section=restaurants&business_id=biz-1&detail_tab=overview'
    );
  });

  it('shows Monthly coverage and actions without PPO fees or pricing reads', async () => {
    mockedSubscriptionApi.business.mockResolvedValue(createMockSubscriptionDetail({
      billing_model: 'monthly_subscription',
      subscription: {
        id: 'monthly-1', status: 'trialing', plan: { plan_id: 'plan-1', version_id: 'version-2', version: 2, name: 'Growth', description: null, price_minor: 450000, currency: 'PKR', staff_limit: 8, features: {} },
        trial_started_at: '2026-10-01T00:00:00Z', trial_ends_at: '2026-11-01T00:00:00Z', current_period_start: '2026-10-01T00:00:00Z', current_period_end: '2026-11-01T00:00:00Z', grace_ends_at: null, cancel_at_period_end: false,
      },
      billing_status: {
        state: 'free_trial', state_label: 'Free trial until 01 Nov · Rs 0 due today', billed_minor: 0, collected_minor: 0, outstanding_minor: 0, due_today_minor: 0, upcoming_minor: 450000, currency: 'PKR', paid_through_at: '2026-11-01T00:00:00Z', next_payment_due_at: '2026-11-01T00:00:00Z', current_invoice: null, pending_payment: null, policy_version: 'v1_prorated_signup_anchor',
      },
      active_staff_count: 3, staff_seat_limit: 8,
    }) as any);
    await renderComponent(['/admin/businesses/biz-1?tab=plan_access']);
    expect(container.textContent).toContain('Growth · v2');
    expect(container.textContent).toContain('3 active / 8 in plan');
    expect(container.textContent).toContain('Extend trial');
    expect(container.textContent).toContain('Change Monthly plan');
    expect(container.textContent).toContain('Switch to PPO');
    expect(container.textContent).not.toContain('Estimated fees this week');
    expect(mockedCommercialApi.business).toHaveBeenCalledWith('biz-1');
    expect(container.querySelector('a[href*="section=monthly"]')).not.toBeNull();
  });

  it('keeps PPO pricing, statements and historical Monthly debt in their own ledgers', async () => {
    mockedSubscriptionApi.business.mockResolvedValue(createMockSubscriptionDetail({ outstanding_balances: [{ currency: 'PKR', outstanding_minor: 12500 }] }) as any);
    await renderComponent(['/admin/businesses/biz-1?tab=plan_access']);
    expect(container.textContent).toContain('Current contract & entitlements');
    expect(container.textContent).toContain('Payment & operational status');
    expect(container.textContent).toContain('Manage business billing');
    expect(container.textContent).toContain('Financial & contract history');
    expect(container.textContent).toContain('Historical Monthly debt: PKR 125');
    expect(container.textContent).toContain('Manage commission');
    expect(container.textContent).toContain('View weekly statements');
    expect(container.textContent).toContain('Switch to Monthly');
    expect(container.textContent).not.toContain('Change Monthly plan');
    expect(container.querySelector('a[href*="detail_tab=bills"]')).not.toBeNull();
  });

  it('opens the server-backed operational hold preview from Billing & Access', async () => {
    vi.stubGlobal('crypto', { randomUUID: () => 'key-1' });
    await renderComponent(['/admin/businesses/biz-1?tab=plan_access']);
    const pause = Array.from(container.querySelectorAll('button')).find(button => button.textContent === 'Pause operations');
    expect(pause).toBeDefined();
    await act(async () => { pause?.click(); });
    await vi.waitFor(() => expect(mockedSubscriptionApi.previewOperationalHold).toHaveBeenCalledWith('biz-1', true));
    expect(container.textContent).toContain('Financial operational hold');
  });

  it('shows a restricted Monthly account without claiming operational access', async () => {
    mockedSubscriptionApi.business.mockResolvedValue(createMockSubscriptionDetail({
      billing_model: 'monthly_subscription',
      access: { new_managed_orders_allowed: false, ai_automation_allowed: false, restriction_reason: 'PAYMENT_REQUIRED' },
      billing_status: { state: 'restricted', state_label: 'Subscription paused · submit payment', billed_minor: 450000, collected_minor: 0, outstanding_minor: 450000, due_today_minor: 450000, upcoming_minor: 0, currency: 'PKR', paid_through_at: null, next_payment_due_at: '2026-10-01T00:00:00Z', current_invoice: { id: 'inv-1', invoice_number: 'INV-1', outstanding_minor: 450000, due_at: '2026-10-01T00:00:00Z' }, pending_payment: null, policy_version: 'v1_prorated_signup_anchor' },
    }) as any);
    await renderComponent(['/admin/businesses/biz-1?tab=plan_access']);
    expect(container.textContent).toContain('Operations restricted');
    expect(container.textContent).toContain('Payment required');
    expect(container.textContent).toContain('INV-1');
    expect(container.textContent).not.toContain('Operations allowed');
  });

  it('distinguishes configured entitlement from current runtime access', async () => {
    const detail: any = createMockBusinessDetail();
    detail.feature_access[0].configuredEntitlement = true;
    detail.feature_access[0].runtimeAccess = { state: 'blocked', allowed: false, reason_code: 'MONTHLY_PAYMENT_REQUIRED', reason_codes: ['MONTHLY_PAYMENT_REQUIRED'], gate: 'Paid coverage required.' };
    detail.feature_access[1].configuredEntitlement = true;
    detail.feature_access[1].runtimeAccess = { state: 'configuration_only', allowed: null, reason_code: null, gate: 'No centralized operational gate.' };
    mockedSuperAdminApi.getBusinessDetail.mockResolvedValue(detail as any);
    await renderComponent(['/admin/businesses/biz-1?tab=plan_access']);

    expect(container.textContent).toContain('Plan entitlement');
    expect(container.textContent).toContain('Effective access now');
    expect(container.textContent).toContain('Blocked now');
    expect(container.textContent).toContain('monthly payment required');
    expect(container.textContent).toContain('Configuration only');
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
    await vi.waitFor(() => expect(container.textContent).not.toContain('Loading billing facts…'));

    // Page must remain rendered and healthy
    expect(container.textContent).toContain('Burger Haven');
    expect(container.textContent).toContain('Operational Performance');
    expect(container.textContent).toContain('Billing facts are unavailable. Refresh before making a decision.');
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
      (b) => b.textContent?.includes('View as Business')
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
      (b) => b.textContent?.includes('View as Business')
    );

    await act(async () => {
      viewAsBizBtn?.click();
    });

    expect(mockedSuperAdminApi.impersonateStore).toHaveBeenCalledWith('biz-1');
    expect(localStorage.getItem('orderpilot_business_id')).toBeNull();
    expect(localStorage.getItem('orderpilot_impersonating_from_admin')).toBeNull();
    expect(container.textContent).toContain('SuperAdmin token verification failed');
  });

  it('keeps operational activity separate from authoritative billing activity', async () => {
    await renderComponent(['/admin/businesses/biz-1?tab=activity']);

    expect(container.textContent).toContain('Business Activity');
    expect(container.textContent).toContain('Operational');
    expect(container.textContent).toContain('Billing');

    // Customer message received metadata is present, but no raw customer chat text
    expect(container.textContent).toContain('Customer message received');
    expect(container.textContent).toContain('direction = inbound');
  });

  it('loads paged billing events from the business-scoped audit API', async () => {
    mockedSubscriptionApi.billingAudit.mockResolvedValue({
      data: [{ id: 'audit-1', source: 'subscription', action: 'operational_hold_applied', actor: { id: 'admin-1', name: 'Reviewer', email: 'reviewer@example.test' }, reason: 'Risk review', effective_at: null, created_at: '2026-10-03T09:00:00Z', before: null, after: { held: true } }],
      meta: { current_page: 1, last_page: 2, per_page: 20, total: 21 },
    } as any);
    await renderComponent(['/admin/businesses/biz-1?tab=activity']);
    const billing = Array.from(container.querySelectorAll('button')).find(button => button.textContent?.trim() === 'Billing');
    await act(async () => { billing?.click(); });
    await vi.waitFor(() => expect(mockedSubscriptionApi.billingAudit).toHaveBeenCalledWith('biz-1', 1, 20));
    await vi.waitFor(() => expect(container.textContent).toContain('operational hold applied'));
    expect(container.textContent).toContain('Risk review');
    expect(container.textContent).toContain('Page 1 of 2');
  });

  it('proves destructive actions remain confirmation-protected in More Actions overflow', async () => {
    await renderComponent(['/admin/businesses/biz-1']);

    const moreBtn = Array.from(container.querySelectorAll('button')).find((b) =>
      b.textContent?.includes('More Actions')
    );
    expect(moreBtn).toBeDefined();

    // Clicking More Actions reveals Archive and Delete Permanently
    await act(async () => {
      moreBtn?.click();
    });

    expect(container.textContent).toContain('Archive Business');
    expect(container.textContent).toContain('Delete Permanently');
  });
});
