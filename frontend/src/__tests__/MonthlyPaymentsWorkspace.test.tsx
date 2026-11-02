// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { MonthlyFinanceWorkspace } from '../features/superadmin/finance/MonthlyFinanceWorkspace';
import { decimalToMinor, validateMonthlyAllocations } from '../features/superadmin/finance/MonthlyPaymentsWorkspace';
import { paymentDateBoundary, subscriptionBillingAdminApi, type SubscriptionInvoice, type SubscriptionPayment } from '../features/superadmin/api/subscriptionBillingAdminApi';

vi.mock('../features/superadmin/api/subscriptionBillingAdminApi', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../features/superadmin/api/subscriptionBillingAdminApi')>()),
  subscriptionBillingAdminApi: { overview: vi.fn(), businesses: vi.fn(), business: vi.fn(), invoices: vi.fn(), invoice: vi.fn(), plans: vi.fn(), payments: vi.fn(), payment: vi.fn(), paymentProof: vi.fn(), verifyPayment: vi.fn(), rejectPayment: vi.fn(), reversePayment: vi.fn() },
}));
const api = vi.mocked(subscriptionBillingAdminApi);
const payment = (status: SubscriptionPayment['status'] = 'pending_verification'): SubscriptionPayment => ({ id: 'pay-1', amount_minor: 150000, currency: 'PKR', payment_method: 'raast', external_reference: 'RAAST-1500', status, submitted_at: '2026-10-09T10:00:00Z', verified_at: status === 'verified' ? '2026-10-09T11:00:00Z' : null, rejected_at: null, rejection_reason: null, reversed_at: null, reversal_reason: null, has_proof: true, proof: { id: 'proof-1', mime_type: 'image/png', file_size_bytes: 1200, original_name: 'receipt.png' }, business: { id: 'biz-1', name: 'Monthly Cafe' }, allocations: [] });
const invoice = (id: string, number: string, outstanding: number, currency = 'PKR'): SubscriptionInvoice & { business_id: string } => ({ id, invoice_number: number, subscription_id: 'sub-1', plan_version_id: 'pv-1', period_start: '2026-09-01T00:00:00Z', period_end: '2026-10-01T00:00:00Z', amount_minor: outstanding, adjustments_minor: 0, final_payable_minor: outstanding, settled_minor: 0, outstanding_minor: outstanding, currency, invoice_status: 'finalized', collection_status: 'unpaid', issued_at: '2026-09-01T00:00:00Z', due_at: '2026-09-05T00:00:00Z', finalized_at: '2026-09-01T00:00:00Z', plan_snapshot: {}, business_id: 'biz-1' });

