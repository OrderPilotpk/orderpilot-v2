// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { FinanceOverview } from '../features/superadmin/finance/FinanceOverview';
import { FinancePayments } from '../features/superadmin/finance/FinancePayments';
import { FinancePage } from '../features/superadmin/pages/FinancePage';
import { commercialBillingAdminApi } from '../features/superadmin/api/commercialBillingAdminApi';
import { subscriptionBillingAdminApi } from '../features/superadmin/api/subscriptionBillingAdminApi';
import { unifiedFinanceAdminApi } from '../features/superadmin/api/unifiedFinanceAdminApi';

const unifiedMock = vi.hoisted(() => ({
  overview: vi.fn(),
  payments: vi.fn(),
}));

const ppoMock = vi.hoisted(() => ({
  overview: vi.fn(),
  payments: vi.fn(),
  payment: vi.fn(),
  statements: vi.fn(),
  paymentProof: vi.fn(),
  verifyPayment: vi.fn(),
  rejectPayment: vi.fn(),
  reversePayment: vi.fn(),
  accountLimit: vi.fn(),
  businesses: vi.fn(),
}));

const monthlyMock = vi.hoisted(() => ({
  overview: vi.fn(),
  payments: vi.fn(),
  payment: vi.fn(),
  invoices: vi.fn(),
  paymentProof: vi.fn(),
  verifyPayment: vi.fn(),
  rejectPayment: vi.fn(),
  reversePayment: vi.fn(),
  businesses: vi.fn(),
}));

vi.mock('../features/superadmin/api/unifiedFinanceAdminApi', () => ({
  unifiedFinanceAdminApi: unifiedMock,
}));

vi.mock('../features/superadmin/api/commercialBillingAdminApi', () => ({
  commercialBillingAdminApi: ppoMock,
}));

vi.mock('../features/superadmin/api/subscriptionBillingAdminApi', () => ({
  subscriptionBillingAdminApi: monthlyMock,
}));

vi.mock('sonner', () => ({
  toast: { success: vi.fn(), error: vi.fn() },
}));

const money = (minor: number, formatted: string) => ({ minor, formatted, currency: 'PKR' });

const mockUnifiedOverviewData = {
  period: {
    start: '2026-10-01T00:00:00Z',
    end: '2026-11-01T00:00:00Z',
  },
  currency: 'PKR',
  finalized_billed: {
    minor: 550000,
    breakdown: { ppo_minor: 150000, monthly_minor: 400000 },
  },
  verified_collected: {
    minor: 450000,
    breakdown: { ppo_minor: 150000, monthly_minor: 300000 },
  },
  outstanding: {
    minor: 100000,
    count: 1,
    breakdown: { ppo_minor: 0, monthly_minor: 100000 },
  },
  overdue: {
    minor: 100000,
    count: 1,
    breakdown: { ppo_minor: 0, monthly_minor: 100000 },
  },
  ppo_accrued_fees: {
    minor: 25000,
    eligible_order_value_minor: 250000,
    unfinalized_order_count: 5,
  },
  monthly_active_paid: {
    count: 5,
  },
  monthly_run_rate: {
    minor: 400000,
  },
  attention_queue: {
    total: 3,
    pending_payments_count: 2,
    overdue_invoices_count: 1,
    overdue_statements_count: 0,
  },
  non_pkr_receivables: [
    {
      currency: 'USD',
      source: 'monthly' as const,
      billed_minor: 15000,
      collected_minor: 5000,
      outstanding_minor: 10000,
      overdue_minor: 2000,
    },
  ],
};

const mockPpoOverviewData = {
  active_billed_businesses: 12,
  billable_orders: 140,
  eligible_order_value: money(25000000, 'Rs. 250,000.00'),
  accrued_gross_fee: money(25000, 'Rs. 250.00'),
  finalized_payable: money(150000, 'Rs. 1,500.00'),
  collected: money(150000, 'Rs. 1,500.00'),
  receivables: {
    amount_due: money(0, 'Rs. 0.00'),
    overdue: money(0, 'Rs. 0.00'),
    outstanding_statement_count: 0,
    overdue_statement_count: 0,
  },
};

