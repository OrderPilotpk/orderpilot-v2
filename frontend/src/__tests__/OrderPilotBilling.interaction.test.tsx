// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { BillingUsageSettings } from '../features/settings/components/BillingUsageSettings';
import { useWorkspaceStore, defaultWorkspace } from '../store/workspace.store';
import {
  commercialBillingApi,
  type CommercialOverview,
  type CommercialPayment,
  type CommercialStatementRow,
} from '../features/settings/api/commercialBillingApi';

const money = (minor: number, formatted?: string) => ({
  minor,
  formatted: formatted || `Rs. ${(minor / 100).toFixed(2)}`,
  currency: 'PKR',
});

const mockOverview: CommercialOverview = {
  period: { start: '2026-10-01', end: '2026-11-01', label: 'October 2026' },
  orders_handled: 80,
  eligible_order_value: money(800000, 'Rs. 8,000.00'),
  current_fee_rate: { configured: true, basis_points: 250, percent: '2.50%', effective_from: '2026-01-01' },
  estimated_charges: money(20000, 'Rs. 200.00'), // Legacy monthly
  pricing_explanation: 'Pay As You Go explanation',
  current_week: {
    period: { start: '2026-10-01', end: '2026-10-08', semantics: '[start,end)' },
    billable_orders: 15,
    billable_sales: money(150000, 'Rs. 1,500.00'),
    gross_fee: money(3750, 'Rs. 37.50'),
    adjustments: money(0, 'Rs. 0.00'),
    estimated_fee: money(3750, 'Rs. 37.50'), // Authoritative weekly
  },
  receivables: {
    amount_due: money(12000, 'Rs. 120.00'),
    overdue: money(4000, 'Rs. 40.00'),
    outstanding_bill_count: 2,
    overdue_bill_count: 1,
    next_due_at: '2026-10-15T00:00:00Z',
  },
};

const mockPayment = (id: string, status: CommercialPayment['status'] = 'pending_verification', has_proof = true): CommercialPayment => ({
  id,
  amount: money(5000, 'Rs. 50.00'),
  currency: 'PKR',
  payment_method: 'raast',
  external_reference: `REF-${id}`,
  status,
  submitted_at: '2026-10-02T10:00:00Z',
  verified_at: status === 'verified' ? '2026-10-02T11:00:00Z' : null,
  rejected_at: status === 'rejected' ? '2026-10-02T11:00:00Z' : null,
  rejection_reason: status === 'rejected' ? 'Reference mismatch' : null,
  reversed_at: status === 'reversed' ? '2026-10-02T12:00:00Z' : null,
  reversal_reason: status === 'reversed' ? 'Bank reversal' : null,
  notes: 'Payment notes',
  has_proof,
  proof: has_proof
    ? {
        id: `proof-${id}`,
        mime_type: 'image/png',
        file_size_bytes: 1024,
        uploaded_at: '2026-10-02T10:00:00Z',
        original_name: 'receipt.png',
      }
    : null,
  allocations: [
    {
      id: `alloc-${id}`,
      statement_id: 'st-1',
      statement_number: 'ST-2026-W39',
      amount: money(5000, 'Rs. 50.00'),
      created_at: '2026-10-02T11:00:00Z',
    },
  ],
});

const mockStatementWithAllocations: CommercialStatementRow = {
  id: 'st-1',
  statement_number: 'ST-2026-W39',
  period: { start: '2026-09-24', end: '2026-10-01' },
  billable_orders: 20,
  included_order_count: 20,
  eligible_order_value: money(200000, 'Rs. 2,000.00'),
  gross_fee: money(5000, 'Rs. 50.00'),
  adjustments: money(0, 'Rs. 0.00'),
  final_payable: money(5000, 'Rs. 50.00'),
  settled: money(5000, 'Rs. 50.00'),
  outstanding: money(0, 'Rs. 0.00'),
  statement_status: 'finalized',
  collection_status: 'paid',
  finalized_at: '2026-10-01T00:00:00Z',
  due_at: '2026-10-08T00:00:00Z',
  payment_allocations: [
    {
      id: 'alloc-1',
      payment_id: 'pay-1',
      amount: money(5000, 'Rs. 50.00'),
      payment_status: 'verified',
      payment_method: 'raast',
      external_reference: 'REF-pay-1',
      verified_at: '2026-10-02T11:00:00Z',
      created_at: '2026-10-02T11:00:00Z',
    },
  ],
};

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
    element.dispatchEvent(new MouseEvent('pointerdown', { bubbles: true, cancelable: true }));
    element.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }));
    element.dispatchEvent(new MouseEvent('mouseup', { bubbles: true, cancelable: true }));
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

