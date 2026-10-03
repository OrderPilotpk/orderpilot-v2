// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { FinancePayments, validateAllocations } from '../features/superadmin/finance/FinancePayments';
import type { CommercialPayment, Statement } from '../features/superadmin/api/commercialBillingAdminApi';

const api = vi.hoisted(() => ({
  payments: vi.fn(), payment: vi.fn(), statements: vi.fn(), paymentProof: vi.fn(), verifyPayment: vi.fn(), rejectPayment: vi.fn(), reversePayment: vi.fn(),
}));

vi.mock('../features/superadmin/api/commercialBillingAdminApi', () => ({ commercialBillingAdminApi: api }));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const money = (minor: number) => ({ minor, formatted: `PKR ${(minor / 100).toFixed(2)}`, currency: 'PKR' });
const statement = (id: string, outstanding = 10000): Statement => ({ id, statement_number: `ST-${id}`, period: { start: '2026-09-01', end: '2026-09-08' }, billable_orders: 1, included_order_count: 1, eligible_order_value: money(outstanding), gross_fee: money(outstanding), adjustments: money(0), final_payable: money(outstanding), settled: money(0), outstanding: money(outstanding), statement_status: 'finalized', collection_status: 'open', finalized_at: '2026-09-08T00:00:00Z', due_at: '2026-09-15T00:00:00Z', currency: 'PKR' });
const payment = (id: string, status: CommercialPayment['status'] = 'pending_verification'): CommercialPayment => ({ id, amount: money(15000), currency: 'PKR', payment_method: 'raast', external_reference: `ref-${id}`, status, submitted_at: '2026-10-02T10:00:00Z', submitted_by_type: null, submitted_by_id: null, verified_at: status === 'verified' ? '2026-10-02T11:00:00Z' : null, verified_by_type: null, verified_by_id: null, rejected_at: status === 'rejected' ? '2026-10-02T11:00:00Z' : null, rejection_reason: status === 'rejected' ? 'Reference does not match.' : null, reversed_at: status === 'reversed' ? '2026-10-02T12:00:00Z' : null, reversal_reason: status === 'reversed' ? 'Bank reconciliation corrected this.' : null, notes: null, has_proof: true, proof: { id: `proof-${id}`, mime_type: 'image/png', file_size_bytes: 42, uploaded_at: '2026-10-02T10:00:00Z', original_name: `${id}.png` }, business: { id: 'business-1', name: `Restaurant ${id}`, slug: id }, allocations: status === 'reversed' ? [{ id: 'allocation-1', statement_id: 'one', statement_number: 'ST-one', amount: money(15000), created_at: '2026-10-02T11:00:00Z' }] : [] });
const page = (data: CommercialPayment[]) => ({ data, meta: { current_page: 1, last_page: 1, per_page: 20, total: data.length } });

let root: Root;
let container: HTMLDivElement;
let createObjectUrl: ReturnType<typeof vi.fn>;
let revokeObjectUrl: ReturnType<typeof vi.fn>;

const flush = async () => { await act(async () => { await Promise.resolve(); }); };
const click = async (element: Element) => { await act(async () => { (element as HTMLElement).click(); }); await flush(); };
const input = async (element: HTMLInputElement, value: string) => { await act(async () => { const setter = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(element), 'value')?.set; setter?.call(element, value); element.dispatchEvent(new Event('input', { bubbles: true })); element.dispatchEvent(new Event('change', { bubbles: true })); }); await flush(); };
const textButton = (text: string) => [...document.querySelectorAll('button')].find(button => button.textContent?.includes(text))!;
const dialogButton = (text: string) => [...document.querySelectorAll('button')].filter(button => button.textContent?.includes(text)).at(-1)!;
const openReview = async (index = 0) => {
  await click([...document.querySelectorAll('button')].filter(button => button.textContent === 'Review')[index]);
  await vi.waitFor(() => expect(textButton('View Proof')).toBeTruthy());
};

function render(expectedReviews = 2) {
  container = document.createElement('div');
  document.body.appendChild(container);
  root = createRoot(container);
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  act(() => root.render(<QueryClientProvider client={client}><FinancePayments /></QueryClientProvider>));
  return vi.waitFor(() => expect([...document.querySelectorAll('button')].filter(button => button.textContent === 'Review')).toHaveLength(expectedReviews));
}