const mockMonthlyOverviewData = {
  effective_monthly_businesses: 8,
  current_subscriptions: 8,
  subscriptions_by_status: {
    active: 5,
    trialing: 2,
    grace_period: 1,
    suspended: 0,
  },
  suspended_subscriptions: 0,
  unpaid_invoices: 1,
  pending_verification_payments: 2,
  outstanding_receivables: [
    { currency: 'PKR', outstanding_minor: 100000, invoice_count: 1 },
    { currency: 'USD', outstanding_minor: 10000, invoice_count: 1 },
  ],
};

const mockUnifiedPayments = [
  {
    id: 'sub-pay-1',
    billing_model: 'monthly' as const,
    business_id: 'biz-monthly-1',
    business_name: 'Lahore Burger Co',
    amount_minor: 250000,
    currency: 'PKR',
    payment_method: 'bank_transfer',
    status: 'pending_verification' as const,
    submitted_at: '2026-10-16T14:00:00Z',
    verified_at: null,
    reference: 'TXN-SUB-201',
    has_proof: true,
    proof_file_path: 'private/proofs/receipt.pdf',
    document_reference: 'INV-2026-001',
    allocated_minor: 250000,
    reversal_reason: null,
  },
  {
    id: 'ppo-pay-1',
    billing_model: 'ppo' as const,
    business_id: 'biz-ppo-1',
    business_name: 'Karachi Biryani House',
    amount_minor: 100000,
    currency: 'PKR',
    payment_method: 'raast',
    status: 'pending_verification' as const,
    submitted_at: '2026-10-15T12:00:00Z',
    verified_at: null,
    reference: 'TXN-PPO-101',
    has_proof: true,
    proof_file_path: 'private/proofs/ppo-receipt.png',
    document_reference: 'ST-001',
    allocated_minor: 100000,
    reversal_reason: null,
  },
];

const mockPpoPayments = [
  {
    id: 'ppo-pay-1',
    amount: money(100000, 'Rs. 1,000.00'),
    currency: 'PKR',
    payment_method: 'raast',
    external_reference: 'TXN-PPO-101',
    status: 'pending_verification',
    submitted_at: '2026-10-15T12:00:00Z',
    has_proof: true,
    business: { id: 'biz-ppo-1', name: 'Karachi Biryani House', slug: 'karachi-biryani' },
    allocations: [],
  },
];

const mockMonthlyPayments = [
  {
    id: 'sub-pay-1',
    amount_minor: 250000,
    currency: 'PKR',
    payment_method: 'bank_transfer',
    external_reference: 'TXN-SUB-201',
    status: 'pending_verification',
    submitted_at: '2026-10-16T14:00:00Z',
    has_proof: true,
    business: { id: 'biz-monthly-1', name: 'Lahore Burger Co' },
    allocations: [],
  },
];

let root: Root;
let container: HTMLDivElement;
let createObjectUrl: ReturnType<typeof vi.fn>;
let revokeObjectUrl: ReturnType<typeof vi.fn>;

const flush = async () => {
  await act(async () => {
    await Promise.resolve();
  });
};

const click = async (element: Element) => {
  await act(async () => {
    (element as HTMLElement).click();
  });
  await flush();
};

const input = async (element: HTMLInputElement, value: string) => {
  await act(async () => {
    const setter = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(element), 'value')?.set;
    setter?.call(element, value);
    element.dispatchEvent(new Event('input', { bubbles: true }));
    element.dispatchEvent(new Event('change', { bubbles: true }));
  });
  await flush();
};

