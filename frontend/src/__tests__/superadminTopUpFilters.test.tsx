// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { FinanceWalletTopUps } from '../features/superadmin/finance/FinanceWalletTopUps';
import { commercialBillingAdminApi, type WalletTopUpClaim } from '../features/superadmin/api/commercialBillingAdminApi';
import { superAdminApi } from '../api/superadmin.api';

vi.mock('sonner', () => ({ toast: { info: vi.fn(), success: vi.fn(), error: vi.fn() } }));
vi.mock('../features/superadmin/api/commercialBillingAdminApi', () => ({
  commercialBillingAdminApi: { walletTopUps: vi.fn(), walletTopUp: vi.fn(), walletTopUpProof: vi.fn(), verifyWalletTopUp: vi.fn(), rejectWalletTopUp: vi.fn(), reverseWalletTopUp: vi.fn() },
}));
const api = vi.mocked(commercialBillingAdminApi);

const claim = (over: Partial<WalletTopUpClaim> = {}): WalletTopUpClaim => ({
  id: 't1', business_id: 'biz-1', business_name: 'Turkish Hub', amount_minor: 125_000, currency: 'PKR', payment_method: 'jazzcash', reference: 'JC-77',
  status: 'pending_verification', notes: null, has_proof: true, proof_mime_type: 'image/png', submitted_at: '2026-11-10T10:00:00Z',
  verified_at: null, rejected_at: null, rejection_reason: null, reversed_at: null, reversal_reason: null, ...over,
});
const page = (rows: WalletTopUpClaim[], current = 1, last = 1) => ({ data: rows, meta: { current_page: current, last_page: last, per_page: 20, total: rows.length } });

function mount(entry = '/admin/finance?section=wallet-topups') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><MemoryRouter initialEntries={[entry]}><FinanceWalletTopUps /></MemoryRouter></QueryClientProvider>);
}
const last = () => api.walletTopUps.mock.calls.at(-1)![0] as Record<string, unknown>;

beforeEach(() => {
  vi.clearAllMocks();
  api.walletTopUps.mockResolvedValue(page([claim()]));
  vi.spyOn(superAdminApi, 'getBusinesses').mockResolvedValue({ data: [{ id: 'biz-9', name: 'Second Cafe' } as never], meta: null });
});
afterEach(() => { cleanup(); vi.restoreAllMocks(); });

describe('Wallet Top-up restaurant and payment-method filters', () => {
  it('maps the payment-method filter exactly to the backend parameter', async () => {
    mount();
    await screen.findByTestId('topup-claim-row');
    expect(last().payment_method).toBeUndefined();
    fireEvent.change(screen.getByLabelText('Filter top-up payment method'), { target: { value: 'easypaisa' } });
    await waitFor(() => expect(last()).toMatchObject({ payment_method: 'easypaisa', status: 'pending_verification', page: 1 }));
  });

  it('filters by a searched restaurant through business_id, bounded by the lookup search', async () => {
    mount();
    await screen.findByTestId('topup-claim-row');
    fireEvent.change(screen.getByLabelText('Filter by restaurant'), { target: { value: 'Second' } });
    fireEvent.click(await screen.findByRole('button', { name: 'Second Cafe' }, { timeout: 2000 }));
    expect(superAdminApi.getBusinesses).toHaveBeenCalledWith({ search: 'Second' });
    await waitFor(() => expect(last().business_id).toBe('biz-9'));
    expect(screen.getByTestId('topups-picked-restaurant').textContent).toContain('Second Cafe');
    fireEvent.click(screen.getByRole('button', { name: 'Clear restaurant filter' }));
    await waitFor(() => expect(last().business_id).toBeUndefined());
  });

  it('resets to page 1 when a filter changes and never shows old rows under a new filter', async () => {
    api.walletTopUps.mockImplementation(async (f) => (f?.payment_method === 'jazzcash' ? page([claim({ id: 'j', reference: 'ONLY-JAZZ' })]) : page([claim({ id: 'p1', reference: 'PAGE-ONE' })], f?.page ?? 1, 3)));
    mount();
    await screen.findByText('PAGE-ONE');
    fireEvent.click(screen.getByRole('button', { name: 'Next' }));
    await waitFor(() => expect(last().page).toBe(2));
    let release!: () => void;
    api.walletTopUps.mockImplementation((f) => new Promise((resolve) => { release = () => resolve(page([claim({ id: 'j', reference: 'ONLY-JAZZ' })])); void f; }));
    fireEvent.change(screen.getByLabelText('Filter top-up payment method'), { target: { value: 'jazzcash' } });
    await waitFor(() => expect(last()).toMatchObject({ page: 1, payment_method: 'jazzcash' }));
    expect(screen.queryByText('PAGE-ONE')).toBeNull(); // old rows are not left under the new filter while it loads
    release();
    expect(await screen.findByText('ONLY-JAZZ')).toBeTruthy();
  });

  it('clears all filters at once and keeps search and status behaviour', async () => {
    mount();
    await screen.findByTestId('topup-claim-row');
    fireEvent.change(screen.getByLabelText('Search top-ups'), { target: { value: 'JC-77' } });
    fireEvent.change(screen.getByLabelText('Filter top-up payment method'), { target: { value: 'jazzcash' } });
    await waitFor(() => expect(last()).toMatchObject({ search: 'JC-77', payment_method: 'jazzcash', status: 'pending_verification' }));
    fireEvent.click(screen.getByTestId('topups-clear-filters'));
    await waitFor(() => expect(last().search).toBeUndefined());
    expect(last().payment_method).toBeUndefined();
    expect(last().status).toBeUndefined();
    expect(screen.queryByTestId('topups-clear-filters')).toBeNull();
  });

  it('keeps an existing business_id link working and lets the restaurant be changed', async () => {
    mount('/admin/finance?section=wallet-topups&business_id=biz-1');
    await screen.findByTestId('topup-claim-row');
    expect(last().business_id).toBe('biz-1');
    expect(screen.getByTestId('topups-business-filter')).toBeTruthy();
    expect(screen.getByTestId('topups-picked-restaurant').textContent).toContain('Turkish Hub');
  });

  it('shows the error state for a failed filtered request', async () => {
    api.walletTopUps.mockRejectedValue(new Error('boom'));
    mount();
    expect(await screen.findByText(/could not be loaded/)).toBeTruthy();
  });
});
