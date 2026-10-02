import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('../api/http', () => ({
  apiBlob: vi.fn(),
  apiClient: vi.fn(),
}));

import { apiClient } from '../api/http';
import { commercialBillingAdminApi } from '../features/superadmin/api/commercialBillingAdminApi';

const request = vi.mocked(apiClient);

describe('commercial admin receivables and overview API', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('queries commercial overview and receives receivables structure', async () => {
    const mockOverview = {
      period: { start: '2026-10-01T00:00:00Z', end: '2026-11-01T00:00:00Z', semantics: '[start,end)' },
      active_billed_businesses: 3,
      billable_orders: 42,
      eligible_order_value: { minor: 420000, formatted: 'Rs. 4,200.00', currency: 'PKR' },
      accrued_gross_fee: { minor: 42000, formatted: 'Rs. 420.00', currency: 'PKR' },
      gross_revenue: { minor: 42000, formatted: 'Rs. 420.00', currency: 'PKR' },
      net_revenue: { minor: 42000, formatted: 'Rs. 420.00', currency: 'PKR' },
      collected: { minor: 30000, formatted: 'Rs. 300.00', currency: 'PKR' },
      outstanding: { minor: 12000, formatted: 'Rs. 120.00', currency: 'PKR' },
      adjustments: { minor: 0, formatted: 'Rs. 0.00', currency: 'PKR' },
      currency: 'PKR',
      receivables: {
        amount_due: { minor: 85000, formatted: 'Rs. 850.00', currency: 'PKR' },
        overdue: { minor: 25000, formatted: 'Rs. 250.00', currency: 'PKR' },
        outstanding_statement_count: 5,
        overdue_statement_count: 2,
      },
    };

    request.mockResolvedValueOnce({ data: mockOverview });

    const result = await commercialBillingAdminApi.overview({
      period_start: '2026-10-01T00:00:00Z',
      period_end: '2026-11-01T00:00:00Z',
    });

    expect(request).toHaveBeenCalledWith(
      '/superadmin/commercial-billing/overview?period_start=2026-10-01T00%3A00%3A00Z&period_end=2026-11-01T00%3A00%3A00Z'
    );
    expect(result.accrued_gross_fee?.minor).toBe(42000);
    expect(result.receivables?.amount_due.minor).toBe(85000);
    expect(result.receivables?.overdue.minor).toBe(25000);
    expect(result.receivables?.outstanding_statement_count).toBe(5);
    expect(result.receivables?.overdue_statement_count).toBe(2);
  });

  it('serializes outstanding_only and overdue_only correctly', async () => {
    request.mockResolvedValueOnce({ data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } });

    await commercialBillingAdminApi.businesses({
      outstanding_only: true,
      overdue_only: true,
      sort: 'overdue',
      direction: 'desc',
    });

    expect(request).toHaveBeenCalledWith(
      '/superadmin/commercial-billing/businesses?outstanding_only=1&overdue_only=1&sort=overdue&direction=desc&per_page=20'
    );
  });

  it('serializes accrued_fee sort correctly', async () => {
    request.mockResolvedValueOnce({ data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } });

    await commercialBillingAdminApi.businesses({
      sort: 'accrued_fee',
      direction: 'desc',
    });

    expect(request).toHaveBeenCalledWith(
      '/superadmin/commercial-billing/businesses?sort=accrued_fee&direction=desc&per_page=20'
    );
  });

  it('correctly types business detail response with current_week and receivables', async () => {
    const mockDetail = {
      business: { id: 'biz-1', name: 'Burger Lab', slug: 'burger-lab', currency: 'PKR' },
      billing_status: 'active' as const,
      overview: {
        period: { start: '2026-10-01T00:00:00Z', end: '2026-11-01T00:00:00Z', label: 'October 2026' },
        orders_handled: 50,
        eligible_order_value: { minor: 500000, formatted: 'Rs. 5,000.00', currency: 'PKR' },
        current_fee_rate: {
          configured: true,
          basis_points: 1000,
          percent: '10.00%',
          effective_from: '2026-09-01T00:00:00Z',
        },
        estimated_charges: { minor: 50000, formatted: 'Rs. 500.00', currency: 'PKR' },
        pricing_explanation: 'Pay As You Go',
        current_week: {
          period: { start: '2026-10-05T00:00:00Z', end: '2026-10-12T00:00:00Z', semantics: '[start,end)' },
          billable_orders: 12,
          billable_sales: { minor: 120000, formatted: 'Rs. 1,200.00', currency: 'PKR' },
          gross_fee: { minor: 12000, formatted: 'Rs. 120.00', currency: 'PKR' },
          adjustments: { minor: 0, formatted: 'Rs. 0.00', currency: 'PKR' },
          estimated_fee: { minor: 12000, formatted: 'Rs. 120.00', currency: 'PKR' },
        },
        receivables: {
          amount_due: { minor: 45000, formatted: 'Rs. 450.00', currency: 'PKR' },
          overdue: { minor: 15000, formatted: 'Rs. 150.00', currency: 'PKR' },
          outstanding_statement_count: 2,
          overdue_statement_count: 1,
          next_due_at: '2026-10-15T00:00:00Z',
        },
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
    };

    request.mockResolvedValueOnce({ data: mockDetail });

    const detail = await commercialBillingAdminApi.business('biz-1');
    expect(detail.business.name).toBe('Burger Lab');
    expect(detail.overview.current_week?.estimated_fee.minor).toBe(12000);
    expect(detail.overview.receivables?.amount_due.minor).toBe(45000);
    expect(detail.overview.receivables?.overdue.minor).toBe(15000);
    expect(detail.pricing_versions[0].version).toBe(1);
  });

  it('serializes amount_due_only and sort=amount_due correctly', async () => {
    request.mockResolvedValueOnce({ data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } });

    await commercialBillingAdminApi.businesses({
      amount_due_only: true,
      sort: 'amount_due',
      direction: 'desc',
    });

    expect(request).toHaveBeenCalledWith(
      '/superadmin/commercial-billing/businesses?amount_due_only=1&sort=amount_due&direction=desc&per_page=20'
    );
  });

  describe('percentToBasisPoints exact string parser', () => {
    it('accurately parses standard percentages without floating point errors', async () => {
      const { percentToBasisPoints } = await import('../features/superadmin/api/commercialBillingAdminApi');
      expect(percentToBasisPoints('10')).toBe(1000);
      expect(percentToBasisPoints('10.5')).toBe(1050);
      expect(percentToBasisPoints('2.75')).toBe(275);
      expect(percentToBasisPoints('0')).toBe(0);
      expect(percentToBasisPoints('0.0')).toBe(0);
      expect(percentToBasisPoints('0.05')).toBe(5);
      expect(percentToBasisPoints('100')).toBe(10000);
      expect(percentToBasisPoints('100.00')).toBe(10000);
    });

    it('rejects invalid inputs, negative numbers, >100, scientific notation, and >2 decimals', async () => {
      const { percentToBasisPoints } = await import('../features/superadmin/api/commercialBillingAdminApi');
      expect(percentToBasisPoints('-5')).toBeNull();
      expect(percentToBasisPoints('-0.5')).toBeNull();
      expect(percentToBasisPoints('100.01')).toBeNull();
      expect(percentToBasisPoints('105')).toBeNull();
      expect(percentToBasisPoints('10.555')).toBeNull();
      expect(percentToBasisPoints('1e2')).toBeNull();
      expect(percentToBasisPoints('2e-1')).toBeNull();
      expect(percentToBasisPoints('NaN')).toBeNull();
      expect(percentToBasisPoints('abc')).toBeNull();
      expect(percentToBasisPoints('')).toBeNull();
      expect(percentToBasisPoints('   ')).toBeNull();
    });
  });

  describe('parseDecimalToMinor exact string parser', () => {
    it('accurately parses standard decimal money to minor units without floating point errors', async () => {
      const { parseDecimalToMinor } = await import('../features/superadmin/api/commercialBillingAdminApi');
      expect(parseDecimalToMinor('10')).toBe(1000);
      expect(parseDecimalToMinor('10.5')).toBe(1050);
      expect(parseDecimalToMinor('10.05')).toBe(1005);
      expect(parseDecimalToMinor('0')).toBe(0);
      expect(parseDecimalToMinor('0.0')).toBe(0);
      expect(parseDecimalToMinor('0.00')).toBe(0);
      expect(parseDecimalToMinor('0.5')).toBe(50);
      expect(parseDecimalToMinor('0.05')).toBe(5);
      expect(parseDecimalToMinor('100')).toBe(10000);
      expect(parseDecimalToMinor('100.50')).toBe(10050);
    });

    it('rejects invalid inputs, negative numbers, scientific notation, and >2 decimals, mapping empty to null', async () => {
      const { parseDecimalToMinor } = await import('../features/superadmin/api/commercialBillingAdminApi');
      expect(parseDecimalToMinor('-5')).toBeNull();
      expect(parseDecimalToMinor('-0.5')).toBeNull();
      expect(parseDecimalToMinor('10.555')).toBeNull();
      expect(parseDecimalToMinor('1e2')).toBeNull();
      expect(parseDecimalToMinor('2e-1')).toBeNull();
      expect(parseDecimalToMinor('NaN')).toBeNull();
      expect(parseDecimalToMinor('abc')).toBeNull();
      expect(parseDecimalToMinor('')).toBeNull();
      expect(parseDecimalToMinor('   ')).toBeNull();
    });
  });
});