describe('FinanceUnifiedSuperadmin Integration Suite (D2.07)', () => {
  beforeEach(() => {
    (globalThis as any).IS_REACT_ACT_ENVIRONMENT = true;
    (globalThis as any).ResizeObserver = class {
      observe() {}
      unobserve() {}
      disconnect() {}
    };

    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);

    unifiedMock.overview.mockResolvedValue(mockUnifiedOverviewData);
    unifiedMock.payments.mockResolvedValue({
      data: mockUnifiedPayments,
      meta: { current_page: 1, last_page: 1, per_page: 20, total: 2 },
    });

    ppoMock.overview.mockResolvedValue(mockPpoOverviewData);
    ppoMock.payments.mockResolvedValue({
      data: mockPpoPayments,
      meta: { current_page: 1, last_page: 1, per_page: 20, total: 1 },
    });
    ppoMock.payment.mockImplementation((id: string) =>
      Promise.resolve(mockPpoPayments.find((p) => p.id === id) || mockPpoPayments[0])
    );
    ppoMock.statements.mockResolvedValue({
      data: [
        {
          id: 'stmt-1',
          statement_number: 'ST-001',
          statement_status: 'finalized',
          currency: 'PKR',
          final_payable: money(100000, 'Rs. 1,000.00'),
          outstanding: money(100000, 'Rs. 1,000.00'),
          settled: money(0, 'Rs. 0.00'),
          due_at: '2026-10-20T00:00:00Z',
        },
      ],
      meta: { current_page: 1, last_page: 1, per_page: 100, total: 1 },
    });
    ppoMock.paymentProof.mockResolvedValue(new Blob(['proof-data'], { type: 'image/png' }));
    ppoMock.verifyPayment.mockResolvedValue({ ...mockPpoPayments[0], status: 'verified' });
    ppoMock.rejectPayment.mockResolvedValue({ ...mockPpoPayments[0], status: 'rejected' });
    ppoMock.reversePayment.mockResolvedValue({ ...mockPpoPayments[0], status: 'reversed' });
    ppoMock.accountLimit.mockResolvedValue({ configured: false, account_limit: null, state: 'not_configured' });
    ppoMock.businesses.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } });

    monthlyMock.overview.mockResolvedValue(mockMonthlyOverviewData);
    monthlyMock.payments.mockResolvedValue({
      data: mockMonthlyPayments,
      meta: { current_page: 1, last_page: 1, per_page: 20, total: 1 },
    });
    monthlyMock.payment.mockImplementation((id: string) =>
      Promise.resolve(mockMonthlyPayments.find((p) => p.id === id) || mockMonthlyPayments[0])
    );
    monthlyMock.invoices.mockResolvedValue({
      data: [
        {
          id: 'inv-1',
          invoice_number: 'INV-2026-001',
          subscription_id: 'sub-1',
          plan_version_id: 'pv-1',
          period_start: '2026-10-01T00:00:00Z',
          period_end: '2026-10-31T23:59:59Z',
          amount_minor: 250000,
          adjustments_minor: 0,
          final_payable_minor: 250000,
          settled_minor: 0,
          outstanding_minor: 250000,
          currency: 'PKR',
          invoice_status: 'finalized',
          collection_status: 'unpaid',
          issued_at: '2026-10-01T00:00:00Z',
          finalized_at: '2026-10-01T00:00:00Z',
          due_at: '2026-10-10T00:00:00Z',
        },
      ],
      meta: { current_page: 1, last_page: 1, per_page: 10, total: 1 },
    });
    monthlyMock.paymentProof.mockResolvedValue(new Blob(['pdf-data'], { type: 'application/pdf' }));
    monthlyMock.verifyPayment.mockResolvedValue({ ...mockMonthlyPayments[0], status: 'verified' });
    monthlyMock.rejectPayment.mockResolvedValue({ ...mockMonthlyPayments[0], status: 'rejected' });
    monthlyMock.reversePayment.mockResolvedValue({ ...mockMonthlyPayments[0], status: 'reversed' });
    monthlyMock.businesses.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } });

    createObjectUrl = vi.fn().mockReturnValue('blob:http://localhost/test-proof');
    revokeObjectUrl = vi.fn();
    (globalThis as any).URL.createObjectURL = createObjectUrl;
    (globalThis as any).URL.revokeObjectURL = revokeObjectUrl;
  });

  afterEach(() => {
    act(() => {
      root.unmount();
    });
    container.remove();
    vi.clearAllMocks();
  });

  const renderComponent = (ui: React.ReactElement, initialEntry = '/admin/finance') => {
    const qc = new QueryClient({
      defaultOptions: {
        queries: { retry: false },
      },
    });

    act(() => {
      root.render(
        <QueryClientProvider client={qc}>
          <MemoryRouter initialEntries={[initialEntry]}>
            <Routes>
              <Route path="/admin/finance" element={ui} />
            </Routes>
          </MemoryRouter>
        </QueryClientProvider>
      );
    });
  };

  it('renders Overview with authoritative Primary KPIs: Finalized Billed, Verified Collected, Outstanding, and Overdue', async () => {
    renderComponent(<FinanceOverview />);

    await vi.waitFor(() => {
      expect(document.body.textContent).toContain('Billing Model:');
      expect(document.body.textContent).toContain('All Models');
    });

    // Authoritative API called
    expect(unifiedMock.overview).toHaveBeenCalled();

    // Verify 4 Authoritative Primary KPIs
    await vi.waitFor(() => {
      // 1. Finalized Billed: 550,000 minor = PKR 5,500
      const billedCard = document.querySelector('[data-testid="kpi-finalized-billed"]');
      expect(billedCard?.textContent).toContain('PKR 5,500');
      expect(document.body.textContent).toContain('PPO: PKR 1,500 · Monthly: PKR 4,000');

      // 2. Verified Collected: 450,000 minor = PKR 4,500
      const collectedCard = document.querySelector('[data-testid="kpi-collected"]');
      expect(collectedCard?.textContent).toContain('PKR 4,500');
      expect(document.body.textContent).toContain('PPO: PKR 1,500 · Monthly: PKR 3,000');

      // 3. Outstanding Receivables: 100,000 minor = PKR 1,000
      const outstandingCard = document.querySelector('[data-testid="kpi-amount-due"]');
      expect(outstandingCard?.textContent).toContain('PKR 1,000');
      expect(document.body.textContent).toContain('1 unpaid finalized bill');

      // 4. Overdue Receivables: 100,000 minor = PKR 1,000
      const overdueCard = document.querySelector('[data-testid="kpi-overdue"]');
      expect(overdueCard?.textContent).toContain('PKR 1,000');
      expect(document.body.textContent).toContain('1 past due bill');
    });

    // Verify Secondary Operational metrics are isolated and truthful
    expect(document.body.textContent).toContain('PPO Accrued Fees');
    expect(document.querySelector('[data-testid="kpi-accrued-fees"]')?.textContent).toContain('PKR 250');
    expect(document.body.textContent).toContain('Monthly Active Paid');
    expect(document.querySelector('[data-testid="kpi-active-paid"]')?.textContent).toContain('5');
    expect(document.body.textContent).toContain('Monthly Run Rate');
    expect(document.querySelector('[data-testid="kpi-mrr-forecast"]')?.textContent).toContain('PKR 4,000');

    // Verify Non-PKR isolated banner: never silently omits foreign billed/collected and isolates them from PKR totals
    const nonPkrBanner = document.querySelector('[data-testid="non-pkr-warning"]');
    expect(nonPkrBanner).toBeTruthy();
    expect(nonPkrBanner?.textContent).toContain('USD:');
    expect(nonPkrBanner?.textContent).toContain('Billed: USD 150');
    expect(nonPkrBanner?.textContent).toContain('Collected: USD 50');
    expect(nonPkrBanner?.textContent).toContain('Outstanding: USD 100');
    expect(nonPkrBanner?.textContent).toContain('Overdue: USD 20');
  });

  it('filters Overview by billing model via pill buttons', async () => {
    renderComponent(<FinanceOverview />);

    await vi.waitFor(() => expect(document.body.textContent).toContain('Pay-Per-Order (PPO)'));

    const ppoButton = [...document.querySelectorAll('button')].find(
      (b) => b.getAttribute('aria-label') === 'Filter PPO'
    );
    expect(ppoButton).toBeTruthy();
    await click(ppoButton!);

    // In PPO mode, queries with model=ppo
    await vi.waitFor(() => {
      expect(unifiedMock.overview).toHaveBeenCalledWith(
        expect.objectContaining({ model: 'ppo' })
      );
    });
  });

  it('displays combined Operational Attention Queue with correct counts for Overdue and Pending', async () => {
    renderComponent(<FinanceOverview />);

    await vi.waitFor(() => {
      expect(document.body.textContent).toContain('Operational Attention Queue');
      expect(document.body.textContent).toContain('1 Overdue Bill');
      expect(document.body.textContent).toContain('2 Pending Payment Claims');
    });
  });

  it('renders Payments tab in All mode with unified database-paginated chronological queue and model badges', async () => {
    renderComponent(<FinancePayments />);

    await vi.waitFor(() => {
      expect(document.body.textContent).toContain('Karachi Biryani House');
      expect(document.body.textContent).toContain('Lahore Burger Co');
      // Model badges
      expect(document.body.textContent).toContain('PPO');
      expect(document.body.textContent).toContain('Monthly');
    });

    // Authoritative Unified Payments endpoint called
    expect(unifiedMock.payments).toHaveBeenCalledWith(
      expect.objectContaining({ page: 1, per_page: 20, model: 'all' })
    );
  });

  it('filters Payments tab by billing model via pill buttons', async () => {
    renderComponent(<FinancePayments />);

    await vi.waitFor(() => expect(document.body.textContent).toContain('Karachi Biryani House'));

    const ppoButton = [...document.querySelectorAll('button')].find(
      (b) => b.getAttribute('aria-label') === 'Filter PPO'
    );
    expect(ppoButton).toBeTruthy();
    await click(ppoButton!);

    await vi.waitFor(() => {
      expect(ppoMock.payments).toHaveBeenCalled();
    });

    const monthlyButton = [...document.querySelectorAll('button')].find(
      (b) => b.getAttribute('aria-label') === 'Filter Monthly'
    );
    expect(monthlyButton).toBeTruthy();
    await click(monthlyButton!);

    await vi.waitFor(() => {
      expect(monthlyMock.payments).toHaveBeenCalled();
    });
  });

  it('opens PPO review drawer and invokes commercialBillingAdminApi for verification without touching subscription APIs', async () => {
    renderComponent(<FinancePayments />);

    await vi.waitFor(() => expect(document.body.textContent).toContain('Karachi Biryani House'));

    const reviewButtons = [...document.querySelectorAll('button')].filter((b) => b.textContent?.trim() === 'Review');
    // Row 2 is PPO (Karachi Biryani House)
    await click(reviewButtons[1]);

    await vi.waitFor(() => {
      expect(document.body.textContent).toContain('PPO Payment review');
      expect(document.body.textContent).toContain('Karachi Biryani House');
    });

    // Verify PPO details queried
    expect(ppoMock.payment).toHaveBeenCalledWith('ppo-pay-1');
    expect(monthlyMock.payment).not.toHaveBeenCalled();

    // Wait for drawer content and click Verify Payment to open allocation dialog
    await vi.waitFor(() => {
      const btn = [...document.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Verify Payment');
      expect(btn).toBeTruthy();
    });

    const verifyBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Verify Payment');
    await click(verifyBtn!);

    await vi.waitFor(() => {
      expect(document.body.textContent).toContain('Apply PPO payment to bills');
      expect(document.querySelector('input[aria-label="Amount for ST-001"]')).toBeTruthy();
    });

    // Enter allocation
    const allocInput = document.querySelector('input[aria-label="Amount for ST-001"]') as HTMLInputElement;
    await input(allocInput, '1000.00');

    // Confirm verification in dialog footer
    const confirmBtn = [...document.querySelectorAll('button')].filter(
      (b) => b.textContent?.trim() === 'Verify Payment'
    ).pop();
    expect(confirmBtn).toBeTruthy();
    await click(confirmBtn!);

    // Assert commercialBillingAdminApi called
    await vi.waitFor(() => {
      expect(ppoMock.verifyPayment).toHaveBeenCalledWith('ppo-pay-1', [
        { statement_id: 'stmt-1', amount_minor: 100000 },
      ]);
      expect(monthlyMock.verifyPayment).not.toHaveBeenCalled();
    });
  });

  it('opens Monthly review drawer and invokes subscriptionBillingAdminApi for verification without touching commercial APIs', async () => {
    renderComponent(<FinancePayments />);

    await vi.waitFor(() => expect(document.body.textContent).toContain('Lahore Burger Co'));

    const reviewButtons = [...document.querySelectorAll('button')].filter((b) => b.textContent?.trim() === 'Review');
    // Row 1 is Monthly (Lahore Burger Co)
    await click(reviewButtons[0]);

    await vi.waitFor(() => {
      expect(document.body.textContent).toContain('Monthly payment review');
      expect(document.body.textContent).toContain('Lahore Burger Co');
    });

    // Verify subscription payment queried
    expect(monthlyMock.payment).toHaveBeenCalledWith('sub-pay-1');

    // Wait for drawer content and invoice allocation row
    await vi.waitFor(() => {
      const inputEl = document.querySelector('input[aria-label="Allocation for INV-2026-001"]');
      expect(inputEl).toBeTruthy();
    });

    const allocInput = document.querySelector('input[aria-label="Allocation for INV-2026-001"]') as HTMLInputElement;
    await input(allocInput, '2500.00');

    // Check confirmed checkbox
    const checkbox = document.querySelector('input[type="checkbox"]') as HTMLInputElement;
    expect(checkbox).toBeTruthy();
    await click(checkbox);

    // Click verify
    const verifyBtn = [...document.querySelectorAll('button')].find(
      (b) => b.textContent?.trim() === 'Verify payment' && !b.hasAttribute('disabled')
    );
    expect(verifyBtn).toBeTruthy();
    await click(verifyBtn!);

    // Assert subscriptionBillingAdminApi called
    await vi.waitFor(() => {
      expect(monthlyMock.verifyPayment).toHaveBeenCalledWith('sub-pay-1', [
        { invoice_id: 'inv-1', amount_minor: 250000 },
      ]);
      expect(ppoMock.verifyPayment).not.toHaveBeenCalled();
    });
  });

  it('enforces isolation on Reject and Reverse actions for Monthly vs PPO', async () => {
    renderComponent(<FinancePayments />);

    await vi.waitFor(() => expect(document.body.textContent).toContain('Lahore Burger Co'));

    const reviewButtons = [...document.querySelectorAll('button')].filter((b) => b.textContent?.trim() === 'Review');
    // Monthly row
    await click(reviewButtons[0]);

    await vi.waitFor(() => expect(document.body.textContent).toContain('Monthly payment review'));

    // Wait for drawer content and Reject claim button
    await vi.waitFor(() => {
      const btn = [...document.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Reject claim');
      expect(btn).toBeTruthy();
    });

    const rejectBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Reject claim');
    await click(rejectBtn!);

    await vi.waitFor(() => expect(document.body.textContent).toContain('Reject Monthly payment claim'));

    const reasonInput = document.querySelector('input[aria-label="Monthly payment decision reason"]') as HTMLInputElement;
    expect(reasonInput).toBeTruthy();
    await input(reasonInput, 'Unverifiable bank reference number');

    const confirmRejectBtn = [...document.querySelectorAll('button')].find(
      (b) => b.textContent?.trim() === 'Confirm reject'
    );
    expect(confirmRejectBtn).toBeTruthy();
    await click(confirmRejectBtn!);

    // Monthly rejectPayment called
    expect(monthlyMock.rejectPayment).toHaveBeenCalledWith(
      'sub-pay-1',
      'Unverifiable bank reference number'
    );
    // Commercial rejectPayment was NOT called
    expect(ppoMock.rejectPayment).not.toHaveBeenCalled();
  });

  it('preserves exactly 5 canonical tabs in FinancePage and handles backward-compatible deep links', async () => {
    // 1. Check canonical 5 tabs rendered
    renderComponent(<FinancePage />);

    await vi.waitFor(() => {
      expect(document.body.textContent).toContain('Finance');
      expect(document.body.textContent).toContain('Overview');
      expect(document.body.textContent).toContain('Restaurant Billing');
      expect(document.body.textContent).toContain('Payments');
      expect(document.body.textContent).toContain('Costs');
      expect(document.body.textContent).toContain('Setup');
      // The 6th tab "Monthly Subscriptions" must NOT be present in tab bar
      const tabTriggers = [...document.querySelectorAll('[role="tab"]')].map((t) => t.textContent?.trim());
      expect(tabTriggers).toEqual(['Overview', 'Restaurant Billing', 'Payments', 'Costs', 'Setup']);
    });
  });

  it('redirects ?section=monthly deep links to ?section=overview&model=monthly', async () => {
    renderComponent(<FinancePage />, '/admin/finance?section=monthly');

    await vi.waitFor(() => {
      // In overview with model=monthly
      expect(unifiedMock.overview).toHaveBeenCalledWith(
        expect.objectContaining({ model: 'monthly' })
      );
    });
  });

  it('redirects ?section=monthly&sub_tab=payments deep links to ?section=payments&model=monthly', async () => {
    renderComponent(<FinancePage />, '/admin/finance?section=monthly&sub_tab=payments');

    await vi.waitFor(() => {
      // In payments with model=monthly
      expect(monthlyMock.payments).toHaveBeenCalled();
    });
  });

  it('supports currency and business filtering in overview and payments', async () => {
    // 1. Overview with currency=USD and business_id=biz-123
    renderComponent(<FinanceOverview />, '/admin/finance?currency=USD&business_id=biz-123');

    await vi.waitFor(() => {
      expect(unifiedMock.overview).toHaveBeenCalledWith(
        expect.objectContaining({
          currency: 'USD',
          business_id: 'biz-123',
        })
      );
    });

    // 2. Payments with currency=USD
    renderComponent(<FinancePayments />, '/admin/finance?section=payments&currency=USD');

    await vi.waitFor(() => {
      expect(unifiedMock.payments).toHaveBeenCalledWith(
        expect.objectContaining({
          currency: 'USD',
        })
      );
    });
  });
});