describe('Monthly payment operations', () => {
  let container: HTMLDivElement; let root: Root;
  beforeEach(() => {
    vi.clearAllMocks(); container = document.createElement('div'); document.body.appendChild(container); root = createRoot(container);
    Object.defineProperty(URL, 'createObjectURL', { configurable: true, value: vi.fn(() => 'blob:proof') }); Object.defineProperty(URL, 'revokeObjectURL', { configurable: true, value: vi.fn() });
    api.payments.mockResolvedValue({ data: [payment()], meta: { current_page: 1, last_page: 2, per_page: 20, total: 21 } }); api.payment.mockResolvedValue(payment());
    api.invoices.mockResolvedValue({ data: [invoice('inv-1', 'SUB-001', 100000), invoice('inv-2', 'SUB-002', 80000)], meta: { current_page: 1, last_page: 2, per_page: 10, total: 12 } }); api.paymentProof.mockResolvedValue(new Blob(['proof'], { type: 'image/png' })); api.verifyPayment.mockResolvedValue(payment('verified')); api.rejectPayment.mockResolvedValue(payment('rejected')); api.reversePayment.mockResolvedValue(payment('reversed'));
  });
  afterEach(() => { act(() => root.unmount()); container.remove(); });
  const render = async (url = '/admin/finance?section=monthly&sub_tab=payments&sub_pay_id=pay-1') => { await act(async () => root.render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}><MemoryRouter initialEntries={[url]}><Routes><Route path="/admin/finance" element={<MonthlyFinanceWorkspace/>}/></Routes></MemoryRouter></QueryClientProvider>)); for (let i = 0; i < 6; i++) await act(async () => { await new Promise(resolve => setTimeout(resolve, 10)); }); };
  const enter = (input: HTMLInputElement, value: string) => { Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')?.set?.call(input, value); input.dispatchEvent(new Event('input', { bubbles: true })); };
  const button = (label: string) => Array.from(document.querySelectorAll('button')).find(node => node.textContent === label) as HTMLButtonElement;
  const settle = async (milliseconds = 20) => { await act(async () => { await new Promise(resolve => setTimeout(resolve, milliseconds)); }); };

  it('uses exact integer minor conversion and rejects invalid financial allocations', () => {
    expect(decimalToMinor('1500.05')).toBe(150005); expect(decimalToMinor('1.005')).toBeNull();
    const valid = validateMonthlyAllocations(payment(), [invoice('a', 'A', 100000), invoice('b', 'B', 80000)], { a: '1000', b: '500' }); expect(valid.isValid).toBe(true); expect(valid.allocations).toEqual([{ invoice_id: 'a', amount_minor: 100000 }, { invoice_id: 'b', amount_minor: 50000 }]);
    expect(validateMonthlyAllocations(payment(), [invoice('a', 'A', 100000)], { a: '1500' }).isValid).toBe(false);
    expect(validateMonthlyAllocations(payment(), [invoice('a', 'A', 200000, 'USD')], { a: '1500' }).errors.a).toContain('currency');
    expect(validateMonthlyAllocations(payment(), [invoice('a', 'A', 100000)], { a: '1000' }).isValid).toBe(false);
  });

  it('converts Pakistan finance dates to the correct UTC midnight boundaries', () => {
    expect(paymentDateBoundary('2026-10-09', false)).toBe('2026-10-08T19:00:00.000Z');
    expect(paymentDateBoundary('2026-10-09', true)).toBe('2026-10-09T18:59:59.999Z');
    expect(paymentDateBoundary('2026-10-09T12:30:00Z', false)).toBe('2026-10-09T12:30:00Z');
  });

  it('renders the pending queue with namespaced filters and keeps PPO payments isolated', async () => { await render('/admin/finance?section=monthly&sub_tab=payments&sub_pay_status=verified&sub_pay_page=2'); expect(api.payments).toHaveBeenCalledWith(expect.objectContaining({ status: 'verified', page: 2 })); expect(document.body.textContent).toContain('RAAST-1500'); expect(document.body.textContent).not.toContain('Weekly bill'); });

  it('loads proof securely only on request', async () => { await render(); expect(api.paymentProof).not.toHaveBeenCalled(); const button = Array.from(document.querySelectorAll('button')).find(node => node.textContent?.includes('View secure proof'))!; await act(async () => { button.click(); await new Promise(resolve => setTimeout(resolve, 10)); }); expect(api.paymentProof).toHaveBeenCalledWith('pay-1'); expect(document.querySelector('img[alt="Monthly payment proof"]')).toBeTruthy(); });

  it('verifies only after exact integer allocations and confirmation of the current allocation state', async () => { await render(); const inputs = Array.from(document.querySelectorAll('input[aria-label^="Allocation for"]')) as HTMLInputElement[]; await act(async () => { enter(inputs[0], '1000'); enter(inputs[1], '500'); }); const checkbox = Array.from(document.querySelectorAll('input[type="checkbox"]')).pop() as HTMLInputElement; expect(button('Verify payment').disabled).toBe(true); await act(async () => { checkbox.click(); }); expect(button('Verify payment').disabled).toBe(false); await act(async () => { button('Verify payment').click(); }); await settle(); expect(api.verifyPayment).toHaveBeenCalledWith('pay-1', [{ invoice_id: 'inv-1', amount_minor: 100000 }, { invoice_id: 'inv-2', amount_minor: 50000 }]); });

  it('preserves and summarizes every selected invoice across pages before verification', async () => {
    api.invoices.mockImplementation(async (_businessId, filters) => filters?.page === 2
      ? { data: [invoice('inv-2', 'SUB-002', 50000)], meta: { current_page: 2, last_page: 2, per_page: 10, total: 2 } }
      : { data: [invoice('inv-1', 'SUB-001', 100000)], meta: { current_page: 1, last_page: 2, per_page: 10, total: 2 } });
    await render();
    await act(async () => { enter(document.querySelector('input[aria-label="Allocation for SUB-001"]') as HTMLInputElement, '1000'); button('Next invoices').click(); }); await settle();
    await act(async () => { enter(document.querySelector('input[aria-label="Allocation for SUB-002"]') as HTMLInputElement, '500'); });
    const review = document.querySelector('[aria-label="Complete allocation review"]')!;
    expect(review.textContent).toContain('SUB-001'); expect(review.textContent).toContain('inv-1'); expect(review.textContent).toContain('PKR 1,000');
    expect(review.textContent).toContain('SUB-002'); expect(review.textContent).toContain('inv-2'); expect(review.textContent).toContain('PKR 500');
    expect(review.textContent).toContain('Total allocatedPKR 1,500'); expect(review.textContent).toContain('Remaining paymentPKR 0');
  });

  it('resets financial confirmation when an allocation is edited or removed', async () => {
    await render(); const first = document.querySelector('input[aria-label="Allocation for SUB-001"]') as HTMLInputElement; const second = document.querySelector('input[aria-label="Allocation for SUB-002"]') as HTMLInputElement;
    await act(async () => { enter(first, '1000'); enter(second, '500'); }); const checkbox = Array.from(document.querySelectorAll('input[type="checkbox"]')).pop() as HTMLInputElement;
    await act(async () => { checkbox.click(); }); expect(checkbox.checked).toBe(true); expect(button('Verify payment').disabled).toBe(false);
    await act(async () => { enter(second, '400'); }); expect(checkbox.checked).toBe(false); expect(button('Verify payment').disabled).toBe(true);
    await act(async () => { enter(second, ''); }); expect(checkbox.checked).toBe(false); expect(document.querySelector('[aria-label="Complete allocation review"]')?.textContent).not.toContain('SUB-002');
  });

  it('requires a reason to reject a pending payment', async () => {
    await render(); await act(async () => { button('Reject claim').click(); }); const confirm = button('Confirm reject'); const reason = document.querySelector('input[aria-label="Monthly payment decision reason"]') as HTMLInputElement;
    expect(confirm.disabled).toBe(true); expect(api.rejectPayment).not.toHaveBeenCalled(); await act(async () => { enter(reason, 'Reference could not be confirmed'); }); expect(confirm.disabled).toBe(false);
    await act(async () => { confirm.click(); }); await settle(); expect(api.rejectPayment).toHaveBeenCalledWith('pay-1', 'Reference could not be confirmed');
  });

  it('allows reversal only for verified payments and requires a reason', async () => {
    api.payment.mockResolvedValue(payment('verified')); await render(); expect(button('Reject claim')).toBeUndefined(); await act(async () => { button('Reverse verification').click(); });
    const confirm = button('Confirm reverse'); const reason = document.querySelector('input[aria-label="Monthly payment decision reason"]') as HTMLInputElement; expect(confirm.disabled).toBe(true);
    await act(async () => { enter(reason, 'Bank transfer was reversed'); }); expect(confirm.disabled).toBe(false); await act(async () => { confirm.click(); }); await settle(); expect(api.reversePayment).toHaveBeenCalledWith('pay-1', 'Bank transfer was reversed');
  });

  it('does not show success when verification fails', async () => {
    let invoiceReads = 0; api.invoices.mockImplementation(async () => { invoiceReads++; return { data: [invoice('inv-1', 'SUB-001', invoiceReads > 1 ? 90000 : 100000), invoice('inv-2', 'SUB-002', 80000)], meta: { current_page: 1, last_page: 1, per_page: 10, total: 2 } }; });
    api.verifyPayment.mockRejectedValue(new Error('Allocation conflict')); await render(); const inputs = Array.from(document.querySelectorAll('input[aria-label^="Allocation for"]')) as HTMLInputElement[];
    await act(async () => { enter(inputs[0], '1000'); enter(inputs[1], '500'); }); const checkbox = Array.from(document.querySelectorAll('input[type="checkbox"]')).pop() as HTMLInputElement; await act(async () => { checkbox.click(); button('Verify payment').click(); }); await settle();
    expect(document.body.textContent).toContain('Allocation conflict'); expect(document.body.textContent).not.toContain('Payment verified'); expect(checkbox.checked).toBe(false); expect(button('Verify payment').disabled).toBe(true);
  });

  it('clears allocation and confirmation state when the selected payment changes', async () => {
    const secondPayment = { ...payment(), id: 'pay-2', external_reference: 'RAAST-SECOND' };
    api.payments.mockResolvedValue({ data: [payment(), secondPayment], meta: { current_page: 1, last_page: 1, per_page: 20, total: 2 } }); api.payment.mockImplementation(async id => id === 'pay-2' ? secondPayment : payment());
    await render(); const inputs = Array.from(document.querySelectorAll('input[aria-label^="Allocation for"]')) as HTMLInputElement[]; await act(async () => { enter(inputs[0], '1000'); enter(inputs[1], '500'); }); const checkbox = Array.from(document.querySelectorAll('input[type="checkbox"]')).pop() as HTMLInputElement; await act(async () => { checkbox.click(); }); expect(checkbox.checked).toBe(true);
    const reviews = Array.from(document.querySelectorAll('button')).filter(node => node.textContent === 'Review'); await act(async () => { (reviews[1] as HTMLButtonElement).click(); }); await settle();
    expect(api.payment).toHaveBeenCalledWith('pay-2'); expect((document.querySelector('input[aria-label="Allocation for SUB-001"]') as HTMLInputElement).value).toBe(''); expect((Array.from(document.querySelectorAll('input[type="checkbox"]')).pop() as HTMLInputElement).checked).toBe(false);
  });
});
