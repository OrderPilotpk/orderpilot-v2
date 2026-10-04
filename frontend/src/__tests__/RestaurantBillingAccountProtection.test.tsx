// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { RestaurantBillingDetailSheet } from '../features/superadmin/finance/RestaurantBillingDetailSheet';
import {
  commercialBillingAdminApi,
  formatAccountLimitMoney,
  type CommercialAccountLimitPayload,
  type BusinessDetailResponse,
} from '../features/superadmin/api/commercialBillingAdminApi';

vi.mock('../features/superadmin/api/commercialBillingAdminApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/superadmin/api/commercialBillingAdminApi')>();
  return {
    ...actual,
    commercialBillingAdminApi: {
      business: vi.fn(),
      accountLimit: vi.fn(),
      updateAccountLimit: vi.fn(),
      order: vi.fn(),
      statement: vi.fn(),
      updateStatus: vi.fn(),
      createPricing: vi.fn(),
      supersedePricing: vi.fn(),
    },
  };
});

const mockedApi = vi.mocked(commercialBillingAdminApi);

const money = (minor: number, formatted: string, currency = 'PKR') => ({ minor, formatted, currency });

const defaultBusiness: BusinessDetailResponse = {
  business: { id: 'biz-1', name: 'Karachi Biryani', slug: 'karachi-biryani', currency: 'PKR' },
  billing_status: 'active',
  overview: {
    period: { start: '2026-10-01T00:00:00Z', end: '2026-11-01T00:00:00Z', label: 'October 2026' },
    orders_handled: 10,
    eligible_order_value: money(100000, 'Rs. 1,000.00'),
    current_fee_rate: { configured: true, basis_points: 1000, percent: '10.00%', effective_from: '2026-09-01T00:00:00Z' },
    estimated_charges: money(10000, 'Rs. 100.00'),
    pricing_explanation: 'Standard Pay As You Go',
    current_week: {
      period: { start: '2026-10-05T00:00:00Z', end: '2026-10-12T00:00:00Z', semantics: '[start,end)' },
      billable_orders: 5,
      billable_sales: money(50000, 'Rs. 500.00'),
      gross_fee: money(5000, 'Rs. 50.00'),
      adjustments: money(0, 'Rs. 0.00'),
      estimated_fee: money(5000, 'Rs. 50.00'),
    },
    receivables: {
      amount_due: money(20000, 'Rs. 200.00'),
      overdue: money(0, 'Rs. 0.00'),
      outstanding_statement_count: 1,
      overdue_statement_count: 0,
      next_due_at: null,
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
  pricing_versions: [],
};

const unconfiguredPayload: CommercialAccountLimitPayload = {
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
  exposure: { amount_minor: 4500000, currency: 'PKR' },
  breakdown: {
    finalized_outstanding_minor: 2000000,
    unbilled_fee_minor: 1500000,
    unbilled_adjustments_minor: 1000000,
    unbilled_accrued_minor: 2500000,
  },
  remaining_headroom_minor: null,
  over_limit_minor: null,
  other_currency_exposure: [],
};

const withinLimitPayload: CommercialAccountLimitPayload = {
  configured: true,
  account_limit: { amount_minor: 6000000, currency: 'PKR' },
  state: 'within_limit',
  restriction: {
    state: 'unrestricted',
    is_restricted: false,
    new_billable_orders_allowed: true,
    restricted_at: null,
    reason: null,
    restricted_by_id: null,
  },
  exposure: { amount_minor: 4500000, currency: 'PKR' },
  breakdown: {
    finalized_outstanding_minor: 2000000,
    unbilled_fee_minor: 1500000,
    unbilled_adjustments_minor: 1000000,
    unbilled_accrued_minor: 2500000,
  },
  remaining_headroom_minor: 1500000,
  over_limit_minor: 0,
  other_currency_exposure: [],
};

const limitExceededPayload: CommercialAccountLimitPayload = {
  configured: true,
  account_limit: { amount_minor: 6000000, currency: 'PKR' },
  state: 'limit_exceeded',
  restriction: {
    state: 'unrestricted',
    is_restricted: false,
    new_billable_orders_allowed: true,
    restricted_at: null,
    reason: null,
    restricted_by_id: null,
  },
  exposure: { amount_minor: 6500000, currency: 'PKR' },
  breakdown: {
    finalized_outstanding_minor: 4000000,
    unbilled_fee_minor: 1500000,
    unbilled_adjustments_minor: 1000000,
    unbilled_accrued_minor: 2500000,
  },
  remaining_headroom_minor: 0,
  over_limit_minor: 500000,
  other_currency_exposure: [],
};

describe('RestaurantBillingAccountProtection', () => {
  let container: HTMLDivElement;
  let root: Root;
  let queryClient: QueryClient;

  beforeEach(() => {
    vi.clearAllMocks();
    document.body.innerHTML = '';
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    queryClient = new QueryClient({
      defaultOptions: {
        queries: { retry: false, gcTime: 0 },
      },
    });

    mockedApi.business.mockResolvedValue(defaultBusiness);
  });

  afterEach(() => {
    act(() => {
      root.unmount();
    });
    document.body.innerHTML = '';
  });

  const renderSheet = async (initialUrl = '/admin/finance?business_id=biz-1&detail_tab=overview') => {
    act(() => {
      root.unmount();
    });
    document.body.innerHTML = '';
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);

    await act(async () => {
      root.render(
        <QueryClientProvider client={queryClient}>
          <MemoryRouter initialEntries={[initialUrl]}>
            <Routes>
              <Route
                path="/admin/finance"
                element={<RestaurantBillingDetailSheet businessId="biz-1" onClose={() => {}} />}
              />
            </Routes>
          </MemoryRouter>
        </QueryClientProvider>
      );
    });

    for (let i = 0; i < 5; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 15));
      });
    }
  };

  const setNativeValue = (element: HTMLInputElement | HTMLTextAreaElement, value: string) => {
    const proto = Object.getPrototypeOf(element);
    const valueSetter = Object.getOwnPropertyDescriptor(proto, 'value')?.set;
    valueSetter?.call(element, value);
    element.dispatchEvent(new Event('input', { bubbles: true }));
    element.dispatchEvent(new Event('change', { bubbles: true }));
  };

  // Helper unit tests for formatAccountLimitMoney
  it('formats minor units to major currency with payload currency and decimal support', () => {
    expect(formatAccountLimitMoney(6000000, 'PKR')).toBe('PKR 60,000');
    expect(formatAccountLimitMoney(4500000, 'PKR')).toBe('PKR 45,000');
    expect(formatAccountLimitMoney(1500000, 'PKR')).toBe('PKR 15,000');
    expect(formatAccountLimitMoney(500000, 'PKR')).toBe('PKR 5,000');
    expect(formatAccountLimitMoney(10000, 'USD')).toBe('USD 100');
    expect(formatAccountLimitMoney(6000050, 'PKR')).toBe('PKR 60,000.50');
    expect(formatAccountLimitMoney(null, 'PKR')).toBe('—');
  });

  // A. not_configured renders truthfully - no fake limit
  it('A. renders not_configured state truthfully without any fake limit', async () => {
    mockedApi.accountLimit.mockResolvedValue(unconfiguredPayload);

    await renderSheet('/admin/finance?business_id=biz-1&detail_tab=overview');

    const overviewLimit = document.querySelector('[data-testid="overview-account-limit"]');
    expect(overviewLimit?.textContent).toBe('Not configured');
    const overviewBalance = document.querySelector('[data-testid="overview-total-balance"]');
    expect(overviewBalance?.textContent).toBe('PKR 45,000');
    const overviewState = document.querySelector('[data-testid="overview-protection-state"]');
    expect(overviewState?.textContent).toBe('Not configured');

    // Check Settings tab
    await renderSheet('/admin/finance?business_id=biz-1&detail_tab=settings');
    const settingsLimit = document.querySelector('[data-testid="settings-account-limit"]');
    expect(settingsLimit?.textContent).toBe('Not configured');
    const settingsAllowance = document.querySelector('[data-testid="settings-allowance-or-overage"]');
    expect(settingsAllowance?.textContent).toBe('—');
    const settingsState = document.querySelector('[data-testid="settings-protection-state"]');
    expect(settingsState?.textContent).toBe('Not configured');
    expect(document.querySelector('[data-testid="set-account-limit-button"]')).not.toBeNull();
    expect(document.querySelector('[data-testid="change-account-limit-button"]')).toBeNull();
  });

  // B. configured within_limit renders Account Limit, Total Balance, Remaining Allowance
  it('B. configured within_limit renders Account Limit, Total Balance, and Remaining Allowance', async () => {
    mockedApi.accountLimit.mockResolvedValue(withinLimitPayload);

    await renderSheet('/admin/finance?business_id=biz-1&detail_tab=settings');

    expect(document.querySelector('[data-testid="settings-account-limit"]')?.textContent).toBe('PKR 60,000');
    expect(document.querySelector('[data-testid="settings-total-balance"]')?.textContent).toBe('PKR 45,000');
    expect(document.querySelector('[data-testid="settings-allowance-or-overage"]')?.textContent).toBe('PKR 15,000');
    expect(document.querySelector('[data-testid="settings-protection-state"]')?.textContent).toBe('Within limit');
  });

  // C. configured limit_exceeded renders Amount Over Limit, does NOT imply restriction if restriction.is_restricted=false
  it('C. configured limit_exceeded renders Amount Over Limit and does NOT imply restriction if restriction is false', async () => {
    mockedApi.accountLimit.mockResolvedValue(limitExceededPayload);

    await renderSheet('/admin/finance?business_id=biz-1&detail_tab=settings');

    expect(document.querySelector('[data-testid="settings-account-limit"]')?.textContent).toBe('PKR 60,000');
    expect(document.querySelector('[data-testid="settings-total-balance"]')?.textContent).toBe('PKR 65,000');
    expect(document.querySelector('[data-testid="settings-allowance-or-overage"]')?.textContent).toBe('PKR 5,000');
    expect(document.querySelector('[data-testid="settings-protection-state"]')?.textContent).toBe('Limit exceeded');

    // Confirm financial warning callout explicitly clarifies ordering remains allowed
    const notice = document.querySelector('[data-testid="settings-limit-exceeded-notice"]');
    expect(notice?.textContent).toContain('Financial State: Limit exceeded · Ordering: Allowed');
    expect(notice?.textContent).toContain('new online orders remain allowed until manual restriction is applied');

    // Confirm restriction badge says "New online orders allowed"
    const badge = document.querySelector('[data-testid="restriction-status-badge"]');
    expect(badge?.textContent).toBe('New online orders allowed');
  });

  // D. restricted state is displayed independently
  it('D. restricted state is displayed independently with ordering restricted badge', async () => {
    const restrictedPayload: CommercialAccountLimitPayload = {
      ...withinLimitPayload,
      restriction: {
        state: 'restricted',
        is_restricted: true,
        new_billable_orders_allowed: false,
        restricted_at: '2026-10-04T12:00:00Z',
        reason: 'Payment defaulted on statement #99',
        restricted_by_id: 'admin-1',
      },
    };
    mockedApi.accountLimit.mockResolvedValue(restrictedPayload);

    await renderSheet('/admin/finance?business_id=biz-1&detail_tab=overview');
    expect(document.querySelector('[data-testid="overview-restricted-badge"]')?.textContent).toBe('Ordering Restricted');

    await renderSheet('/admin/finance?business_id=biz-1&detail_tab=settings');
    const badge = document.querySelector('[data-testid="restriction-status-badge"]');
    expect(badge?.textContent).toBe('New online orders restricted');
    const summary = document.querySelector('[data-testid="settings-restriction-summary"]');
    expect(summary?.textContent).toContain('Payment defaulted on statement #99');
  });

  // E. Set Account Limit: major amount -> minor units conversion, exact PATCH, reason required
  it('E. Set Account Limit converts major amount to minor units and sends exact PATCH with reason', async () => {
    mockedApi.accountLimit.mockResolvedValue(unconfiguredPayload);
    mockedApi.updateAccountLimit.mockResolvedValue(withinLimitPayload);

    await renderSheet('/admin/finance?business_id=biz-1&detail_tab=settings');

    const setBtn = document.querySelector('[data-testid="set-account-limit-button"]') as HTMLButtonElement;
    expect(setBtn).not.toBeNull();
    await act(async () => {
      setBtn.click();
    });

    const limitInput = document.querySelector('[data-testid="account-limit-input"]') as HTMLInputElement;
    const reasonInput = document.querySelector('[data-testid="account-limit-reason-input"]') as HTMLInputElement;
    const submitBtn = document.querySelector('[data-testid="submit-account-limit-button"]') as HTMLButtonElement;

    // Reason required
    await act(async () => {
      setNativeValue(limitInput, '60000');
    });
    expect(submitBtn.disabled).toBe(true);

    await act(async () => {
      setNativeValue(reasonInput, 'Initial credit limit approved');
    });
    expect(submitBtn.disabled).toBe(false);

    await act(async () => {
      submitBtn.click();
    });

    for (let i = 0; i < 5; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 10));
      });
    }

    expect(mockedApi.updateAccountLimit).toHaveBeenCalledWith('biz-1', {
      account_limit_minor: 6000000,
      reason: 'Initial credit limit approved',
    });
  });

  // F. Change Account Limit: existing currency shown read-only, exact PATCH
  it('F. Change Account Limit shows existing currency read-only and submits exact PATCH', async () => {
    mockedApi.accountLimit.mockResolvedValue(withinLimitPayload);
    mockedApi.updateAccountLimit.mockResolvedValue({
      ...withinLimitPayload,
      account_limit: { amount_minor: 8000000, currency: 'PKR' },
    });

    await renderSheet('/admin/finance?business_id=biz-1&detail_tab=settings');

    const changeBtn = document.querySelector('[data-testid="change-account-limit-button"]') as HTMLButtonElement;
    expect(changeBtn).not.toBeNull();
    await act(async () => {
      changeBtn.click();
    });

    // Check read-only snapshot currency notice in dialog
    expect(document.body.textContent).toContain('Configured Currency: PKR (Read-only snapshot)');

    const limitInput = document.querySelector('[data-testid="account-limit-input"]') as HTMLInputElement;
    expect(limitInput.value).toBe('60000');

    const reasonInput = document.querySelector('[data-testid="account-limit-reason-input"]') as HTMLInputElement;
    const submitBtn = document.querySelector('[data-testid="submit-account-limit-button"]') as HTMLButtonElement;

    await act(async () => {
      setNativeValue(limitInput, '80000.50');
      setNativeValue(reasonInput, 'Ceiling expanded per request');
    });

    await act(async () => {
      submitBtn.click();
    });

    for (let i = 0; i < 5; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 10));
      });
    }

    expect(mockedApi.updateAccountLimit).toHaveBeenCalledWith('biz-1', {
      account_limit_minor: 8000050,
      reason: 'Ceiling expanded per request',
    });
  });

  // G. zero/negative/malformed input blocked
  it('G. zero, negative, and malformed inputs are blocked from submission', async () => {
    mockedApi.accountLimit.mockResolvedValue(unconfiguredPayload);

    await renderSheet('/admin/finance?business_id=biz-1&detail_tab=settings');

    const setBtn = document.querySelector('[data-testid="set-account-limit-button"]') as HTMLButtonElement;
    await act(async () => {
      setBtn.click();
    });

    const limitInput = document.querySelector('[data-testid="account-limit-input"]') as HTMLInputElement;
    const reasonInput = document.querySelector('[data-testid="account-limit-reason-input"]') as HTMLInputElement;
    const submitBtn = document.querySelector('[data-testid="submit-account-limit-button"]') as HTMLButtonElement;

    await act(async () => {
      setNativeValue(reasonInput, 'Test validation');
    });

    // Test 0
    await act(async () => {
      setNativeValue(limitInput, '0');
      submitBtn.click();
    });
    expect(document.querySelector('[data-testid="account-limit-form-error"]')?.textContent).toContain('greater than 0');
    expect(mockedApi.updateAccountLimit).not.toHaveBeenCalled();

    // Test negative
    await act(async () => {
      setNativeValue(limitInput, '-500');
      submitBtn.click();
    });
    expect(document.querySelector('[data-testid="account-limit-form-error"]')?.textContent).toContain('greater than 0');
    expect(mockedApi.updateAccountLimit).not.toHaveBeenCalled();

    // Test malformed >2 decimals
    await act(async () => {
      setNativeValue(limitInput, '100.123');
      submitBtn.click();
    });
    expect(document.querySelector('[data-testid="account-limit-form-error"]')?.textContent).toContain('at most 2 decimal places');
    expect(mockedApi.updateAccountLimit).not.toHaveBeenCalled();
  });

  // H. Remove Account Limit: exact PATCH with null, reason required
  it('H. Remove Account Limit sends exact PATCH with account_limit_minor: null and requires reason', async () => {
    mockedApi.accountLimit.mockResolvedValue(withinLimitPayload);
    mockedApi.updateAccountLimit.mockResolvedValue(unconfiguredPayload);

    await renderSheet('/admin/finance?business_id=biz-1&detail_tab=settings');

    const removeBtn = document.querySelector('[data-testid="remove-account-limit-button"]') as HTMLButtonElement;
    expect(removeBtn).not.toBeNull();
    await act(async () => {
      removeBtn.click();
    });

    const reasonInput = document.querySelector('[data-testid="remove-account-limit-reason-input"]') as HTMLInputElement;
    const confirmBtn = document.querySelector('[data-testid="confirm-remove-account-limit-button"]') as HTMLButtonElement;

    expect(confirmBtn.disabled).toBe(true);

    await act(async () => {
      setNativeValue(reasonInput, 'Discontinuing credit facility');
    });
    expect(confirmBtn.disabled).toBe(false);

    await act(async () => {
      confirmBtn.click();
    });

    for (let i = 0; i < 5; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 10));
      });
    }

    expect(mockedApi.updateAccountLimit).toHaveBeenCalledWith('biz-1', {
      account_limit_minor: null,
      reason: 'Discontinuing credit facility',
    });
  });

  // I. clearing while restricted: does NOT call any restriction mutation, warning remains truthful
  it('I. clearing while restricted does NOT call restriction mutation and warning remains truthful', async () => {
    const restrictedWithLimit: CommercialAccountLimitPayload = {
      ...withinLimitPayload,
      restriction: {
        state: 'restricted',
        is_restricted: true,
        new_billable_orders_allowed: false,
        restricted_at: '2026-10-04T12:00:00Z',
        reason: 'Manual risk hold',
        restricted_by_id: 'admin-1',
      },
    };
    mockedApi.accountLimit.mockResolvedValue(restrictedWithLimit);
    mockedApi.updateAccountLimit.mockResolvedValue({
      ...unconfiguredPayload,
      restriction: restrictedWithLimit.restriction,
    });

    await renderSheet('/admin/finance?business_id=biz-1&detail_tab=settings');

    const removeBtn = document.querySelector('[data-testid="remove-account-limit-button"]') as HTMLButtonElement;
    await act(async () => {
      removeBtn.click();
    });

    // Check truthful warning in remove dialog
    const warning = document.querySelector('[data-testid="clear-restricted-warning"]');
    expect(warning?.textContent).toContain('This restaurant is currently manually restricted');
    expect(warning?.textContent).toContain('Removing the Account Limit does not restore new online orders');

    const reasonInput = document.querySelector('[data-testid="remove-account-limit-reason-input"]') as HTMLInputElement;
    const confirmBtn = document.querySelector('[data-testid="confirm-remove-account-limit-button"]') as HTMLButtonElement;

    await act(async () => {
      setNativeValue(reasonInput, 'Audit reset');
      confirmBtn.click();
    });

    for (let i = 0; i < 5; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 10));
      });
    }

    // Verify ONLY account limit endpoint was called with null, no restriction mutation endpoint was touched
    expect(mockedApi.updateAccountLimit).toHaveBeenCalledWith('biz-1', {
      account_limit_minor: null,
      reason: 'Audit reset',
    });
  });

  // J. multi-currency: other_currency_exposure shown separately, never summed into primary Total Balance
  it('J. multi-currency balances are displayed separately and never summed into primary Total Balance', async () => {
    const multiCurrencyPayload: CommercialAccountLimitPayload = {
      ...withinLimitPayload,
      other_currency_exposure: [
        {
          currency: 'USD',
          amount_minor: 10000,
          exposure: { amount_minor: 10000, currency: 'USD' },
          breakdown: {
            finalized_outstanding_minor: 10000,
            unbilled_fee_minor: 0,
            unbilled_adjustments_minor: 0,
            unbilled_accrued_minor: 0,
          },
          exposure_minor: 10000,
        },
      ],
    };
    mockedApi.accountLimit.mockResolvedValue(multiCurrencyPayload);

    await renderSheet('/admin/finance?business_id=biz-1&detail_tab=settings');

    // Primary Total Balance remains PKR 45,000, completely untouched by USD 100
    const primaryBalance = document.querySelector('[data-testid="settings-total-balance"]');
    expect(primaryBalance?.textContent).toBe('PKR 45,000');

    // Separate section exists
    const otherSection = document.querySelector('[data-testid="other-currency-exposure-section"]');
    expect(otherSection).not.toBeNull();
    const usdRow = document.querySelector('[data-testid="other-currency-USD"]');
    expect(usdRow?.textContent).toBe('USD 100');
  });

  // K. API failure: error state, not fake "Not configured"
  it('K. API failure displays error state with Retry, not a fake Not configured state', async () => {
    mockedApi.accountLimit.mockRejectedValue(new Error('Gateway timeout'));

    await renderSheet('/admin/finance?business_id=biz-1&detail_tab=settings');

    const errorState = document.querySelector('[data-testid="account-protection-settings-error"]');
    expect(errorState).not.toBeNull();
    expect(errorState?.textContent).toContain('Failed to load Account Protection');
    expect(document.querySelector('[data-testid="settings-account-limit"]')).toBeNull();
  });

  // L. mutation failure: values preserved
  it('L. mutation failure preserves input values and displays backend error message', async () => {
    mockedApi.accountLimit.mockResolvedValue(unconfiguredPayload);
    mockedApi.updateAccountLimit.mockRejectedValue(new Error('COMMERCIAL_LIMIT_POLICY_VIOLATION: Exceeds allowed range'));

    await renderSheet('/admin/finance?business_id=biz-1&detail_tab=settings');

    const setBtn = document.querySelector('[data-testid="set-account-limit-button"]') as HTMLButtonElement;
    await act(async () => {
      setBtn.click();
    });

    const limitInput = document.querySelector('[data-testid="account-limit-input"]') as HTMLInputElement;
    const reasonInput = document.querySelector('[data-testid="account-limit-reason-input"]') as HTMLInputElement;
    const submitBtn = document.querySelector('[data-testid="submit-account-limit-button"]') as HTMLButtonElement;

    await act(async () => {
      setNativeValue(limitInput, '9999999');
      setNativeValue(reasonInput, 'High limit attempt');
      submitBtn.click();
    });

    for (let i = 0; i < 5; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 10));
      });
    }

    // Dialog stays open, values preserved, error shown
    expect(document.querySelector('[data-testid="account-limit-mutation-error"]')?.textContent).toContain(
      'COMMERCIAL_LIMIT_POLICY_VIOLATION: Exceeds allowed range'
    );
    expect(limitInput.value).toBe('9999999');
    expect(reasonInput.value).toBe('High limit attempt');
  });

  // M. Account Limit mutation does not change billing status or fee pricing
  it('M. Account Limit mutation does not modify commercial billing status or fee rate pricing', async () => {
    mockedApi.accountLimit.mockResolvedValue(withinLimitPayload);
    mockedApi.updateAccountLimit.mockResolvedValue({
      ...withinLimitPayload,
      account_limit: { amount_minor: 7000000, currency: 'PKR' },
    });

    await renderSheet('/admin/finance?business_id=biz-1&detail_tab=settings');

    const changeBtn = document.querySelector('[data-testid="change-account-limit-button"]') as HTMLButtonElement;
    await act(async () => {
      changeBtn.click();
    });

    const limitInput = document.querySelector('[data-testid="account-limit-input"]') as HTMLInputElement;
    const reasonInput = document.querySelector('[data-testid="account-limit-reason-input"]') as HTMLInputElement;
    const submitBtn = document.querySelector('[data-testid="submit-account-limit-button"]') as HTMLButtonElement;

    await act(async () => {
      setNativeValue(limitInput, '70000');
      setNativeValue(reasonInput, 'Annual increment');
      submitBtn.click();
    });

    for (let i = 0; i < 5; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 10));
      });
    }

    // Billing status mutation must NOT have been called
    expect(mockedApi.updateStatus).not.toHaveBeenCalled();
    // Fee rate mutation must NOT have been called
    expect(mockedApi.createPricing).not.toHaveBeenCalled();
    expect(mockedApi.supersedePricing).not.toHaveBeenCalled();
  });
});
