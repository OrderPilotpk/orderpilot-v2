import { beforeEach, describe, expect, it, vi } from 'vitest';
import {
  commercialBillingApi,
  decimalToMinor,
  type CommercialOverview,
} from '../features/settings/api/commercialBillingApi';
import { apiClient } from '../api/http';

vi.mock('../api/http', () => ({
  apiClient: vi.fn(),
  apiBlob: vi.fn(),
  ApiError: class extends Error {
    status: number;
    constructor(message: string, status: number) {
      super(message);
      this.status = status;
    }
  },
}));

describe('commercialBillingApi contract and helpers', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  describe('decimalToMinor', () => {
    it('converts whole and decimal string amounts to exact integer minor units', () => {
      expect(decimalToMinor('100')).toBe(10000);
      expect(decimalToMinor('100.5')).toBe(10050);
      expect(decimalToMinor('100.50')).toBe(10050);
      expect(decimalToMinor('0.05')).toBe(5);
      expect(decimalToMinor('1')).toBe(100);
      expect(decimalToMinor(' 250.75 ')).toBe(25075);
    });

    it('rejects zero, negative, invalid, exponential and >2 decimal inputs', () => {
      expect(decimalToMinor('0')).toBeNull();
      expect(decimalToMinor('0.00')).toBeNull();
      expect(decimalToMinor('-100')).toBeNull();
      expect(decimalToMinor('-0.50')).toBeNull();
      expect(decimalToMinor('100.123')).toBeNull();
      expect(decimalToMinor('1e2')).toBeNull();
      expect(decimalToMinor('abc')).toBeNull();
      expect(decimalToMinor('')).toBeNull();
      expect(decimalToMinor('   ')).toBeNull();
      expect(decimalToMinor('NaN')).toBeNull();
    });
  });

  describe('API endpoints', () => {
    it('getOverview fetches and returns current_week and receivables contract', async () => {
      const mockOverview: CommercialOverview = {
        period: { start: '2026-10-01', end: '2026-11-01', label: 'October 2026' },
        orders_handled: 50,
        eligible_order_value: { minor: 500000, formatted: 'Rs. 5,000.00', currency: 'PKR' },
        current_fee_rate: { configured: true, basis_points: 250, percent: '2.50%', effective_from: '2026-01-01' },
        estimated_charges: { minor: 12500, formatted: 'Rs. 125.00', currency: 'PKR' },
        pricing_explanation: 'Pay As You Go',
        current_week: {
          period: { start: '2026-10-01', end: '2026-10-08', semantics: '[start,end)' },
          billable_orders: 12,
          billable_sales: { minor: 120000, formatted: 'Rs. 1,200.00', currency: 'PKR' },
          gross_fee: { minor: 3000, formatted: 'Rs. 30.00', currency: 'PKR' },
          adjustments: { minor: 0, formatted: 'Rs. 0.00', currency: 'PKR' },
          estimated_fee: { minor: 3000, formatted: 'Rs. 30.00', currency: 'PKR' },
        },
        receivables: {
          amount_due: { minor: 8000, formatted: 'Rs. 80.00', currency: 'PKR' },
          overdue: { minor: 0, formatted: 'Rs. 0.00', currency: 'PKR' },
          outstanding_bill_count: 1,
          overdue_bill_count: 0,
          next_due_at: '2026-10-15T00:00:00Z',
        },
      };

      vi.mocked(apiClient).mockResolvedValueOnce({ data: mockOverview });
      const result = await commercialBillingApi.getOverview();
      expect(apiClient).toHaveBeenCalledWith('/billing/overview');
      expect(result.current_week.estimated_fee.minor).toBe(3000);
      expect(result.receivables.amount_due.minor).toBe(8000);
    });

    it('getReceivingAccounts calls /billing/receiving-accounts', async () => {
      const mockAccounts = [
        {
          id: 'acc-1',
          method: 'bank_transfer',
          label: 'Meezan Bank - Main Business',
          provider_name: 'Meezan Bank',
          account_title: 'OrderPilot Private Limited',
          account_number: '010203040506',
          iban: 'PK00MEZN0102030405060708',
          raast_id: null,
          instructions: 'Include restaurant ID in payment reference',
        },
      ];

      vi.mocked(apiClient).mockResolvedValueOnce({ data: mockAccounts });
      const accounts = await commercialBillingApi.getReceivingAccounts();
      expect(apiClient).toHaveBeenCalledWith('/billing/receiving-accounts');
      expect(accounts).toEqual(mockAccounts);
      expect(accounts[0].method).toBe('bank_transfer');
    });
  });
});
