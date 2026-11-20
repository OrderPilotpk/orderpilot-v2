// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, useLocation } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { FinanceTransactions } from '../features/superadmin/finance/FinanceTransactions';
import { FinanceLegacy } from '../features/superadmin/finance/FinanceLegacy';
import { signedPkr, transactionInfo } from '../features/superadmin/finance/transactionDisplay';
import type { RestaurantWalletTransaction } from '../features/superadmin/api/commercialBillingAdminApi';

const admin = vi.hoisted(() => ({
  restaurantWalletTransactions: vi.fn(), business: vi.fn(), setupAudit: vi.fn(), allStatements: vi.fn(), statement: vi.fn(),
  payments: vi.fn(), payment: vi.fn(), paymentProof: vi.fn(),
}));
const prepaid = vi.hoisted(() => ({ audit: vi.fn() }));
vi.mock('../features/superadmin/api/commercialBillingAdminApi', async (importOriginal) => ({ ...(await importOriginal<object>()), commercialBillingAdminApi: admin }));
vi.mock('../features/superadmin/api/prepaidAdminApi', async (importOriginal) => ({ ...(await importOriginal<object>()), prepaidAdminApi: prepaid }));
vi.mock('../api/superadmin.api', async (importOriginal) => ({ ...(await importOriginal<object>()), superAdminApi: { getBusinesses: vi.fn().mockResolvedValue({ data: [{ id: 'b2', name: 'Second Cafe' }], meta: null }) } }));

const tx = (over: Partial<RestaurantWalletTransaction>): RestaurantWalletTransaction => ({
  id: 't', type: 'credit', amount_minor: 100_000, balance_delta_minor: 100_000, reserved_delta_minor: 0, balance_after_minor: 100_000, currency: 'PKR',
  source_type: 'wallet_topup', source_id: null, order_number: null, reference: 'TOPUP-1', reverses_transaction_id: null, reason: null, created_at: '2026-11-10T10:00:00Z', ...over,
});
const meta = (current = 1, last = 1, total = 5) => ({ current_page: current, last_page: last, per_page: 20, total });

function Loc() { const l = useLocation(); return <div data-testid="loc">{l.pathname}{l.search}</div>; }
function mount(ui: React.ReactElement, entry: string) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><MemoryRouter initialEntries={[entry]}>{ui}<Loc /></MemoryRouter></QueryClientProvider>);
}

beforeEach(() => {
  Object.values(admin).forEach((m) => m.mockReset());
  prepaid.audit.mockReset();
  admin.business.mockResolvedValue({ business: { id: 'b1', name: 'Paid Kitchen', slug: 'paid' } });
  admin.setupAudit.mockResolvedValue({ data: [{ id: 'p1', action: 'payg_pricing.updated', reason: 'Raised cap', actor_id: 'u', actor: { name: 'Admin One' }, before: null, after: null, created_at: '2026-11-01T00:00:00Z' }], meta: meta() });
  prepaid.audit.mockResolvedValue({ data: [{ id: 'a1', action: 'billing_status.updated', reason: 'Paused for review', actor: { name: 'Ops' }, created_at: '2026-11-02T00:00:00Z' }], meta: meta() });
});
afterEach(cleanup);

describe('transaction wording', () => {
  it('keeps funding, held, released, spent and returned apart', () => {
    expect(transactionInfo({ type: 'credit', source_type: 'wallet_topup' })).toMatchObject({ label: 'Top-up credited', kind: 'funding' });
    expect(transactionInfo({ type: 'reservation', source_type: 'order' })).toMatchObject({ label: 'Held for order', kind: 'held' });
    expect(transactionInfo({ type: 'release', source_type: 'order' })).toMatchObject({ label: 'Hold released', kind: 'released' });
    expect(transactionInfo({ type: 'debit', source_type: 'order' })).toMatchObject({ label: 'Commission charged', kind: 'spent' });
    expect(transactionInfo({ type: 'reversal', source_type: 'order' })).toMatchObject({ label: 'Commission refunded', kind: 'returned' });
    expect(transactionInfo({ type: 'reversal', source_type: 'wallet_topup' })).toMatchObject({ label: 'Top-up reversed', kind: 'returned' });
    expect(transactionInfo({ type: 'reservation', source_type: null }).note).toMatch(/not spent/i);
    expect(transactionInfo({ type: 'credit', source_type: null }).note).toMatch(/not OrderPilot revenue/i);
  });
  it('signs amounts and shows no change as a dash', () => {
    expect(signedPkr(125_000)).toBe('+Rs. 1,250.00');
    expect(signedPkr(-7_500)).toBe('−Rs. 75.00');
    expect(signedPkr(0)).toBe('—');
  });
});