function renderComponent() {
  container = document.createElement('div');
  document.body.appendChild(container);
  root = createRoot(container);
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  act(() => {
    root.render(
      <QueryClientProvider client={client}>
        <BillingUsageSettings />
      </QueryClientProvider>,
    );
  });
}

describe('OrderPilot Billing UI rendered interactions', () => {
  beforeEach(() => {
    (globalThis as any).IS_REACT_ACT_ENVIRONMENT = true;
    (globalThis as any).ResizeObserver = class {
      observe() {}
      unobserve() {}
      disconnect() {}
    };

    useWorkspaceStore.setState({
      currentWorkspace: {
        ...defaultWorkspace,
        id: 'workspace-1',
        name: 'The Burger Joint',
      },
    });

    vi.spyOn(commercialBillingApi, 'getOverview').mockResolvedValue(mockOverview);
    vi.spyOn(commercialBillingApi, 'getOrders').mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 12, total: 0 } });
    vi.spyOn(commercialBillingApi, 'getStatements').mockResolvedValue({ data: [mockStatementWithAllocations], meta: { current_page: 1, last_page: 1, per_page: 12, total: 1 } });
    vi.spyOn(commercialBillingApi, 'getStatement').mockResolvedValue(mockStatementWithAllocations);
    vi.spyOn(commercialBillingApi, 'getPayments').mockResolvedValue({
      data: [
        mockPayment('P1', 'pending_verification'),
        mockPayment('P2', 'verified'),
        mockPayment('P3', 'rejected'),
        mockPayment('P4', 'reversed'),
      ],
      meta: { current_page: 1, last_page: 1, per_page: 12, total: 4 },
    });
    vi.spyOn(commercialBillingApi, 'getPayment').mockImplementation((id) => Promise.resolve(mockPayment(id)));
    vi.spyOn(commercialBillingApi, 'submitPayment').mockResolvedValue(mockPayment('NEW_PAY', 'pending_verification'));
    vi.spyOn(commercialBillingApi, 'uploadPaymentProof').mockResolvedValue({
      id: 'proof-new',
      mime_type: 'image/png',
      file_size_bytes: 1024,
      uploaded_at: '2026-10-02T10:00:00Z',
      original_name: 'receipt.png',
    });
    vi.spyOn(commercialBillingApi, 'getPaymentProofBlob').mockResolvedValue(new Blob(['proof-data'], { type: 'image/png' }));

    createObjectUrl = vi.fn(() => 'blob:test-proof-url');
    revokeObjectUrl = vi.fn();
    Object.defineProperty(URL, 'createObjectURL', { configurable: true, value: createObjectUrl });
    Object.defineProperty(URL, 'revokeObjectURL', { configurable: true, value: revokeObjectUrl });
  });

  afterEach(() => {
    act(() => root?.unmount());
    container?.remove();
    vi.clearAllMocks();
  });

  it('renders "OrderPilot Billing" header and hierarchy with authoritative weekly fee and receivables', async () => {
    renderComponent();
    await vi.waitFor(() => {
      expect(document.querySelector('h1')?.textContent).toBe('OrderPilot Billing');
    });

    // 1. Current Week Fee is Rs. 37.50 (current_week.estimated_fee), NOT Rs. 200.00 (legacy monthly estimated_charges)
    expect(document.body.textContent).toContain('Current Week Fee');
    expect(document.body.textContent).toContain('Rs. 37.50');
    expect(document.body.textContent).not.toContain('Rs. 200.00');

    // 2. Amount Due is Rs. 120.00 (receivables.amount_due)
    expect(document.body.textContent).toContain('Amount Due');
    expect(document.body.textContent).toContain('Rs. 120.00');

    // 3. Overdue is Rs. 40.00 (receivables.overdue)
    expect(document.body.textContent).toContain('Overdue');
    expect(document.body.textContent).toContain('Rs. 40.00');
  });

  it('renders payment history and maps payment statuses correctly', async () => {
    renderComponent();
    await vi.waitFor(() => expect(document.querySelector('h1')?.textContent).toBe('OrderPilot Billing'));

    // Switch to Payments tab
    const paymentsTab = [...document.querySelectorAll('button[role="tab"]')].find((t) => t.textContent?.includes('Payments'));
    expect(paymentsTab).toBeTruthy();
    await click(paymentsTab!);

    await vi.waitFor(() => {
      expect(document.body.textContent).toContain('REF-P1');
      expect(document.body.textContent).toContain('Pending review');
      expect(document.body.textContent).toContain('Verified');
      expect(document.body.textContent).toContain('Rejected');
      expect(document.body.textContent).toContain('Reversed');
    });

    // Never displays pending payment as Paid or Confirmed
    const pendingRow = [...document.querySelectorAll('tr')].find((r) => r.textContent?.includes('REF-P1'));
    expect(pendingRow).toBeTruthy();
    expect(pendingRow?.textContent).toContain('Pending review');
    expect(pendingRow?.textContent).not.toContain('Paid');
  });


  it('"I Have Paid" validates decimal amounts and sends exact integer minor units with idempotency key', async () => {
    renderComponent();
    await vi.waitFor(() => expect(document.querySelector('h1')?.textContent).toBe('OrderPilot Billing'));

    const payButton = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('I Have Paid'));
    await click(payButton!);

    await vi.waitFor(() => expect(document.querySelector('[role="dialog"]')).toBeTruthy());

    const amountInput = document.querySelector('input[aria-label="Payment Amount"]') as HTMLInputElement;
    const submitBtn = [...document.querySelectorAll('[role="dialog"] button')].find((b) =>
      b.textContent?.includes('Submit Payment Claim'),
    ) as HTMLButtonElement;

    // Invalid input: negative
    await input(amountInput, '-50');
    await click(submitBtn);
    expect(document.body.textContent).toContain('Please enter a valid payment amount');
    expect(commercialBillingApi.submitPayment).not.toHaveBeenCalled();

    // Invalid input: >2 decimal places
    await input(amountInput, '50.123');
    await click(submitBtn);
    expect(commercialBillingApi.submitPayment).not.toHaveBeenCalled();

    // Valid input: 150.50
    await input(amountInput, '150.50');
    await click(submitBtn);

    expect(commercialBillingApi.submitPayment).toHaveBeenCalledWith(
      expect.objectContaining({
        amount_minor: 15050,
        currency: 'PKR',
        payment_method: 'bank_transfer',
        idempotency_key: expect.any(String),
      }),
    );
  });

  it('reuses the same idempotency key when retrying after a failed payment request', async () => {
    renderComponent();
    await vi.waitFor(() => expect(document.querySelector('h1')?.textContent).toBe('OrderPilot Billing'));

    const payButton = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('I Have Paid'));
    await click(payButton!);

    const amountInput = document.querySelector('input[aria-label="Payment Amount"]') as HTMLInputElement;
    const submitBtn = [...document.querySelectorAll('[role="dialog"] button')].find((b) =>
      b.textContent?.includes('Submit Payment Claim'),
    ) as HTMLButtonElement;

    // First attempt fails with network/server error
    vi.mocked(commercialBillingApi.submitPayment).mockRejectedValueOnce(new Error('Network error'));

    await input(amountInput, '100');
    await click(submitBtn);

    expect(document.body.textContent).toContain('Network error');
    expect(commercialBillingApi.submitPayment).toHaveBeenCalledTimes(1);
    const firstKey = vi.mocked(commercialBillingApi.submitPayment).mock.calls[0][0].idempotency_key;

    // Retry clicking submit
    await click(submitBtn);
    expect(commercialBillingApi.submitPayment).toHaveBeenCalledTimes(2);
    const secondKey = vi.mocked(commercialBillingApi.submitPayment).mock.calls[1][0].idempotency_key;

    // Must be the identical key
    expect(secondKey).toBe(firstKey);
  });

  it('does NOT resubmit payment if payment succeeds but proof upload fails, and proof retry targets only the created payment ID', async () => {
    renderComponent();
    await vi.waitFor(() => expect(document.querySelector('h1')?.textContent).toBe('OrderPilot Billing'));

    const payButton = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('I Have Paid'));
    await click(payButton!);

    const amountInput = document.querySelector('input[aria-label="Payment Amount"]') as HTMLInputElement;
    const fileInput = document.querySelector('input[type="file"][aria-label="Payment Proof File"]') as HTMLInputElement;

    // Proof upload will fail first time
    vi.mocked(commercialBillingApi.uploadPaymentProof).mockRejectedValueOnce(new Error('Storage unavailable'));

    const fakeFile = new File(['proof image'], 'receipt.png', { type: 'image/png' });
    Object.defineProperty(fileInput, 'files', { value: [fakeFile] });
    fileInput.dispatchEvent(new Event('change', { bubbles: true }));

    await input(amountInput, '200');

    const submitBtn = [...document.querySelectorAll('[role="dialog"] button')].find((b) =>
      b.textContent?.includes('Submit Payment Claim'),
    ) as HTMLButtonElement;
    await click(submitBtn);

    // Payment was submitted successfully
    expect(commercialBillingApi.submitPayment).toHaveBeenCalledTimes(1);
    expect(commercialBillingApi.uploadPaymentProof).toHaveBeenCalledWith('NEW_PAY', fakeFile);

    // Dialog remains open with partial success message and retry CTA
    await vi.waitFor(() => {
      expect(document.body.textContent).toContain('Payment submitted successfully, but proof upload failed');
    });

    const retryBtn = [...document.querySelectorAll('[role="dialog"] button')].find((b) =>
      b.textContent?.includes('Retry Proof Upload'),
    ) as HTMLButtonElement;
    expect(retryBtn).toBeTruthy();

    // Successful retry of proof
    vi.mocked(commercialBillingApi.uploadPaymentProof).mockResolvedValueOnce({
      id: 'proof-retry',
      mime_type: 'image/png',
      file_size_bytes: 1024,
      uploaded_at: '2026-10-02T10:00:00Z',
      original_name: 'receipt.png',
    });

    await click(retryBtn);

    // Payment MUST NOT have been called again!
    expect(commercialBillingApi.submitPayment).toHaveBeenCalledTimes(1);
    // Proof upload called again with the existing payment ID 'NEW_PAY'
    expect(commercialBillingApi.uploadPaymentProof).toHaveBeenCalledTimes(2);
    expect(commercialBillingApi.uploadPaymentProof).toHaveBeenLastCalledWith('NEW_PAY', fakeFile);
  });

  it('submitting a pending payment does not optimistically deduct amount due', async () => {
    renderComponent();
    await vi.waitFor(() => expect(document.querySelector('h1')?.textContent).toBe('OrderPilot Billing'));

    // Amount Due starts at Rs. 120.00
    expect(document.body.textContent).toContain('Rs. 120.00');

    const payButton = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('I Have Paid'));
    await click(payButton!);

    const amountInput = document.querySelector('input[aria-label="Payment Amount"]') as HTMLInputElement;
    await input(amountInput, '120.00');

    const submitBtn = [...document.querySelectorAll('[role="dialog"] button')].find((b) =>
      b.textContent?.includes('Submit Payment Claim'),
    ) as HTMLButtonElement;
    await click(submitBtn);

    // Amount due remains the backend authoritative value (not optimistically reduced)
    expect(document.body.textContent).toContain('Rs. 120.00');
  });

  it('opens payment detail, previews authenticated proof via blob, and revokes object URL on close', async () => {
    renderComponent();
    await vi.waitFor(() => expect(document.querySelector('h1')?.textContent).toBe('OrderPilot Billing'));

    const paymentsTab = [...document.querySelectorAll('button[role="tab"]')].find((t) => t.textContent?.includes('Payments'));
    await click(paymentsTab!);

    await vi.waitFor(() => {
      expect([...document.querySelectorAll('button')].find((b) => b.textContent === 'Details')).toBeTruthy();
    });

    const detailsBtn = [...document.querySelectorAll('button')].find((b) => b.textContent === 'Details')!;
    await click(detailsBtn);


    await vi.waitFor(() => {
      expect(document.body.textContent).toContain('Payment Details');
      expect(document.body.textContent).toContain('OrderPilot is checking this payment');
      expect([...document.querySelectorAll('button')].find((b) => b.textContent?.includes('View Proof'))).toBeTruthy();
    });

    const viewProofBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('View Proof'))!;
    await click(viewProofBtn);


    await vi.waitFor(() => expect(document.querySelector('img[alt="Payment proof"]')).toBeTruthy());
    expect(createObjectUrl).toHaveBeenCalled();

    // Close detail drawer
    const closeBtn = document.querySelector('button[aria-label="Close"]') as HTMLElement;
    if (closeBtn) {
      await click(closeBtn);
    } else {
      act(() => {
        const escEvent = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true });
        document.dispatchEvent(escEvent);
      });
      await flush();
    }

    expect(revokeObjectUrl).toHaveBeenCalledWith('blob:test-proof-url');
  });

  it('renders weekly bill detail with "Payments received" for verified allocations only', async () => {
    renderComponent();
    await vi.waitFor(() => expect(document.querySelector('h1')?.textContent).toBe('OrderPilot Billing'));

    const billsTab = [...document.querySelectorAll('button[role="tab"]')].find((t) => t.textContent?.includes('Weekly Bills'));
    await click(billsTab!);

    await vi.waitFor(() => expect(document.body.textContent).toContain('ST-2026-W39'));

    const billRow = document.querySelector('button.grid') as HTMLElement;
    await click(billRow);

    await vi.waitFor(() => expect(document.body.textContent).toContain('Weekly Bill ST-2026-W39'));
    expect(document.body.textContent).toContain('Payments received');
    expect(document.body.textContent).toContain('Payment allocation · raast');
    expect(document.body.textContent).toContain('Rs. 50.00');
    expect(document.body.textContent).not.toContain('Payment history');
  });

  it('renders statement with only reversed allocation under neutral "Payment history" without implying money was received', async () => {
    const mockStatementWithReversedOnly: CommercialStatementRow = {
      ...mockStatementWithAllocations,
      id: 'st-rev',
      statement_number: 'ST-2026-W38',
      settled: money(0, 'Rs. 0.00'),
      outstanding: money(5000, 'Rs. 50.00'),
      collection_status: 'unpaid',
      payment_allocations: [
        {
          id: 'alloc-rev-1',
          payment_id: 'pay-rev',
          amount: money(5000, 'Rs. 50.00'),
          payment_status: 'reversed',
          payment_method: 'bank_transfer',
          external_reference: 'REF-REV-123',
          verified_at: null,
          created_at: '2026-09-30T10:00:00Z',
        },
      ],
    };

    vi.mocked(commercialBillingApi.getStatements).mockResolvedValueOnce({
      data: [mockStatementWithReversedOnly],
      meta: { current_page: 1, last_page: 1, per_page: 12, total: 1 },
    });
    vi.mocked(commercialBillingApi.getStatement).mockResolvedValueOnce(mockStatementWithReversedOnly);

    renderComponent();
    await vi.waitFor(() => expect(document.querySelector('h1')?.textContent).toBe('OrderPilot Billing'));

    const billsTab = [...document.querySelectorAll('button[role="tab"]')].find((t) => t.textContent?.includes('Weekly Bills'));
    await click(billsTab!);

    await vi.waitFor(() => expect(document.body.textContent).toContain('ST-2026-W38'));

    const billRow = document.querySelector('button.grid') as HTMLElement;
    await click(billRow);

    await vi.waitFor(() => expect(document.body.textContent).toContain('Weekly Bill ST-2026-W38'));

    // Verified "Payments received" container MUST NOT be rendered
    expect(document.body.textContent).not.toContain('Payments received');

    // Neutral "Payment history" section MUST be rendered with "Reversed" badge and details
    expect(document.body.textContent).toContain('Payment history');
    expect(document.body.textContent).toContain('Payment allocation · bank transfer');
    expect(document.body.textContent).toContain('Reversed');
    expect(document.body.textContent).toContain('REF-REV-123');
    expect(document.body.textContent).toContain('Rs. 50.00');
  });

  it('renders mixed verified and reversed allocations into separate sections without conflating statuses or amounts', async () => {
    const mockStatementWithMixedAllocations: CommercialStatementRow = {
      ...mockStatementWithAllocations,
      id: 'st-mixed',
      statement_number: 'ST-2026-W37',
      settled: money(3000, 'Rs. 30.00'),
      outstanding: money(2000, 'Rs. 20.00'),
      collection_status: 'partially_paid',
      payment_allocations: [
        {
          id: 'alloc-ver-1',
          payment_id: 'pay-ver',
          amount: money(3000, 'Rs. 30.00'),
          payment_status: 'verified',
          payment_method: 'easypaisa',
          external_reference: 'REF-EP-999',
          verified_at: '2026-09-25T11:00:00Z',
          created_at: '2026-09-25T10:00:00Z',
        },
        {
          id: 'alloc-rev-2',
          payment_id: 'pay-rev-2',
          amount: money(2000, 'Rs. 20.00'),
          payment_status: 'reversed',
          payment_method: 'jazzcash',
          external_reference: 'REF-JC-888',
          verified_at: null,
          created_at: '2026-09-26T10:00:00Z',
        },
      ],
    };

    vi.mocked(commercialBillingApi.getStatements).mockResolvedValueOnce({
      data: [mockStatementWithMixedAllocations],
      meta: { current_page: 1, last_page: 1, per_page: 12, total: 1 },
    });
    vi.mocked(commercialBillingApi.getStatement).mockResolvedValueOnce(mockStatementWithMixedAllocations);

    renderComponent();
    await vi.waitFor(() => expect(document.querySelector('h1')?.textContent).toBe('OrderPilot Billing'));

    const billsTab = [...document.querySelectorAll('button[role="tab"]')].find((t) => t.textContent?.includes('Weekly Bills'));
    await click(billsTab!);

    await vi.waitFor(() => expect(document.body.textContent).toContain('ST-2026-W37'));

    const billRow = document.querySelector('button.grid') as HTMLElement;
    await click(billRow);

    await vi.waitFor(() => expect(document.body.textContent).toContain('Weekly Bill ST-2026-W37'));

    // Both sections rendered
    expect(document.body.textContent).toContain('Payments received');
    expect(document.body.textContent).toContain('Payment history');

    // Verified allocation under Payments received
    expect(document.body.textContent).toContain('Payment allocation · easypaisa');
    expect(document.body.textContent).toContain('REF-EP-999');
    expect(document.body.textContent).toContain('Rs. 30.00');

    // Reversed allocation under Payment history
    expect(document.body.textContent).toContain('Payment allocation · jazzcash');
    expect(document.body.textContent).toContain('REF-JC-888');
    expect(document.body.textContent).toContain('Rs. 20.00');
    expect(document.body.textContent).toContain('Reversed');
  });
});
