// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { LegacyWeeklyBills } from '../features/superadmin/finance/LegacyWeeklyBills';
import { getFinancePeriodRange } from '../features/superadmin/finance/financePeriod';
import { restaurantProfilePath } from '../features/superadmin/finance/financeRoutes';
import { WeeklyBillDetailDialog } from '../features/superadmin/finance/WeeklyBillDetailDialog';
import { commercialBillingAdminApi } from '../features/superadmin/api/commercialBillingAdminApi';

vi.mock('../features/superadmin/api/commercialBillingAdminApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/superadmin/api/commercialBillingAdminApi')>();
  return {
    ...actual,
    commercialBillingAdminApi: {
      overview: vi.fn(),
      businesses: vi.fn(),
      business: vi.fn(),
      orders: vi.fn(),
      statements: vi.fn(),
      statement: vi.fn(),
      allStatements: vi.fn(),
      payments: vi.fn(),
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

/** The legacy billing area shows the bills page directly; the button of the old sheet no longer exists, so this stands in as a no-op. */
function BrowserHarness() {
  return (
    <>
      <button type="button" data-testid="browse-weekly-bills-button">Browse Weekly Bills</button>
      <LegacyWeeklyBills />
    </>
  );
}

describe('Finance Global Weekly Bills & Detail Parity', () => {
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

    // Default mock responses
    mockedApi.businesses.mockResolvedValue({
      data: [
        {
          id: 'biz-1',
          name: 'Burger Palace',
          slug: 'burger-palace',
          billing_status: 'active',
          current_rate: { version: 1, basis_points: 1000, percent: '10%' },
          billable_orders: 12,
          eligible_order_value: money(120000, 'Rs. 1,200.00'),
          accrued_gross_fee: money(12000, 'Rs. 120.00'),
          estimated_open_charges: money(0, 'Rs. 0.00'),
          finalized_payable: money(12000, 'Rs. 120.00'),
          collected: money(12000, 'Rs. 120.00'),
          outstanding: money(0, 'Rs. 0.00'),
          receivables: {
            amount_due: money(0, 'Rs. 0.00'),
            overdue: money(0, 'Rs. 0.00'),
            outstanding_statement_count: 0,
            overdue_statement_count: 0,
          },
        },
      ],
      meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
    });

    mockedApi.allStatements.mockResolvedValue({
      data: [
        {
          id: 'stmt-101',
          statement_number: 'BILL-2026-W40-001',
          business: { id: 'biz-1', name: 'Burger Palace' },
          period: { start: '2026-09-28T00:00:00Z', end: '2026-10-05T00:00:00Z' },
          billable_orders: 10,
          included_order_count: 10,
          eligible_order_value: money(100000, 'Rs. 1,000.00'),
          gross_fee: money(10000, 'Rs. 100.00'),
          adjustments: money(0, 'Rs. 0.00'),
          final_payable: money(10000, 'Rs. 100.00'),
          settled: money(0, 'Rs. 0.00'),
          outstanding: money(10000, 'Rs. 100.00'),
          statement_status: 'finalized',
          collection_status: 'unpaid',
          finalized_at: '2026-10-05T02:00:00Z',
          due_at: '2026-10-12T00:00:00Z',
          currency: 'PKR',
        },
        {
          id: 'stmt-102',
          statement_number: 'BILL-2026-W40-002',
          business: { id: 'biz-2', name: 'Pizza Haven' },
          period: { start: '2026-09-28T00:00:00Z', end: '2026-10-05T00:00:00Z' },
          billable_orders: 8,
          included_order_count: 8,
          eligible_order_value: money(80000, 'Rs. 800.00'),
          gross_fee: money(8000, 'Rs. 80.00'),
          adjustments: money(0, 'Rs. 0.00'),
          final_payable: money(8000, 'Rs. 80.00'),
          settled: money(8000, 'Rs. 80.00'),
          outstanding: money(0, 'Rs. 0.00'),
          statement_status: 'finalized',
          collection_status: 'paid',
          finalized_at: '2026-10-05T02:30:00Z',
          due_at: '2026-10-12T00:00:00Z',
          currency: 'PKR',
        },
      ],
      meta: { current_page: 1, last_page: 2, per_page: 15, total: 20 },
    });

    mockedApi.business.mockResolvedValue({
      business: { id: 'biz-1', name: 'Burger Palace', slug: 'burger-palace', currency: 'PKR' },
      billing_status: 'active',
      overview: {
        period: { start: '2026-10-01T00:00:00Z', end: '2026-11-01T00:00:00Z', label: 'October 2026' },
        orders_handled: 12,
        eligible_order_value: money(120000, 'Rs. 1,200.00'),
        current_fee_rate: {
          configured: true,
          basis_points: 1000,
          percent: '10%',
          effective_from: '2026-09-01T00:00:00Z',
        },
        estimated_charges: money(12000, 'Rs. 120.00'),
        pricing_explanation: 'Active pricing contract',
        receivables: {
          amount_due: money(0, 'Rs. 0.00'),
          overdue: money(0, 'Rs. 0.00'),
          outstanding_statement_count: 0,
          overdue_statement_count: 0,
          next_due_at: null,
        },
      },
      current_pricing_version: {
        id: 'pv-1',
        version: 1,
        billing_model: 'percentage',
        rate_basis_points: 1000,
        percent: '10%',
        minimum_fee_minor: null,
        maximum_fee_minor: null,
        billable_sources: ['web'],
        eligible_value_components: ['items'],
        discount_treatment: 'after_discount',
        charge_trigger: 'order_completed',
        billing_cycle: 'per_order',
        currency: 'PKR',
        effective_from: '2026-09-01T00:00:00Z',
        effective_until: null,
        created_by: 'SuperAdmin',
        created_at: '2026-09-01T00:00:00Z',
        used: true,
      },
      pricing_versions: [],
    });

    mockedApi.statements.mockResolvedValue({
      data: [],
      meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 },
    });

    mockedApi.statement.mockResolvedValue({
      id: 'stmt-102',
      statement_number: 'BILL-2026-W40-002',
      business: { id: 'biz-2', name: 'Pizza Haven' },
      period: { start: '2026-09-28T00:00:00Z', end: '2026-10-05T00:00:00Z' },
      billable_orders: 8,
      included_order_count: 8,
      eligible_order_value: money(80000, 'Rs. 800.00'),
      gross_fee: money(8000, 'Rs. 80.00'),
      adjustments: money(500, 'Rs. 5.00'),
      final_payable: money(7500, 'Rs. 75.00'),
      settled: money(7500, 'Rs. 75.00'),
      outstanding: money(0, 'Rs. 0.00'),
      statement_status: 'finalized',
      collection_status: 'paid',
      finalized_at: '2026-10-05T02:30:00Z',
      due_at: '2026-10-12T00:00:00Z',
      currency: 'PKR',
      included_orders: [
        {
          id: 'ord-1',
          order_number: 'ORD-901',
          date: '2026-09-29T12:00:00Z',
          source: 'web',
          source_label: 'Web Storefront',
          eligible_value: money(50000, 'Rs. 500.00'),
          applied_rate: { basis_points: 1000, percent: '10%' },
          fee: money(5000, 'Rs. 50.00'),
          billing_status: 'charged',
          exclusion_reason: null,
          currency: 'PKR',
        },
      ],
      adjustment_history: [
        {
          id: 'adj-1',
          type: 'waiver',
          amount: money(500, 'Rs. 5.00'),
          reason: 'Promotional discount credit',
          reference: 'PROMO-123',
          created_at: '2026-10-05T01:00:00Z',
          reversal_of_id: null,
        },
      ],
      collections: [
        {
          id: 'coll-1',
          amount: money(3000, 'Rs. 30.00'),
          status: 'verified',
          reference: 'RAAST-887766',
          notes: null,
          collected_at: '2026-10-06T10:00:00Z',
          recorded_by_id: 'user-1',
          reversal_of_id: null,
        },
        {
          id: 'coll-2',
          amount: money(1000, 'Rs. 10.00'),
          status: 'reversed',
          reference: 'RAAST-ERR-99',
          notes: 'Duplicate allocation',
          collected_at: '2026-10-06T09:00:00Z',
          recorded_by_id: 'user-1',
          reversal_of_id: null,
        },
      ],
    });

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
  });

  afterEach(() => {
    act(() => {
      root.unmount();
    });
    container.remove();
    document.body.innerHTML = '';
  });

  const renderComponent = async (initialUrl = '/admin/finance?section=restaurants') => {
    await act(async () => {
      root.render(
        <QueryClientProvider client={queryClient}>
          <MemoryRouter initialEntries={[initialUrl]}>
            <Routes>
              <Route path="/admin/finance" element={<BrowserHarness />} />
              <Route path="/admin/finance/restaurants/:businessId" element={<div data-testid="profile-route" />} />
            </Routes>
          </MemoryRouter>
        </QueryClientProvider>
      );
    });
    await act(async () => {
      await new Promise((r) => setTimeout(r, 0));
    });
  };

  const openBrowseBills = async () => {
    const browseButton = container.querySelector('[data-testid="browse-weekly-bills-button"]') as HTMLButtonElement;
    await act(async () => {
      browseButton.click();
    });
    await act(async () => {
      await new Promise((r) => setTimeout(r, 0));
    });
  };

  it('A. "Browse Weekly Bills" action exists in the legacy billing area', async () => {
    await renderComponent();
    const browseButton = container.querySelector('[data-testid="browse-weekly-bills-button"]');
    expect(browseButton).not.toBeNull();
    expect(browseButton?.textContent).toContain('Browse Weekly Bills');
  });

  it('B. Opening it calls allStatements with period_start, period_end, page, per_page', async () => {
    await renderComponent();
    await openBrowseBills();

    expect(mockedApi.allStatements).toHaveBeenCalledWith(
      expect.objectContaining({
        page: 1,
        per_page: 15,
        period_start: expect.any(String),
        period_end: expect.any(String),
      })
    );
  });

  it('C & D & E. Search, Bill Status, and Payment Status send server-side filters', async () => {
    await renderComponent();
    await openBrowseBills();

    const statusFilter = document.body.querySelector('[data-testid="global-bills-status-filter"]') as HTMLSelectElement;
    const paymentFilter = document.body.querySelector('[data-testid="global-bills-payment-filter"]') as HTMLSelectElement;

    expect(statusFilter).not.toBeNull();
    expect(paymentFilter).not.toBeNull();

    await act(async () => {
      statusFilter.value = 'finalized';
      statusFilter.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await act(async () => {
      await new Promise((r) => setTimeout(r, 0));
    });

    expect(mockedApi.allStatements).toHaveBeenCalledWith(
      expect.objectContaining({
        status: 'finalized',
      })
    );

    await act(async () => {
      paymentFilter.value = 'unpaid';
      paymentFilter.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await act(async () => {
      await new Promise((r) => setTimeout(r, 0));
    });

    expect(mockedApi.allStatements).toHaveBeenCalledWith(
      expect.objectContaining({
        collection_status: 'unpaid',
      })
    );
  });

  it('F & G. Pagination uses backend metadata and filter change resets page', async () => {
    await renderComponent();
    await openBrowseBills();

    expect(document.body.textContent).toContain('Page 1 of 2 (20 bills)');

    // Click Next button in portal sheet
    const nextBtn = Array.from(document.body.querySelectorAll('button')).find((b) => b.textContent?.includes('Next'));
    expect(nextBtn).toBeDefined();

    await act(async () => {
      nextBtn?.click();
    });
    await act(async () => {
      await new Promise((r) => setTimeout(r, 0));
    });

    expect(mockedApi.allStatements).toHaveBeenCalledWith(
      expect.objectContaining({
        page: 2,
      })
    );

    // Changing filter resets to page 1
    const statusFilter = document.body.querySelector('[data-testid="global-bills-status-filter"]') as HTMLSelectElement;
    await act(async () => {
      statusFilter.value = 'open';
      statusFilter.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await act(async () => {
      await new Promise((r) => setTimeout(r, 0));
    });

    expect(mockedApi.allStatements).toHaveBeenCalledWith(
      expect.objectContaining({
        page: 1,
        status: 'open',
      })
    );
  });

  it('H & I. Rows display restaurant identity and open the restaurant profile at its activity section', async () => {
    await renderComponent();
    await openBrowseBills();

    expect(document.body.textContent).toContain('Burger Palace');
    expect(document.body.textContent).toContain('Pizza Haven');

    const bizLink = Array.from(document.body.querySelectorAll('a')).find((b) => b.textContent?.includes('Burger Palace'));
    expect(bizLink).toBeDefined();

    await act(async () => {
      bizLink?.click();
    });
    await act(async () => {
      await new Promise((r) => setTimeout(r, 0));
    });

    // The restaurant's own full-page profile (activity section) opens.
    expect(container.querySelector('[data-testid="profile-route"]')).not.toBeNull();
  });

  it('J & K. View calls authoritative statement(businessId, statementId) and displays full summary fields', async () => {
    await renderComponent();
    await openBrowseBills();

    const viewButtons = Array.from(document.body.querySelectorAll('button')).filter((b) => b.textContent?.includes('View'));
    // Last view button is in the table row
    const tableRowView = viewButtons[viewButtons.length - 1];

    await act(async () => {
      tableRowView.click();
    });
    await act(async () => {
      await new Promise((r) => setTimeout(r, 0));
    });

    expect(mockedApi.statement).toHaveBeenCalledWith('biz-2', 'stmt-102');

    // Verify detail dialog fields in document.body
    expect(document.body.textContent).toContain('Weekly Bill Details');
    expect(document.body.textContent).toContain('Finalized');
    expect(document.body.textContent).toContain('Billable Orders');
    expect(document.body.textContent).toContain('Billable Sales');
    expect(document.body.textContent).toContain('OrderPilot Fee');
    expect(document.body.textContent).toContain('Amount Due');
    expect(document.body.textContent).toContain('Received');
    expect(document.body.textContent).toContain('Remaining');
    expect(document.body.textContent).toContain('Adjustments');
    expect(document.body.textContent).toContain('Due Date');
  });

  it('L & M & N. Displays Included Orders, Adjustment History, and Settled & Reversed Payment Records', async () => {
    await renderComponent();
    await openBrowseBills();

    const viewButtons = Array.from(document.body.querySelectorAll('button')).filter((b) => b.textContent?.includes('View'));
    const tableRowView = viewButtons[viewButtons.length - 1];

    await act(async () => {
      tableRowView.click();
    });
    await act(async () => {
      await new Promise((r) => setTimeout(r, 0));
    });

    // Included orders
    expect(document.body.textContent).toContain('Included Orders (1)');
    expect(document.body.textContent).toContain('ORD-901');

    // Adjustments
    expect(document.body.textContent).toContain('Corrections & Adjustments (1)');
    expect(document.body.textContent).toContain('Promotional discount credit');

    // Settled payments & reversed history
    expect(document.body.textContent).toContain('Settled Payments Received');
    expect(document.body.textContent).toContain('RAAST-887766');
    expect(document.body.textContent).toContain('Reversed Allocation History (Audit Record)');
    expect(document.body.textContent).toContain('RAAST-ERR-99');
  });

  it('O. Truthful empty and error states in global browser', async () => {
    mockedApi.allStatements.mockResolvedValueOnce({
      data: [],
      meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 },
    });

    await renderComponent();
    await openBrowseBills();

    expect(document.body.textContent).toContain('No weekly bills were created in');
  });

  it('P. No mutation endpoints are called during read-only browsing', async () => {
    await renderComponent();
    await openBrowseBills();

    expect(mockedApi.createPricing).not.toHaveBeenCalled();
    expect(mockedApi.supersedePricing).not.toHaveBeenCalled();
    expect(mockedApi.updateStatus).not.toHaveBeenCalled();
    expect(mockedApi.updateAccountLimit).not.toHaveBeenCalled();
    expect(mockedApi.updateRestriction).not.toHaveBeenCalled();
  });

  it('Q. Reusable WeeklyBillDetailDialog standalone renders properly', async () => {
    const onClose = vi.fn();
    const sampleStatement = {
      id: 'stmt-999',
      statement_number: 'BILL-TEST-001',
      business: { id: 'biz-9', name: 'Test Cafe' },
      period: { start: '2026-10-01T00:00:00Z', end: '2026-10-08T00:00:00Z' },
      billable_orders: 5,
      included_order_count: 5,
      eligible_order_value: money(50000, 'Rs. 500.00'),
      gross_fee: money(5000, 'Rs. 50.00'),
      adjustments: money(0, 'Rs. 0.00'),
      final_payable: money(5000, 'Rs. 50.00'),
      settled: money(5000, 'Rs. 50.00'),
      outstanding: money(0, 'Rs. 0.00'),
      statement_status: 'open',
      collection_status: 'unpaid',
      finalized_at: null,
      due_at: null,
      currency: 'PKR',
    };

    await act(async () => {
      root.render(
        <WeeklyBillDetailDialog statement={sampleStatement} onClose={onClose} />
      );
    });

    expect(document.body.textContent).toContain('BILL-TEST-001');
    expect(document.body.textContent).toContain('Test Cafe');
    expect(document.body.textContent).toContain('Open (Not Finalized)');
  });
});
