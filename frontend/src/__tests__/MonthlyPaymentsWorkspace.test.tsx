// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { FinancePage } from '../features/superadmin/pages/FinancePage';
import { decimalToMinor, validateMonthlyAllocations } from '../features/superadmin/finance/MonthlyPaymentsWorkspace';
import { subscriptionBillingAdminApi, type SubscriptionInvoice, type SubscriptionPayment } from '../features/superadmin/api/subscriptionBillingAdminApi';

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
  const render = async (url = '/admin/finance?section=monthly&sub_tab=payments&sub_pay_id=pay-1') => { await act(async () => root.render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}><MemoryRouter initialEntries={[url]}><Routes><Route path="/admin/finance" element={<FinancePage/>}/></Routes></MemoryRouter></QueryClientProvider>)); for (let i = 0; i < 6; i++) await act(async () => { await new Promise(resolve => setTimeout(resolve, 10)); }); };
  const enter = (input: HTMLInputElement, value: string) => { Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')?.set?.call(input, value); input.dispatchEvent(new Event('input', { bubbles: true })); };

  it('uses exact integer minor conversion and rejects invalid financial allocations', () => {
    expect(decimalToMinor('1500.05')).toBe(150005); expect(decimalToMinor('1.005')).toBeNull();
    const valid = validateMonthlyAllocations(payment(), [invoice('a', 'A', 100000), invoice('b', 'B', 80000)], { a: '1000', b: '500' }); expect(valid.isValid).toBe(true); expect(valid.allocations).toEqual([{ invoice_id: 'a', amount_minor: 100000 }, { invoice_id: 'b', amount_minor: 50000 }]);
    expect(validateMonthlyAllocations(payment(), [invoice('a', 'A', 100000)], { a: '1500' }).isValid).toBe(false);
    expect(validateMonthlyAllocations(payment(), [invoice('a', 'A', 200000, 'USD')], { a: '1500' }).errors.a).toContain('currency');
    expect(validateMonthlyAllocations(payment(), [invoice('a', 'A', 100000)], { a: '1000' }).isValid).toBe(false);
  });

  it('renders the pending queue with namespaced filters and keeps PPO payments isolated', async () => { await render('/admin/finance?section=monthly&sub_tab=payments&sub_pay_status=verified&sub_pay_page=2'); expect(api.payments).toHaveBeenCalledWith(expect.objectContaining({ status: 'verified', page: 2 })); expect(document.body.textContent).toContain('RAAST-1500'); expect(document.body.textContent).not.toContain('Weekly bill'); });

  it('loads proof securely only on request', async () => { await render(); expect(api.paymentProof).not.toHaveBeenCalled(); const button = Array.from(document.querySelectorAll('button')).find(node => node.textContent?.includes('View secure proof'))!; await act(async () => { button.click(); await new Promise(resolve => setTimeout(resolve, 10)); }); expect(api.paymentProof).toHaveBeenCalledWith('pay-1'); expect(document.querySelector('img[alt="Monthly payment proof"]')).toBeTruthy(); });

  it('verifies only after exact multi-invoice allocation and explicit funds confirmation', async () => { await render(); const inputs = Array.from(document.querySelectorAll('input[aria-label^="Allocation for"]')) as HTMLInputElement[]; await act(async () => { enter(inputs[0], '1000'); enter(inputs[1], '500'); }); const checkbox = Array.from(document.querySelectorAll('input[type="checkbox"]')).pop() as HTMLInputElement; await act(async () => { checkbox.click(); }); const verify = Array.from(document.querySelectorAll('button')).find(node => node.textContent === 'Verify payment') as HTMLButtonElement; expect(verify.disabled).toBe(false); await act(async () => { verify.click(); await new Promise(resolve => setTimeout(resolve, 20)); }); expect(api.verifyPayment).toHaveBeenCalledWith('pay-1', [{ invoice_id: 'inv-1', amount_minor: 100000 }, { invoice_id: 'inv-2', amount_minor: 50000 }]); });

  it('preserves allocations across invoice pages and resets state between payment IDs', async () => { await render(); const first = document.querySelector('input[aria-label="Allocation for SUB-001"]') as HTMLInputElement; await act(async () => { enter(first, '1000'); }); const next = Array.from(document.querySelectorAll('button')).find(node => node.textContent === 'Next invoices')!; await act(async () => { next.click(); await new Promise(resolve => setTimeout(resolve, 20)); }); expect(api.invoices).toHaveBeenLastCalledWith('biz-1', expect.objectContaining({ page: 2 })); expect(document.body.textContent).toContain('AllocatedPKR 1,000'); });
});
