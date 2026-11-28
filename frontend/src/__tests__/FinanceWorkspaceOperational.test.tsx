// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { FinanceOverview } from '../features/superadmin/finance/FinanceOverview';
import { RestaurantFinanceProfilePage } from '../features/superadmin/pages/RestaurantFinanceProfilePage';
import { FinancePage } from '../features/superadmin/pages/FinancePage';
import { commercialBillingAdminApi } from '../features/superadmin/api/commercialBillingAdminApi';

// Pay-as-you-go read-model sections and the PAYG list are covered by phase9SuperAdminPayg.
vi.mock('../features/superadmin/finance/payg/PrepaidRestaurantPanel', () => {
  const stub = () => () => null;
  return { WalletPositionSection: stub(), CommissionTermsCard: stub(), AccessSection: stub(), FeaturesSection: stub(), WhatsAppSection: stub(), ContributionSection: stub(), HistorySection: stub() };
});
vi.mock('../features/superadmin/api/prepaidAdminApi', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  prepaidAdminApi: { overview: vi.fn().mockRejectedValue(new Error('not under test')), restaurants: vi.fn() },
}));
vi.mock('../features/superadmin/api/commercialBillingAdminApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/superadmin/api/commercialBillingAdminApi')>();
  return {
    ...actual,
    commercialBillingAdminApi: {
      overview: vi.fn(),
      business: vi.fn(),
      restaurantWallet: vi.fn(),
      orders: vi.fn(),
      restaurantWalletTransactions: vi.fn(),
      restaurantWalletSummary: vi.fn(),
      walletTopUps: vi.fn(),
      createPricing: vi.fn(),
      supersedePricing: vi.fn(),
      updateStatus: vi.fn(),
      accountLimit: vi.fn(),
      updateAccountLimit: vi.fn(),
      updateRestriction: vi.fn(),
    },
  };
});

const mockedApi = vi.mocked(commercialBillingAdminApi);

const money = (minor: number, formatted: string) => ({ minor, formatted, currency: 'PKR' });