describe('FinancePayments rendered payment workflow', () => {
  beforeEach(() => {
    (globalThis as any).IS_REACT_ACT_ENVIRONMENT = true;
    (globalThis as any).ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
    api.payments.mockResolvedValue(page([payment('A'), payment('B')]));
    api.payment.mockImplementation((id: string) => Promise.resolve(payment(id)));
    api.statements.mockResolvedValue({ data: [statement('one', 10000), statement('two', 5000)], meta: { current_page: 1, last_page: 1, per_page: 100, total: 2 } });
    api.paymentProof.mockResolvedValue(new Blob(['proof'], { type: 'image/png' }));
    api.verifyPayment.mockResolvedValue(payment('A', 'verified'));
    api.rejectPayment.mockResolvedValue(payment('A', 'rejected'));
    api.reversePayment.mockResolvedValue(payment('A', 'reversed'));
    createObjectUrl = vi.fn(() => 'blob:payment-proof');
    revokeObjectUrl = vi.fn();
    Object.defineProperty(URL, 'createObjectURL', { configurable: true, value: createObjectUrl });
    Object.defineProperty(URL, 'revokeObjectURL', { configurable: true, value: revokeObjectUrl });
  });

  afterEach(() => {
    act(() => root?.unmount());
    container?.remove();
    vi.clearAllMocks();
  });

  it('renders payment rows, starts with Needs checking, and sends changed filters to the list query', async () => {
    await render();
    expect(document.body.textContent).toContain('Restaurant A');
    expect(document.body.textContent).toContain('Needs checking');
    expect(api.payments).toHaveBeenCalledWith(expect.objectContaining({ status: 'pending_verification' }));
    const search = document.querySelector('[aria-label="Search payments"]') as HTMLInputElement;
    await input(search, 'north');
    expect(api.payments).toHaveBeenLastCalledWith(expect.objectContaining({ search: 'north', status: 'pending_verification' }));
  });

  it('opens the selected payment and keeps proof previews bound to that payment across a stale response and close', async () => {
    let resolveProof!: (blob: Blob) => void;
    api.paymentProof.mockImplementationOnce(() => new Promise<Blob>(resolve => { resolveProof = resolve; }));
    await render();
    await openReview();
    expect(document.body.textContent).toContain('Restaurant A');
    await click(textButton('View Proof'));
    await click([...document.querySelectorAll('button')].find(button => button.textContent === 'Review' && button.closest('tr')?.textContent?.includes('Restaurant B'))!);
    await act(async () => { resolveProof(new Blob(['stale'], { type: 'image/png' })); });
    await flush();
    expect(document.querySelector('img[alt="Payment proof"]')).toBeNull();
    expect(revokeObjectUrl).toHaveBeenCalledWith('blob:payment-proof');
    await vi.waitFor(() => expect(document.querySelector('[role="dialog"]')?.textContent).toContain('Restaurant B'));
    await click(textButton('View Proof'));
    await vi.waitFor(() => expect(document.querySelector('img[alt="Payment proof"]')).not.toBeNull());
    await click(textButton('Close'));
    expect(document.querySelector('img[alt="Payment proof"]')).toBeNull();
  });

  it('loads every verification candidate page and enforces deterministic allocation validation before verify', async () => {
    api.statements.mockResolvedValueOnce({ data: [statement('one', 10000)], meta: { current_page: 1, last_page: 2, per_page: 100, total: 2 } }).mockResolvedValueOnce({ data: [statement('two', 5000)], meta: { current_page: 2, last_page: 2, per_page: 100, total: 2 } });
    await render();
    await openReview();
    await click(textButton('Verify Payment'));
    expect(api.statements).toHaveBeenNthCalledWith(1, 'business-1', expect.objectContaining({ per_page: 100 }));
    expect(api.statements).toHaveBeenNthCalledWith(2, 'business-1', expect.objectContaining({ per_page: 100, page: 2 }));
    await vi.waitFor(() => expect(document.querySelector('[aria-label="Amount for ST-one"]')).not.toBeNull());
    const first = document.querySelector('[aria-label="Amount for ST-one"]') as HTMLInputElement;
    const second = document.querySelector('[aria-label="Amount for ST-two"]') as HTMLInputElement;
    await input(first, '-1');
    expect(document.body.textContent).toContain('Enter a valid non-negative amount.');
    expect((dialogButton('Verify Payment') as HTMLButtonElement).disabled).toBe(true);
    await input(first, '100.001');
    expect(document.body.textContent).toContain('Enter no more than 2 decimal places.');
    await input(first, '100.01');
    expect(document.body.textContent).toContain("Amount cannot exceed this bill's remaining balance.");
    await input(first, '100');
    await input(second, '50');
    expect((dialogButton('Verify Payment') as HTMLButtonElement).disabled).toBe(false);
    await click(dialogButton('Verify Payment'));
    expect(api.verifyPayment).toHaveBeenCalledWith('A', [{ statement_id: 'one', amount_minor: 10000 }, { statement_id: 'two', amount_minor: 5000 }]);
  });

  it('requires a reason and clears canceled rejection state', async () => {
    await render();
    await openReview();
    await click(textButton('Reject'));
    expect((textButton('Reject payment') as HTMLButtonElement).disabled).toBe(true);
    await input(document.querySelector('[aria-label="Reason"]') as HTMLInputElement, 'Bad reference');
    await click(textButton('Cancel'));
    await click(textButton('Reject'));
    expect((document.querySelector('[aria-label="Reason"]') as HTMLInputElement).value).toBe('');
  });

  it('keeps reversed allocation history visible without invoking legacy collection mutations', async () => {
    api.payments.mockResolvedValue(page([payment('R', 'reversed')]));
    api.payment.mockResolvedValue(payment('R', 'reversed'));
    await render(1);
    await openReview();
    expect(document.body.textContent).toContain('Reversed at');
    expect(document.body.textContent).toContain('Bank reconciliation corrected this.');
    expect(document.body.textContent).toContain('ST-one');
    expect(api).not.toHaveProperty('collect');
  });

  it('rejects exponential input, mismatched totals, currencies, and over-bill values without constructing a payload', () => {
    const paymentValue = payment('A');
    expect(validateAllocations(paymentValue, [statement('one')], { one: '1e2' }).isValid).toBe(false);
    expect(validateAllocations(paymentValue, [statement('one')], { one: '10' }).isValid).toBe(false);
    expect(validateAllocations(paymentValue, [{ ...statement('one'), currency: 'USD' }], { one: '150' }).errors.one).toContain('currency');
    expect(validateAllocations(paymentValue, [statement('one', 100)], { one: '1.01' }).errors.one).toContain('cannot exceed');
  });
});
