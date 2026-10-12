import { beforeEach, describe, expect, it, vi } from 'vitest';
import {
  commercialBillingApi,
  decimalToMinor,
  type CommercialOverview,
  type CommercialPayment,
  type CommercialStatementRow,
} from '../features/settings/api/commercialBillingApi';
import { apiClient, apiBlob } from '../api/http';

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

    it('getPayments serializes pagination, status and method filters', async () => {
      vi.mocked(apiClient).mockResolvedValueOnce({
        data: [],
        meta: { current_page: 2, last_page: 5, per_page: 12, total: 60 },
      });

      const res = await commercialBillingApi.getPayments(2, { status: 'pending_verification', payment_method: 'raast' });
      expect(apiClient).toHaveBeenCalledWith(
        '/billing/payments?page=2&per_page=12&status=pending_verification&payment_method=raast',
      );
      expect(res.meta.current_page).toBe(2);
    });

    it('getPayment calls exact payment URL', async () => {
      vi.mocked(apiClient).mockResolvedValueOnce({
        data: { id: 'pay-123', status: 'pending_verification' },
      });

      const res = await commercialBillingApi.getPayment('pay-123');
      expect(apiClient).toHaveBeenCalledWith('/billing/payments/pay-123');
      expect(res.id).toBe('pay-123');
    });

    it('submitPayment sends exact JSON payload with integer amount_minor and idempotency key', async () => {
      vi.mocked(apiClient).mockResolvedValueOnce({
        data: { id: 'pay-456', amount: { minor: 15000 } },
      });

      const payload = {
        amount_minor: 15000,
        currency: 'PKR',
        payment_method: 'bank_transfer' as const,
        external_reference: 'TXN-999',
        notes: 'Commercial payment',
        idempotency_key: 'idem-key-1',
      };

      const res = await commercialBillingApi.submitPayment(payload);
      expect(apiClient).toHaveBeenCalledWith('/billing/payments', {
        method: 'POST',
        body: JSON.stringify(payload),
      });
      expect(res.id).toBe('pay-456');
    });

    it('uploadPaymentProof sends FormData', async () => {
      vi.mocked(apiClient).mockResolvedValueOnce({
        data: { id: 'proof-1', original_name: 'receipt.png' },
      });

      const file = new File(['fake content'], 'receipt.png', { type: 'image/png' });
      const res = await commercialBillingApi.uploadPaymentProof('pay-789', file);

      expect(apiClient).toHaveBeenCalledWith(
        '/billing/payments/pay-789/proof',
        expect.objectContaining({
          method: 'POST',
          body: expect.any(FormData),
        }),
      );
      expect(res.id).toBe('proof-1');
    });

    it('getPaymentProofBlob fetches binary blob using apiBlob', async () => {
      const mockBlob = new Blob(['proof image data'], { type: 'image/png' });
      vi.mocked(apiBlob).mockResolvedValueOnce(mockBlob);

      const blob = await commercialBillingApi.getPaymentProofBlob('pay-789');
      expect(apiBlob).toHaveBeenCalledWith('/billing/payments/pay-789/proof');
      expect(blob).toBe(mockBlob);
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

    it('getReminders calls /billing/reminders and returns reminder state', async () => {
      const mockReminders = {
        state: 'payment_awaiting_verification',
        outstanding: { amount_minor: 500000, currency: 'PKR' },
        pending_verification: { amount_minor: 500000, currency: 'PKR' },
        latest_event: null,
        events: [],
        currencies: [
          {
            currency: 'PKR',
            state: 'payment_awaiting_verification',
            outstanding: { amount_minor: 500000, currency: 'PKR' },
            pending_verification: { amount_minor: 500000, currency: 'PKR' },
          },
        ],
      };

      vi.mocked(apiClient).mockResolvedValueOnce({ data: mockReminders });
      const res = await commercialBillingApi.getReminders();
      expect(apiClient).toHaveBeenCalledWith('/billing/reminders');
      expect(res.state).toBe('payment_awaiting_verification');
      expect(res.currencies).toHaveLength(1);
    });

    it('getStatementPdfBlob calls /billing/statements/{id}/pdf via apiBlob', async () => {
      const mockBlob = new Blob(['pdf-binary-data'], { type: 'application/pdf' });
      vi.mocked(apiBlob).mockResolvedValueOnce(mockBlob);

      const blob = await commercialBillingApi.getStatementPdfBlob('st-123');
      expect(apiBlob).toHaveBeenCalledWith('/billing/statements/st-123/pdf');
      expect(blob).toBe(mockBlob);
    });

    it('getStatement returns statement with payment_allocations, receiving_accounts_snapshot, and pdf metadata', async () => {
      const mockStatement: CommercialStatementRow = {
        id: 'st-1',
        statement_number: 'ST-2026-W40',
        period: { start: '2026-10-01', end: '2026-10-08' },
        billable_orders: 10,
        included_order_count: 10,
        eligible_order_value: { minor: 100000, formatted: 'Rs. 1,000.00', currency: 'PKR' },
        gross_fee: { minor: 2500, formatted: 'Rs. 25.00', currency: 'PKR' },
        adjustments: { minor: 0, formatted: 'Rs. 0.00', currency: 'PKR' },
        final_payable: { minor: 2500, formatted: 'Rs. 25.00', currency: 'PKR' },
        settled: { minor: 2500, formatted: 'Rs. 25.00', currency: 'PKR' },
        outstanding: { minor: 0, formatted: 'Rs. 0.00', currency: 'PKR' },
        statement_status: 'finalized',
        collection_status: 'paid',
        finalized_at: '2026-10-08T00:00:00Z',
        due_at: '2026-10-15T00:00:00Z',
        receiving_accounts_snapshot: [
          {
            method: 'bank_transfer',
            label: 'Meezan Bank - Main Business',
            provider_name: 'Meezan Bank',
            account_title: 'OrderPilot Private Limited',
            account_number: '010203040506',
            iban: 'PK00MEZN0102030405060708',
            raast_id: null,
            instructions: 'Historical instruction',
          },
        ],
        pdf: {
          status: 'ready',
          generated_at: '2026-10-08T01:00:00Z',
          available: true,
        },
        payment_allocations: [
          {
            id: 'alloc-1',
            payment_id: 'pay-1',
            amount: { minor: 2500, formatted: 'Rs. 25.00', currency: 'PKR' },
            payment_status: 'verified',
            payment_method: 'bank_transfer',
            external_reference: 'REF-123',
            verified_at: '2026-10-09T10:00:00Z',
            created_at: '2026-10-09T10:00:00Z',
          },
        ],
      };

      vi.mocked(apiClient).mockResolvedValueOnce({ data: mockStatement });
      const statement = await commercialBillingApi.getStatement('st-1');
      expect(apiClient).toHaveBeenCalledWith('/billing/statements/st-1');
      expect(statement.payment_allocations).toHaveLength(1);
      expect(statement.payment_allocations![0].amount.formatted).toBe('Rs. 25.00');
      expect(statement.receiving_accounts_snapshot).toHaveLength(1);
      expect(statement.receiving_accounts_snapshot![0].account_number).toBe('010203040506');
      expect((statement.receiving_accounts_snapshot![0] as any).id).toBeUndefined();
      expect(statement.pdf?.available).toBe(true);
      expect(statement.pdf?.status).toBe('ready');
    });
  });
});
