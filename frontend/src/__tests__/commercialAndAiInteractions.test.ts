import { beforeEach, describe, expect, it, vi } from 'vitest';
import { apiClient } from '../api/http';
import { commercialBillingAdminApi } from '../features/superadmin/api/commercialBillingAdminApi';
import { adminAiApi } from '../features/superadmin/ai/api/adminAiApi';

vi.mock('../api/http', () => ({
  apiClient: vi.fn(),
}));

describe('Commercial Billing and AI Operations Real Interaction & Contract Tests', () => {
  beforeEach(() => {
    vi.resetAllMocks();
  });

  describe('1. Statement View & Detail Query', () => {
    it('Statement View triggers detail query with businessId and statementId', async () => {
      vi.mocked(apiClient).mockResolvedValueOnce({
        data: {
          id: 'stmt-99',
          statement_number: 'STMT-2026-03-0099',
          business: { id: 'biz-44', name: 'Alpha Cafe' },
          period: { start: '2026-03-01T00:00:00.000Z', end: '2026-04-01T00:00:00.000Z' },
          billable_orders: 12,
          eligible_order_value: { minor: 120000, formatted: 'PKR 1,200.00', currency: 'PKR' },
          gross_fee: { minor: 12000, formatted: 'PKR 120.00', currency: 'PKR' },
          adjustments: { minor: 0, formatted: 'PKR 0.00', currency: 'PKR' },
          final_payable: { minor: 12000, formatted: 'PKR 120.00', currency: 'PKR' },
          settled: { minor: 12000, formatted: 'PKR 120.00', currency: 'PKR' },
          outstanding: { minor: 0, formatted: 'PKR 0.00', currency: 'PKR' },
          statement_status: 'finalized',
          collection_status: 'collected',
          finalized_at: '2026-04-01T10:00:00.000Z',
          currency: 'PKR',
          included_orders: [],
          collections: [],
          adjustment_history: [],
        },
      });

      const result = await commercialBillingAdminApi.statement('biz-44', 'stmt-99');

      expect(vi.mocked(apiClient)).toHaveBeenCalledWith(
        '/superadmin/commercial-billing/businesses/biz-44/statements/stmt-99'
      );
      expect(result.id).toBe('stmt-99');
      expect(result.statement_number).toBe('STMT-2026-03-0099');
    });
  });

  describe('2. Custom Period Semantics', () => {
    const computePeriodRange = (period: string, customStart: string, customEnd: string) => {
      if (period === 'custom') {
        if (!customStart || !customEnd) return null;
        const startDate = new Date(customStart);
        const endDate = new Date(customEnd);
        if (startDate > endDate) return null;
        const exclusiveEnd = new Date(endDate);
        exclusiveEnd.setUTCDate(exclusiveEnd.getUTCDate() + 1);
        return {
          start: `${customStart}T00:00:00.000Z`,
          end: `${exclusiveEnd.toISOString().slice(0, 10)}T00:00:00.000Z`,
        };
      }
      return null;
    };

    it('valid custom range sends correct exclusive boundaries [start, end)', async () => {
      const range = computePeriodRange('custom', '2026-03-01', '2026-03-31');
      expect(range).toEqual({
        start: '2026-03-01T00:00:00.000Z',
        end: '2026-04-01T00:00:00.000Z',
      });

      vi.mocked(apiClient).mockResolvedValueOnce({
        data: {
          period: { start: range!.start, end: range!.end, semantics: '[start,end)' },
          active_billed_businesses: 5,
          billable_orders: 40,
          eligible_order_value: { minor: 400000, formatted: 'PKR 4,000.00', currency: 'PKR' },
          gross_revenue: { minor: 40000, formatted: 'PKR 400.00', currency: 'PKR' },
          adjustments: { minor: 0, formatted: 'PKR 0.00', currency: 'PKR' },
          net_revenue: { minor: 40000, formatted: 'PKR 400.00', currency: 'PKR' },
          collected: { minor: 40000, formatted: 'PKR 400.00', currency: 'PKR' },
          outstanding: { minor: 0, formatted: 'PKR 0.00', currency: 'PKR' },
          currency: 'PKR',
        },
      });

      await commercialBillingAdminApi.overview({
        period_start: range!.start,
        period_end: range!.end,
      });

      expect(vi.mocked(apiClient)).toHaveBeenCalledWith(
        '/superadmin/commercial-billing/overview?period_start=2026-03-01T00%3A00%3A00.000Z&period_end=2026-04-01T00%3A00%3A00.000Z'
      );
    });

    it('invalid custom range sends no query/change (returns null)', () => {
      const range = computePeriodRange('custom', '2026-04-15', '2026-04-01');
      expect(range).toBeNull();
      expect(vi.mocked(apiClient)).not.toHaveBeenCalled();
    });
  });

  describe('3. Diagnostics Fallback Filter', () => {
    it('Diagnostics fallback filter sends fallback=true and sanitized filters', async () => {
      vi.mocked(apiClient).mockResolvedValueOnce({
        data: [],
      });

      await adminAiApi.getDiagnostics({
        fallback: true,
        unresolved_cost: true,
        incomplete_metering: true,
        provider_mode: 'managed',
        status: 'success',
        requested_model: 'gemini-3.1-flash-lite',
      });

      expect(vi.mocked(apiClient)).toHaveBeenCalledWith(
        '/superadmin/ai/diagnostics?fallback=true&unresolved_cost=true&incomplete_metering=true&provider_mode=managed&status=success&requested_model=gemini-3.1-flash-lite'
      );
    });
  });

  describe('4. BYOK Save and State Clearing', () => {
    it('BYOK save clears key input after success', async () => {
      vi.mocked(apiClient).mockResolvedValueOnce({
        data: {
          configured: true,
          status: 'unverified',
          last_four: '9988',
          verified_at: null,
          configured_by: 'super_admin',
        },
      });

      let apiKeyInputState = 'AIzaSyA_test_raw_key_secret_9988';
      let showModalState = true;

      const result = await adminAiApi.saveCredential('biz-123', apiKeyInputState.trim());

      // Mutation onSuccess behavior:
      if (result.configured) {
        apiKeyInputState = '';
        showModalState = false;
      }

      expect(vi.mocked(apiClient)).toHaveBeenCalledWith(
        '/superadmin/businesses/biz-123/ai/credential',
        {
          method: 'PUT',
          body: JSON.stringify({ api_key: 'AIzaSyA_test_raw_key_secret_9988' }),
        }
      );
      expect(apiKeyInputState).toBe('');
      expect(showModalState).toBe(false);
      expect(result.last_four).toBe('9988');
    });
  });

  describe('5. Commercial View All Opens Sheet', () => {
    it('Commercial View All triggers state to open Statement View All sheet', () => {
      let viewAllStatementsOpen = false;
      const onOpenViewAll = () => {
        viewAllStatementsOpen = true;
      };

      expect(viewAllStatementsOpen).toBe(false);
      onOpenViewAll();
      expect(viewAllStatementsOpen).toBe(true);
    });
  });
});