describe('Finance Workspace Operational UI', () => {
  let container: HTMLDivElement;
  let root: Root;
  let queryClient: QueryClient;

  beforeEach(() => {
    vi.clearAllMocks();
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    queryClient = new QueryClient({
      defaultOptions: {
        queries: { retry: false, gcTime: 0 },
      },
    });

    // Provide default successful mock responses
    mockedApi.restaurantWallet.mockResolvedValue({ billing_mode: 'prepaid_payg', is_prepaid: true, wallet: { currency: 'PKR', balance_minor: 0, reserved_minor: 0, available_minor: 0 } });
    mockedApi.accountLimit.mockResolvedValue({
      configured: false,
      account_limit: null,
      state: 'not_configured',
      restriction: {
        state: 'unrestricted',
        is_restricted: false,
        new_billable_orders_allowed: true,
        restricted_at: null,
        reason: null,
        restricted_by_id: null,
      },
      exposure: { amount_minor: 0, currency: 'PKR' },
      breakdown: {
        finalized_outstanding_minor: 0,
        unbilled_fee_minor: 0,
        unbilled_adjustments_minor: 0,
        unbilled_accrued_minor: 0,
      },
      remaining_headroom_minor: null,
      over_limit_minor: null,
      other_currency_exposure: [],
    });

    mockedApi.overview.mockResolvedValue({
      period: { start: '2026-10-01T00:00:00Z', end: '2026-11-01T00:00:00Z', semantics: '[start,end)' },
      active_billed_businesses: 4,
      billable_orders: 45,
      eligible_order_value: money(450000, 'Rs. 4,500.00'),
      accrued_gross_fee: money(45000, 'Rs. 450.00'),
      gross_revenue: money(45000, 'Rs. 450.00'),
      net_revenue: money(45000, 'Rs. 450.00'),
      collected: money(30000, 'Rs. 300.00'),
      outstanding: money(15000, 'Rs. 150.00'),
      adjustments: money(0, 'Rs. 0.00'),
      finalized_payable: money(45000, 'Rs. 450.00'),
      currency: 'PKR',
      receivables: {
        amount_due: money(80000, 'Rs. 800.00'),
        overdue: money(20000, 'Rs. 200.00'),
        outstanding_statement_count: 3,
        overdue_statement_count: 1,
      },
    });

    mockedApi.business.mockResolvedValue({
      business: { id: 'biz-1', name: 'The Burger Lab', slug: 'burger-lab', currency: 'PKR' },
      billing_status: 'active',
      overview: {
        period: { start: '2026-10-01T00:00:00Z', end: '2026-11-01T00:00:00Z', label: 'October 2026' },
        orders_handled: 25,
        eligible_order_value: money(250000, 'Rs. 2,500.00'),
        current_fee_rate: { configured: true, basis_points: 1000, percent: '10.00%', effective_from: '2026-09-01T00:00:00Z' },
        estimated_charges: money(25000, 'Rs. 250.00'),
        pricing_explanation: 'Standard Pay As You Go',
        current_week: {
          period: { start: '2026-10-05T00:00:00Z', end: '2026-10-12T00:00:00Z', semantics: '[start,end)' },
          billable_orders: 8,
          billable_sales: money(80000, 'Rs. 800.00'),
          gross_fee: money(8000, 'Rs. 80.00'),
          adjustments: money(0, 'Rs. 0.00'),
          estimated_fee: money(8000, 'Rs. 80.00'),
        },
        receivables: {
          amount_due: money(50000, 'Rs. 500.00'),
          overdue: money(20000, 'Rs. 200.00'),
          outstanding_statement_count: 2,
          overdue_statement_count: 1,
          next_due_at: '2026-10-18T00:00:00Z',
        },
      },
      current_pricing_version: {
        id: 'pv-1',
        version: 1,
        billing_model: 'percentage',
        rate_basis_points: 1000,
        percent: '10.00%',
        minimum_fee_minor: null,
        maximum_fee_minor: null,
        billable_sources: ['web'],
        eligible_value_components: ['items'],
        discount_treatment: 'after_discount',
        charge_trigger: 'completed',
        billing_cycle: 'per_order',
        currency: 'PKR',
        effective_from: '2026-09-01T00:00:00Z',
        effective_until: null,
        created_by: 'admin-1',
        created_at: '2026-09-01T00:00:00Z',
        used: true,
      },
      pricing_versions: [
        {
          id: 'pv-1',
          version: 1,
          billing_model: 'percentage',
          rate_basis_points: 1000,
          percent: '10.00%',
          minimum_fee_minor: null,
          maximum_fee_minor: null,
          billable_sources: ['web'],
          eligible_value_components: ['items'],
          discount_treatment: 'after_discount',
          charge_trigger: 'completed',
          billing_cycle: 'per_order',
          currency: 'PKR',
          effective_from: '2026-09-01T00:00:00Z',
          effective_until: null,
          created_by: 'admin-1',
          created_at: '2026-09-01T00:00:00Z',
          used: true,
        },
      ],
    });

    mockedApi.orders.mockResolvedValue({
      data: [
        {
          id: 'ord-entry-1',
          order_number: 'ORD-991',
          date: '2026-10-06T10:00:00Z',
          source: 'web',
          source_label: 'Web Order',
          eligible_value: money(12000, 'Rs. 120.00'),
          applied_rate: { basis_points: 1000, percent: '10.00%' },
          fee: money(1200, 'Rs. 12.00'),
          billing_status: 'charged',
          exclusion_reason: null,
          currency: 'PKR',
        },
      ],
      meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
    });

    mockedApi.restaurantWalletTransactions.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } } as never);
    mockedApi.restaurantWalletSummary.mockResolvedValue({ business_id: 'biz-1', period: { start: '', end: '', semantics: '[start,end)' }, currency: 'PKR', net_topups_received: money(0, 'Rs. 0.00'), net_commissions_collected: money(0, 'Rs. 0.00') } as never);
    mockedApi.walletTopUps.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } } as never);
  });

  afterEach(() => {
    act(() => {
      root.unmount();
    });
    container.remove();
  });

  /** Opens a collapsed activity group of the restaurant profile by its heading. */
  const openGroup = async (title: string) => {
    const button = Array.from(document.querySelectorAll('button')).find((b) => b.textContent?.includes(title));
    expect(button, title).toBeDefined();
    await act(async () => { button?.click(); });
    for (let i = 0; i < 4; i++) await act(async () => { await new Promise((r) => setTimeout(r, 20)); });
  };

  const renderComponent = async (initialUrl = '/admin/finance?section=overview') => {
    await act(async () => {
      root.render(
        <QueryClientProvider client={queryClient}>
          <MemoryRouter initialEntries={[initialUrl]}>
            <Routes>
              <Route path="/admin/finance" element={<FinancePage />} />
              <Route path="/admin/finance/restaurants/:businessId" element={<RestaurantFinanceProfilePage />} />
            </Routes>
          </MemoryRouter>
        </QueryClientProvider>
      );
    });
    // Wait for queries to resolve and re-render
    for (let i = 0; i < 5; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 20));
      });
    }
  };

  it('1. Finance Overview no longer renders foundation placeholder and displays real primary metrics', async () => {
    await renderComponent('/admin/finance?section=overview');

    expect(document.body.textContent).not.toContain('Finance overview is being consolidated from restaurant billing');

    // OrderPilot fees use accrued_gross_fee
    const feesKpi = document.querySelector('[data-testid="kpi-accrued-fees"]');
    expect(feesKpi?.textContent).toContain('Rs. 450.00');

    // Weekly billing is retired: none of its receivables figures or attention items remain on the Overview.
    for (const id of ['kpi-amount-due', 'kpi-overdue', 'kpi-collected']) expect(document.querySelector(`[data-testid="${id}"]`)).toBeNull();
    expect(document.body.textContent).not.toMatch(/overdue weekly bill|weekly payment claim/i);
  });

  it('5. Switching activity period in Overview updates the period query', async () => {
    await renderComponent('/admin/finance?section=overview');

    const prevButton = Array.from(document.querySelectorAll('button')).find((b) => b.textContent?.includes('Last month'));
    expect(prevButton).toBeDefined();

    await act(async () => {
      prevButton?.click();
    });

    for (let i = 0; i < 3; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 20));
      });
    }

    // Overview query called again with previous month range
    expect(mockedApi.overview).toHaveBeenCalledTimes(2);
  });

  it('8. A restaurant opens as a full page (no drawer, no tab list) with its profile sections', async () => {
    await renderComponent('/admin/finance/restaurants/biz-1');

    expect(mockedApi.business).toHaveBeenCalledWith('biz-1');
    expect(document.querySelector('[data-testid="restaurant-profile"]')).not.toBeNull();
    expect(document.querySelector('[role="dialog"]')).toBeNull();
    expect(document.querySelector('[role="tablist"]')).toBeNull();
    expect(document.body.textContent).toContain('burger-lab');
    expect(document.body.textContent).toContain('The Burger Lab');
    for (const id of ['position', 'pricing', 'activity', 'whatsapp', 'controls', 'history']) expect(document.getElementById(id)).not.toBeNull();
    // No weekly-bill figures on the profile.
    expect(document.querySelector('[data-testid="detail-amount-due"]')).toBeNull();
    expect(document.querySelector('[data-testid="detail-current-week-fee"]')).toBeNull();
  });

  it('11. Orders group renders server-backed data (old orders deep link lands on the profile activity section)', async () => {
    await renderComponent('/admin/finance?section=restaurants&business_id=biz-1&detail_tab=orders');
    await openGroup('Orders and commission');

    expect(mockedApi.orders).toHaveBeenCalledWith('biz-1', expect.anything());
    expect(document.body.textContent).toContain('ORD-991');
    expect(document.body.textContent).toContain('Rs. 120.00'); // Billable Sales
    expect(document.body.textContent).toContain('Rs. 12.00');  // OrderPilot Fee
  });

  it('12. Old weekly-bill and payment deep links land on the profile activity section, without weekly bill or payment groups', async () => {
    await renderComponent('/admin/finance?section=restaurants&business_id=biz-1&detail_tab=bills');

    expect(document.querySelector('[data-testid="activity-orders"]')).not.toBeNull();
    expect(document.querySelector('[data-testid="activity-bills"]')).toBeNull();
    expect(document.querySelector('[data-testid="activity-payments"]')).toBeNull();
    expect(document.querySelector('[data-testid="activity-legacy-history"]')).toBeNull();
    expect(document.body.textContent).not.toMatch(/Weekly bills|Review in Payments/);
  });

  it('14. Pricing and controls show the fee-rate history and support a supersede rate change', async () => {
    await renderComponent('/admin/finance?section=restaurants&business_id=biz-1&detail_tab=settings');

    expect(document.body.textContent).toContain('Pricing versions for this restaurant');
    expect(document.body.textContent).toContain('v1');
    expect(document.body.textContent).toContain('10.00%');

    // Click "Change Fee Rate"
    const changeRateBtn = Array.from(document.querySelectorAll('button')).find(
      (b) => b.textContent?.includes('Change Fee Rate')
    );
    expect(changeRateBtn).toBeDefined();

    await act(async () => {
      changeRateBtn?.click();
    });

    // Confirmation note is visible
    expect(document.body.textContent).toContain(
      'Existing orders keep their historical rate. The new rate applies according to the selected effective date.'
    );
  });

  it('16. Detail Settings distinguishes active vs future scheduled version and does not treat future as current', async () => {
    mockedApi.business.mockResolvedValueOnce({
      business: { id: 'biz-sched', name: 'Scheduled Cafe', slug: 'scheduled-cafe', currency: 'PKR' },
      billing_status: 'active',
      overview: {
        period: { start: '2026-10-01T00:00:00Z', end: '2026-11-01T00:00:00Z', label: 'October 2026' },
        orders_handled: 10,
        eligible_order_value: money(100000, 'Rs. 1,000.00'),
        current_fee_rate: { configured: true, basis_points: 800, percent: '8.00%', effective_from: '2026-08-01T00:00:00Z' },
        estimated_charges: money(8000, 'Rs. 80.00'),
        pricing_explanation: 'Standard Pay As You Go',
      },
      current_pricing_version: {
        id: 'pv-active',
        version: 1,
        billing_model: 'percentage',
        rate_basis_points: 800,
        percent: '8.00%',
        minimum_fee_minor: null,
        maximum_fee_minor: null,
        billable_sources: ['web'],
        eligible_value_components: ['items'],
        discount_treatment: 'after_discount',
        charge_trigger: 'completed',
        billing_cycle: 'per_order',
        currency: 'PKR',
        effective_from: '2026-08-01T00:00:00Z',
        effective_until: '2099-01-01T00:00:00Z',
        created_by: 'admin-1',
        created_at: '2026-08-01T00:00:00Z',
        used: true,
      },
      pricing_versions: [
        {
          id: 'pv-future',
          version: 2,
          billing_model: 'percentage',
          rate_basis_points: 1500,
          percent: '15.00%',
          minimum_fee_minor: null,
          maximum_fee_minor: null,
          billable_sources: ['web', 'table_qr'],
          eligible_value_components: ['items', 'delivery'],
          discount_treatment: 'after_discount',
          charge_trigger: 'completed',
          billing_cycle: 'per_order',
          currency: 'PKR',
          effective_from: '2099-01-01T00:00:00Z',
          effective_until: null,
          created_by: 'admin-1',
          created_at: '2026-10-01T00:00:00Z',
          used: false,
        },
        {
          id: 'pv-active',
          version: 1,
          billing_model: 'percentage',
          rate_basis_points: 800,
          percent: '8.00%',
          minimum_fee_minor: null,
          maximum_fee_minor: null,
          billable_sources: ['web'],
          eligible_value_components: ['items'],
          discount_treatment: 'after_discount',
          charge_trigger: 'completed',
          billing_cycle: 'per_order',
          currency: 'PKR',
          effective_from: '2026-08-01T00:00:00Z',
          effective_until: '2099-01-01T00:00:00Z',
          created_by: 'admin-1',
          created_at: '2026-08-01T00:00:00Z',
          used: true,
        },
      ],
    });

    await renderComponent('/admin/finance?section=restaurants&business_id=biz-sched&detail_tab=settings');

    // Current Rate displays 8.00%, NOT 15.00%
    expect(document.body.textContent).toContain('8.00%');
    expect(document.body.textContent).toContain('v1');

    // History table badges
    expect(document.body.textContent).toContain('Scheduled');
    expect(document.body.textContent).toContain('Current');

    // Future scheduled notice is present
    expect(document.body.textContent).toContain('Future Scheduled Pricing Active');
  });

  it('17. Detail Settings: initial Set Fee Rate dialog starts completely unselected and keeps Save disabled until all required policies are chosen', async () => {
    mockedApi.business.mockResolvedValueOnce({
      business: { id: 'biz-unconfigured', name: 'Fresh Cafe', slug: 'fresh-cafe', currency: 'PKR' },
      billing_status: 'active',
      overview: {
        period: { start: '2026-10-01T00:00:00Z', end: '2026-11-01T00:00:00Z', label: 'October 2026' },
        orders_handled: 0,
        eligible_order_value: money(0, 'Rs. 0.00'),
        current_fee_rate: { configured: false, basis_points: null, percent: null, effective_from: null },
        estimated_charges: money(0, 'Rs. 0.00'),
        pricing_explanation: 'Not configured',
      },
      current_pricing_version: null,
      pricing_versions: [],
    });

    await renderComponent('/admin/finance?section=restaurants&business_id=biz-unconfigured&detail_tab=settings');

    expect(document.body.textContent).toContain('Not configured');
    expect(document.body.textContent).toContain('None');

    const setRateBtn = Array.from(document.querySelectorAll('button')).find(
      (b) => b.textContent?.includes('Set Fee Rate')
    );
    expect(setRateBtn).toBeDefined();

    await act(async () => {
      setRateBtn?.click();
    });

    // Check rate starts blank
    const rateInput = document.querySelector('input[placeholder="e.g. 10 or 2.75"]') as HTMLInputElement;
    expect(rateInput).toBeDefined();
    expect(rateInput.value).toBe('');

    // Check sources start empty / unchecked
    const checkboxes = Array.from(document.querySelectorAll('[role="dialog"] input[type="checkbox"]')) as HTMLInputElement[];
    expect(checkboxes.length).toBeGreaterThan(0);
    checkboxes.forEach((cb) => expect(cb.checked).toBe(false));

    // Check value components and discount treatment start unselected (empty string)
    const compSelect = document.querySelector('select[aria-label="Eligible Value Components"]') as HTMLSelectElement;
    expect(compSelect.value).toBe('');

    const discountSelect = document.querySelector('select[aria-label="Discount Treatment"]') as HTMLSelectElement;
    expect(discountSelect.value).toBe('');

    // Save Rate button should be disabled initially
    const saveBtn = Array.from(document.querySelectorAll('button')).find(
      (b) => b.textContent?.includes('Save Rate')
    );
    expect(saveBtn).toBeDefined();
    expect(saveBtn?.hasAttribute('disabled')).toBe(true);

    const setNativeValue = (element: HTMLInputElement | HTMLSelectElement, value: string) => {
      const proto = element instanceof HTMLInputElement ? window.HTMLInputElement.prototype : window.HTMLSelectElement.prototype;
      const valueSetter = Object.getOwnPropertyDescriptor(proto, 'value')?.set;
      valueSetter?.call(element, value);
      element.dispatchEvent(new Event('input', { bubbles: true }));
      element.dispatchEvent(new Event('change', { bubbles: true }));
    };

    // B. Selecting rate + source only: Save still disabled
    await act(async () => {
      setNativeValue(rateInput, '5.0');
      checkboxes[0].click();
    });
    expect(saveBtn?.hasAttribute('disabled')).toBe(true);

    // C. Selecting all required policies: Save becomes enabled
    await act(async () => {
      setNativeValue(compSelect, 'items_delivery');
      setNativeValue(discountSelect, 'after_discount');
    });
    expect(saveBtn?.hasAttribute('disabled')).toBe(false);
  });

  it('18. Detail Settings: superseding preserves current active configuration and sends exact basis points', async () => {
    mockedApi.supersedePricing.mockResolvedValueOnce({
      id: 'pv-2',
      version: 2,
      billing_model: 'percentage',
      rate_basis_points: 1250,
      percent: '12.50%',
      minimum_fee_minor: null,
      maximum_fee_minor: null,
      billable_sources: ['web'],
      eligible_value_components: ['items'],
      discount_treatment: 'after_discount',
      charge_trigger: 'completed',
      billing_cycle: 'per_order',
      currency: 'PKR',
      effective_from: '2026-10-15T00:00:00Z',
      effective_until: null,
      created_by: 'admin-1',
      created_at: '2026-10-15T00:00:00Z',
      used: false,
    });

    await renderComponent('/admin/finance?section=restaurants&business_id=biz-1&detail_tab=settings');

    const changeRateBtn = Array.from(document.querySelectorAll('button')).find(
      (b) => b.textContent?.includes('Change Fee Rate')
    );
    expect(changeRateBtn).toBeDefined();

    await act(async () => {
      changeRateBtn?.click();
    });

    const setNativeValue = (element: HTMLInputElement, value: string) => {
      const valueSetter = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value')?.set;
      valueSetter?.call(element, value);
      element.dispatchEvent(new Event('input', { bubbles: true }));
      element.dispatchEvent(new Event('change', { bubbles: true }));
    };

    const rateInput = document.querySelector('input[placeholder="e.g. 10 or 2.75"]') as HTMLInputElement;
    expect(rateInput).toBeDefined();

    await act(async () => {
      setNativeValue(rateInput, '12.5');
    });

    const reasonInput = document.querySelector('input[placeholder="e.g. Renegotiated contract tier..."]') as HTMLInputElement;
    expect(reasonInput).toBeDefined();

    await act(async () => {
      setNativeValue(reasonInput, 'Updated tier terms');
    });

    const supersedeBtn = Array.from(document.querySelectorAll('button')).find(
      (b) => b.textContent?.includes('Supersede Rate')
    );
    expect(supersedeBtn).toBeDefined();

    await act(async () => {
      supersedeBtn?.click();
    });

    for (let i = 0; i < 4; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 20));
      });
    }

    expect(mockedApi.supersedePricing).toHaveBeenCalledWith(
      'biz-1',
      expect.objectContaining({
        rate_basis_points: 1250,
        reason: 'Updated tier terms',
        billable_sources: ['web'],
        eligible_value_components: ['items'],
        discount_treatment: 'after_discount',
        currency: 'PKR',
      })
    );
  });

  it('19. Detail Settings: creating initial pricing with Items + Delivery sends canonical eligible_value_components array [items, delivery] and never items_delivery string', async () => {
    mockedApi.business.mockResolvedValueOnce({
      business: { id: 'biz-unconfigured', name: 'Fresh Cafe', slug: 'fresh-cafe', currency: 'PKR' },
      billing_status: 'active',
      overview: {
        period: { start: '2026-10-01T00:00:00Z', end: '2026-11-01T00:00:00Z', label: 'October 2026' },
        orders_handled: 0,
        eligible_order_value: money(0, 'Rs. 0.00'),
        current_fee_rate: { configured: false, basis_points: null, percent: null, effective_from: null },
        estimated_charges: money(0, 'Rs. 0.00'),
        pricing_explanation: 'Not configured',
      },
      current_pricing_version: null,
      pricing_versions: [],
    });

    mockedApi.createPricing.mockResolvedValueOnce({
      id: 'pv-1',
      version: 1,
      billing_model: 'percentage',
      rate_basis_points: 500,
      percent: '5.00%',
      minimum_fee_minor: null,
      maximum_fee_minor: null,
      billable_sources: ['web', 'whatsapp_ai'],
      eligible_value_components: ['items', 'delivery'],
      discount_treatment: 'after_discount',
      charge_trigger: 'completed',
      billing_cycle: 'per_order',
      currency: 'PKR',
      effective_from: '2026-10-15T00:00:00Z',
      effective_until: null,
      created_by: 'admin-1',
      created_at: '2026-10-15T00:00:00Z',
      used: false,
    });

    await renderComponent('/admin/finance?section=restaurants&business_id=biz-unconfigured&detail_tab=settings');

    const setRateBtn = Array.from(document.querySelectorAll('button')).find(
      (b) => b.textContent?.includes('Set Fee Rate')
    );
    expect(setRateBtn).toBeDefined();

    await act(async () => {
      setRateBtn?.click();
    });

    const setNativeValue = (element: HTMLInputElement | HTMLSelectElement, value: string) => {
      const proto = element instanceof HTMLInputElement ? window.HTMLInputElement.prototype : window.HTMLSelectElement.prototype;
      const valueSetter = Object.getOwnPropertyDescriptor(proto, 'value')?.set;
      valueSetter?.call(element, value);
      element.dispatchEvent(new Event('input', { bubbles: true }));
      element.dispatchEvent(new Event('change', { bubbles: true }));
    };

    const rateInput = document.querySelector('input[placeholder="e.g. 10 or 2.75"]') as HTMLInputElement;
    expect(rateInput).toBeDefined();

    await act(async () => {
      setNativeValue(rateInput, '5.0');
    });

    const checkboxes = Array.from(document.querySelectorAll('[role="dialog"] input[type="checkbox"]')) as HTMLInputElement[];
    const webCheck = checkboxes.find((c) => c.parentElement?.textContent?.includes('Web Storefront'));
    const waCheck = checkboxes.find((c) => c.parentElement?.textContent?.includes('WhatsApp AI'));

    await act(async () => {
      webCheck?.click();
      waCheck?.click();
    });

    const compSelect = document.querySelector('select[aria-label="Eligible Value Components"]') as HTMLSelectElement;
    await act(async () => {
      setNativeValue(compSelect, 'items_delivery');
    });

    const discountSelect = document.querySelector('select[aria-label="Discount Treatment"]') as HTMLSelectElement;
    await act(async () => {
      setNativeValue(discountSelect, 'after_discount');
    });

    const saveBtn = Array.from(document.querySelectorAll('button')).find(
      (b) => b.textContent?.includes('Save Rate')
    );
    expect(saveBtn).toBeDefined();

    await act(async () => {
      saveBtn?.click();
    });

    for (let i = 0; i < 4; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 20));
      });
    }

    expect(mockedApi.createPricing).toHaveBeenCalledWith(
      'biz-unconfigured',
      expect.objectContaining({
        rate_basis_points: 500,
        billable_sources: ['web', 'whatsapp_ai'],
        eligible_value_components: ['items', 'delivery'],
        discount_treatment: 'after_discount',
        currency: 'PKR',
      })
    );
    const sentComponents = (mockedApi.createPricing.mock.lastCall?.[1] as any).eligible_value_components;
    expect(sentComponents).toEqual(['items', 'delivery']);
    expect(sentComponents).not.toContain('items_delivery');
  });

  it('20. Detail Settings: selecting Total value component sends [total]', async () => {
    mockedApi.business.mockResolvedValueOnce({
      business: { id: 'biz-unconfigured', name: 'Fresh Cafe', slug: 'fresh-cafe', currency: 'PKR' },
      billing_status: 'active',
      overview: {
        period: { start: '2026-10-01T00:00:00Z', end: '2026-11-01T00:00:00Z', label: 'October 2026' },
        orders_handled: 0,
        eligible_order_value: money(0, 'Rs. 0.00'),
        current_fee_rate: { configured: false, basis_points: null, percent: null, effective_from: null },
        estimated_charges: money(0, 'Rs. 0.00'),
        pricing_explanation: 'Not configured',
      },
      current_pricing_version: null,
      pricing_versions: [],
    });

    mockedApi.createPricing.mockResolvedValueOnce({
      id: 'pv-1',
      version: 1,
      billing_model: 'percentage',
      rate_basis_points: 300,
      percent: '3.00%',
      minimum_fee_minor: null,
      maximum_fee_minor: null,
      billable_sources: ['web'],
      eligible_value_components: ['total'],
      discount_treatment: 'after_discount',
      charge_trigger: 'completed',
      billing_cycle: 'per_order',
      currency: 'PKR',
      effective_from: '2026-10-15T00:00:00Z',
      effective_until: null,
      created_by: 'admin-1',
      created_at: '2026-10-15T00:00:00Z',
      used: false,
    });

    await renderComponent('/admin/finance?section=restaurants&business_id=biz-unconfigured&detail_tab=settings');

    const setRateBtn = Array.from(document.querySelectorAll('button')).find(
      (b) => b.textContent?.includes('Set Fee Rate')
    );

    await act(async () => {
      setRateBtn?.click();
    });

    const setNativeValue = (element: HTMLInputElement | HTMLSelectElement, value: string) => {
      const proto = element instanceof HTMLInputElement ? window.HTMLInputElement.prototype : window.HTMLSelectElement.prototype;
      const valueSetter = Object.getOwnPropertyDescriptor(proto, 'value')?.set;
      valueSetter?.call(element, value);
      element.dispatchEvent(new Event('input', { bubbles: true }));
      element.dispatchEvent(new Event('change', { bubbles: true }));
    };

    const rateInput = document.querySelector('input[placeholder="e.g. 10 or 2.75"]') as HTMLInputElement;
    await act(async () => {
      setNativeValue(rateInput, '3');
    });

    const checkboxes = Array.from(document.querySelectorAll('[role="dialog"] input[type="checkbox"]')) as HTMLInputElement[];
    const webCheck = checkboxes.find((c) => c.parentElement?.textContent?.includes('Web Storefront'));
    await act(async () => {
      webCheck?.click();
    });

    const compSelect = document.querySelector('select[aria-label="Eligible Value Components"]') as HTMLSelectElement;
    expect(compSelect).toBeDefined();

    await act(async () => {
      setNativeValue(compSelect, 'total');
    });

    const discountSelect = document.querySelector('select[aria-label="Discount Treatment"]') as HTMLSelectElement;
    await act(async () => {
      setNativeValue(discountSelect, 'after_discount');
    });

    const saveBtn = Array.from(document.querySelectorAll('button')).find(
      (b) => b.textContent?.includes('Save Rate')
    );

    await act(async () => {
      saveBtn?.click();
    });

    for (let i = 0; i < 4; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 20));
      });
    }

    expect(mockedApi.createPricing).toHaveBeenCalledWith(
      'biz-unconfigured',
      expect.objectContaining({
        rate_basis_points: 300,
        billable_sources: ['web'],
        eligible_value_components: ['total'],
        discount_treatment: 'after_discount',
      })
    );
  });

  it('21. Detail Settings: future-only scheduled pricing (current_pricing_version=null) disables Set Fee Rate and shows scheduled warning', async () => {
    mockedApi.business.mockResolvedValueOnce({
      business: { id: 'biz-future-only', name: 'Future Cafe', slug: 'future-cafe', currency: 'PKR' },
      billing_status: 'active',
      overview: {
        period: { start: '2026-10-01T00:00:00Z', end: '2026-11-01T00:00:00Z', label: 'October 2026' },
        orders_handled: 0,
        eligible_order_value: money(0, 'Rs. 0.00'),
        current_fee_rate: { configured: false, basis_points: null, percent: null, effective_from: null },
        estimated_charges: money(0, 'Rs. 0.00'),
        pricing_explanation: 'Not configured',
      },
      current_pricing_version: null,
      pricing_versions: [
        {
          id: 'pv-future-1',
          version: 1,
          billing_model: 'percentage',
          rate_basis_points: 750,
          percent: '7.50%',
          minimum_fee_minor: null,
          maximum_fee_minor: null,
          billable_sources: ['web'],
          eligible_value_components: ['items'],
          discount_treatment: 'after_discount',
          charge_trigger: 'completed',
          billing_cycle: 'per_order',
          currency: 'PKR',
          effective_from: '2099-01-01T00:00:00Z',
          effective_until: null,
          created_by: 'admin-1',
          created_at: '2026-10-01T00:00:00Z',
          used: false,
        },
      ],
    });

    await renderComponent('/admin/finance?section=restaurants&business_id=biz-future-only&detail_tab=settings');

    // Warning is visible
    expect(document.body.textContent).toContain('Future Scheduled Pricing Active');
    expect(document.body.textContent).toContain('v1 (7.50%)');

    // Set Fee Rate button is disabled
    const setRateBtn = Array.from(document.querySelectorAll('button')).find(
      (b) => b.textContent?.includes('Set Fee Rate')
    );
    expect(setRateBtn).toBeDefined();
    expect(setRateBtn?.hasAttribute('disabled')).toBe(true);

    // createPricing should never have been called
    expect(mockedApi.createPricing).not.toHaveBeenCalled();
  });

  it('22. Detail Settings: exact optional money parser converts valid decimals to minor units and creates pricing', async () => {
    mockedApi.business.mockResolvedValueOnce({
      business: { id: 'biz-unconfigured', name: 'Fresh Cafe', slug: 'fresh-cafe', currency: 'PKR' },
      billing_status: 'active',
      overview: {
        period: { start: '2026-10-01T00:00:00Z', end: '2026-11-01T00:00:00Z', label: 'October 2026' },
        orders_handled: 0,
        eligible_order_value: money(0, 'Rs. 0.00'),
        current_fee_rate: { configured: false, basis_points: null, percent: null, effective_from: null },
        estimated_charges: money(0, 'Rs. 0.00'),
        pricing_explanation: 'Not configured',
      },
      current_pricing_version: null,
      pricing_versions: [],
    });

    mockedApi.createPricing.mockResolvedValueOnce({
      id: 'pv-1',
      version: 1,
      billing_model: 'percentage',
      rate_basis_points: 500,
      percent: '5.00%',
      minimum_fee_minor: 1050,
      maximum_fee_minor: 5005,
      billable_sources: ['web'],
      eligible_value_components: ['items'],
      discount_treatment: 'after_discount',
      charge_trigger: 'completed',
      billing_cycle: 'per_order',
      currency: 'PKR',
      effective_from: '2026-10-15T00:00:00Z',
      effective_until: null,
      created_by: 'admin-1',
      created_at: '2026-10-15T00:00:00Z',
      used: false,
    });

    await renderComponent('/admin/finance?section=restaurants&business_id=biz-unconfigured&detail_tab=settings');

    const setRateBtn = Array.from(document.querySelectorAll('button')).find(
      (b) => b.textContent?.includes('Set Fee Rate')
    );
    await act(async () => {
      setRateBtn?.click();
    });

    const setNativeValue = (element: HTMLInputElement | HTMLSelectElement, value: string) => {
      const proto = element instanceof HTMLInputElement ? window.HTMLInputElement.prototype : window.HTMLSelectElement.prototype;
      const valueSetter = Object.getOwnPropertyDescriptor(proto, 'value')?.set;
      valueSetter?.call(element, value);
      element.dispatchEvent(new Event('input', { bubbles: true }));
      element.dispatchEvent(new Event('change', { bubbles: true }));
    };

    const rateInput = document.querySelector('input[placeholder="e.g. 10 or 2.75"]') as HTMLInputElement;
    await act(async () => {
      setNativeValue(rateInput, '5.0');
    });

    const checkboxes = Array.from(document.querySelectorAll('[role="dialog"] input[type="checkbox"]')) as HTMLInputElement[];
    const webCheck = checkboxes.find((c) => c.parentElement?.textContent?.includes('Web Storefront'));
    await act(async () => {
      webCheck?.click();
    });

    const compSelect = document.querySelector('select[aria-label="Eligible Value Components"]') as HTMLSelectElement;
    await act(async () => {
      setNativeValue(compSelect, 'items');
    });

    const discountSelect = document.querySelector('select[aria-label="Discount Treatment"]') as HTMLSelectElement;
    await act(async () => {
      setNativeValue(discountSelect, 'after_discount');
    });

    const minFeeInput = document.querySelector('input[placeholder="e.g. 10.00"]') as HTMLInputElement;
    const maxFeeInput = document.querySelector('input[placeholder="e.g. 500.00"]') as HTMLInputElement;

    await act(async () => {
      setNativeValue(minFeeInput, '10.5');
      setNativeValue(maxFeeInput, '50.05');
    });

    const saveBtn = Array.from(document.querySelectorAll('button')).find(
      (b) => b.textContent?.includes('Save Rate')
    );

    await act(async () => {
      saveBtn?.click();
    });

    for (let i = 0; i < 4; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 20));
      });
    }

    expect(mockedApi.createPricing).toHaveBeenCalledWith(
      'biz-unconfigured',
      expect.objectContaining({
        rate_basis_points: 500,
        billable_sources: ['web'],
        eligible_value_components: ['items'],
        discount_treatment: 'after_discount',
        minimum_fee_minor: 1050,
        maximum_fee_minor: 5005,
      })
    );
  });
});