describe('Transactions & Audit', () => {
  it('without a restaurant shows platform policy history and says transactions are per restaurant', async () => {
    mount(<FinanceTransactions />, '/admin/finance?section=transactions');
    expect(await screen.findByTestId('policy-audit-row')).toBeTruthy();
    expect(screen.getByTestId('transactions-platform').textContent).toMatch(/recorded per restaurant/);
    expect(screen.getByTestId('incidents-link').getAttribute('href')).toBe('/admin/finance?section=incidents');
    expect(admin.restaurantWalletTransactions).not.toHaveBeenCalled(); // no invented global ledger
  });

  it('shows one restaurant ledger with held versus spent, balance after, pagination and the filter gap note', async () => {
    admin.restaurantWalletTransactions.mockImplementation(async (_id: string, f: { page?: number }) => (f.page === 2
      ? { data: [tx({ id: 'old', type: 'credit', reference: 'OLD-TOPUP' })], meta: meta(2, 2, 5) }
      : { data: [
        tx({ id: 'r', type: 'reservation', source_type: 'order', order_number: 'OP-1', balance_delta_minor: 0, reserved_delta_minor: 7_500, balance_after_minor: 100_000, reference: null }),
        tx({ id: 'd', type: 'debit', source_type: 'order', order_number: 'OP-1', balance_delta_minor: -7_500, reserved_delta_minor: -7_500, balance_after_minor: 92_500, reference: null }),
        tx({ id: 'c', type: 'credit' }),
      ], meta: meta(1, 2, 5) }));
    mount(<FinanceTransactions />, '/admin/finance?section=transactions&business_id=b1');
    const rows = await screen.findAllByTestId('transaction-row');
    expect(rows.map((r) => r.getAttribute('data-kind'))).toEqual(['held', 'spent', 'funding']);
    expect(rows[0].textContent).toContain('Held for order');
    expect(rows[0].textContent).toContain('+Rs. 75.00'); // held funds go up…
    expect(within(rows[0]).getAllByText('—').length).toBeGreaterThan(0); // …the wallet balance does not move
    expect(rows[1].textContent).toContain('Commission charged');
    expect(rows[1].textContent).toContain('−Rs. 75.00');
    expect(rows[1].textContent).toContain('Rs. 925.00');
    expect(rows[2].textContent).toContain('Top-up credited');
    expect(screen.getByTestId('filter-gap-note').textContent).toMatch(/Filtering by type or date is not available from the server yet/);
    expect((await screen.findAllByText('Paid Kitchen')).length).toBeGreaterThan(0);
    expect(screen.getByTestId('topup-decisions-link').getAttribute('href')).toBe('/admin/finance?section=wallets&business_id=b1');
    expect(await screen.findByTestId('audit-row')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Next' }));
    await waitFor(() => expect(admin.restaurantWalletTransactions).toHaveBeenLastCalledWith('b1', { page: 2, per_page: 20 }));
    expect(await screen.findByText('OLD-TOPUP')).toBeTruthy();
  });

  it('has empty and error states for the ledger', async () => {
    admin.restaurantWalletTransactions.mockResolvedValueOnce({ data: [], meta: meta(1, 1, 0) });
    mount(<FinanceTransactions />, '/admin/finance?section=transactions&business_id=b1');
    expect(await screen.findByTestId('no-transactions')).toBeTruthy();
    cleanup();
    admin.restaurantWalletTransactions.mockRejectedValueOnce(new Error('x'));
    mount(<FinanceTransactions />, '/admin/finance?section=transactions&business_id=b1');
    expect((await screen.findAllByTestId('error-box'))[0].textContent).toMatch(/could not be loaded/);
  });

  it('chooses a restaurant through the bounded lookup and writes business_id', async () => {
    admin.restaurantWalletTransactions.mockResolvedValue({ data: [], meta: meta(1, 1, 0) });
    mount(<FinanceTransactions />, '/admin/finance?section=transactions');
    await screen.findByTestId('policy-audit-row');
    fireEvent.change(screen.getByLabelText('Filter by restaurant'), { target: { value: 'Second' } });
    fireEvent.click(await screen.findByRole('button', { name: 'Second Cafe' }, { timeout: 2000 }));
    await waitFor(() => expect(screen.getByTestId('loc').textContent).toContain('business_id=b2'));
  });
});

describe('Legacy weekly billing', () => {
  const bill = { id: 's1', statement_number: 'WB-1001', business: { id: 'b1', name: 'Weekly Legacy' }, period: { start: '2026-11-02T00:00:00Z', end: '2026-11-09T00:00:00Z' }, statement_status: 'finalized', collection_status: 'unpaid', final_payable: { minor: 50_000, formatted: 'Rs. 500.00', currency: 'PKR' }, outstanding: { minor: 50_000, formatted: 'Rs. 500.00', currency: 'PKR' } };

  it('opens on the payments queue, explains the model and switches to weekly bills without nested tabs', async () => {
    admin.payments.mockResolvedValue({ data: [], meta: meta(1, 1, 0) });
    admin.allStatements.mockResolvedValue({ data: [bill], meta: meta(1, 1, 1) });
    mount(<FinanceLegacy />, '/admin/finance?section=legacy');
    expect(screen.getByTestId('legacy-banner').textContent).toMatch(/billed weekly, not from a wallet/);
    expect(screen.getByTestId('legacy-banner').textContent).toMatch(/stay available while any obligation is outstanding/);
    expect(screen.getByTestId('legacy-restaurants-link').getAttribute('href')).toBe('/admin/finance?section=restaurants&model=legacy');
    expect(screen.getByTestId('legacy-view-payments').getAttribute('aria-pressed')).toBe('true');
    await waitFor(() => expect(admin.payments).toHaveBeenCalled());
    expect(admin.allStatements).not.toHaveBeenCalled();
    fireEvent.click(screen.getByTestId('legacy-view-bills'));
    const row = await screen.findByTestId('weekly-bill-row');
    expect(row.textContent).toContain('WB-1001');
    expect(row.textContent).toContain('Unpaid');
    expect(within(row).getByRole('link', { name: 'Weekly Legacy' }).getAttribute('href')).toBe('/admin/finance/restaurants/b1#activity');
    expect(screen.getByTestId('loc').textContent).toContain('view=bills');
    expect(admin.allStatements).toHaveBeenCalledWith(expect.objectContaining({ page: 1, per_page: 15 }));
  });

  it('filters weekly bills on the server and resets to page 1', async () => {
    admin.allStatements.mockResolvedValue({ data: [bill], meta: meta(2, 3, 40) });
    mount(<FinanceLegacy />, '/admin/finance?section=legacy&view=bills');
    await screen.findByTestId('weekly-bill-row');
    fireEvent.click(screen.getByRole('button', { name: 'Next' }));
    await waitFor(() => expect(admin.allStatements).toHaveBeenLastCalledWith(expect.objectContaining({ page: 2 })));
    fireEvent.change(screen.getByLabelText('Filter by payment status'), { target: { value: 'unpaid' } });
    await waitFor(() => expect(admin.allStatements).toHaveBeenLastCalledWith(expect.objectContaining({ page: 1, collection_status: 'unpaid' })));
  });

  it('shows empty and error states for weekly bills', async () => {
    admin.allStatements.mockResolvedValueOnce({ data: [], meta: meta(1, 1, 0) });
    mount(<FinanceLegacy />, '/admin/finance?section=legacy&view=bills');
    expect(await screen.findByText(/No weekly bills were created in/)).toBeTruthy();
    cleanup();
    admin.allStatements.mockRejectedValueOnce(new Error('x'));
    mount(<FinanceLegacy />, '/admin/finance?section=legacy&view=bills');
    expect(await screen.findByText('Unable to load weekly bills.')).toBeTruthy();
  });
});
