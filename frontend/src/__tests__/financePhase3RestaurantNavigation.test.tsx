// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, useLocation, useNavigate } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

import { FinanceWalletTopUps } from '../features/superadmin/finance/FinanceWalletTopUps';
import { FinancePayments } from '../features/superadmin/finance/FinancePayments';
import { RestaurantWalletTab } from '../features/superadmin/finance/RestaurantWalletTab';
import { FinancePage, financeSectionParams } from '../features/superadmin/pages/FinancePage';
import { commercialBillingAdminApi, type WalletTopUpClaim } from '../features/superadmin/api/commercialBillingAdminApi';

vi.mock('sonner', () => ({ toast: { info: vi.fn(), success: vi.fn(), error: vi.fn() } }));
vi.mock('../features/superadmin/api/commercialBillingAdminApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/superadmin/api/commercialBillingAdminApi')>();
  return {
    ...actual,
    commercialBillingAdminApi: {
      walletTopUps: vi.fn(), walletTopUp: vi.fn(), walletTopUpProof: vi.fn(),
      verifyWalletTopUp: vi.fn(), rejectWalletTopUp: vi.fn(), reverseWalletTopUp: vi.fn(),
      payments: vi.fn(), payment: vi.fn(), statements: vi.fn(), paymentProof: vi.fn(),
      verifyPayment: vi.fn(), rejectPayment: vi.fn(), reversePayment: vi.fn(),
      restaurantWallet: vi.fn(), restaurantWalletTransactions: vi.fn(), restaurantWalletSummary: vi.fn(),
    },
  };
});
// Sections not under test.
vi.mock('../features/superadmin/finance/FinanceOverview', () => ({ FinanceOverview: () => <div>overview section</div> }));
vi.mock('../features/superadmin/finance/FinanceRestaurantBilling', () => ({ FinanceRestaurantBilling: () => <div>restaurants section</div> }));
vi.mock('../features/superadmin/finance/FinanceCosts', () => ({ FinanceCosts: () => <div>costs section</div> }));
vi.mock('../features/superadmin/finance/FinanceSetup', () => ({ FinanceSetup: () => <div>setup section</div> }));

const api = vi.mocked(commercialBillingAdminApi);

const claim = (over: Partial<WalletTopUpClaim> = {}): WalletTopUpClaim => ({
  id: 't1', business_id: 'biz-1', business_name: 'Turkish Hub', amount_minor: 125_000, currency: 'PKR', payment_method: 'jazzcash', reference: 'JC-77',
  status: 'pending_verification', notes: null, has_proof: false, proof_mime_type: null, submitted_at: '2026-11-10T10:00:00Z',
  verified_at: null, rejected_at: null, rejection_reason: null, reversed_at: null, reversal_reason: null, ...over,
});
const meta = (total: number, last = 1, current = 1) => ({ current_page: current, last_page: last, per_page: 20, total });

// Each restaurant has its own claims in every status; the mock honours business_id like the real endpoint does.
const seedClaims = (): Record<string, WalletTopUpClaim[]> => ({
  'biz-1': [
    claim({ id: 'a1', status: 'pending_verification', reference: 'HUB-PENDING' }),
    claim({ id: 'a2', status: 'verified', reference: 'HUB-VERIFIED', verified_at: '2026-11-10T11:00:00Z' }),
    claim({ id: 'a3', status: 'rejected', reference: 'HUB-REJECTED', rejected_at: '2026-11-10T11:00:00Z', rejection_reason: 'No funds' }),
    claim({ id: 'a4', status: 'reversed', reference: 'HUB-REVERSED', verified_at: '2026-11-10T11:00:00Z', reversed_at: '2026-11-10T12:00:00Z' }),
  ],
  'biz-2': [claim({ id: 'b1', business_id: 'biz-2', business_name: 'Lahore Grill', status: 'verified', reference: 'GRILL-1' })],
});
let claimsFor = seedClaims();
const allClaims = () => Object.values(claimsFor).flat();

function topUpsImpl(filters: { business_id?: string; status?: string; page?: number } = {}) {
  let rows = filters.business_id ? (claimsFor[filters.business_id] ?? []) : allClaims();
  if (filters.status) rows = rows.filter((row) => row.status === filters.status);
  // Two pages so pagination can be exercised; the content is the same per page.
  return Promise.resolve({ data: rows, meta: meta(rows.length * 2, 2, filters.page ?? 1) });
}

const lastTopUpFilters = () => api.walletTopUps.mock.calls.at(-1)?.[0] ?? {};

let location: ReturnType<typeof useLocation>;
let navigateTo: ReturnType<typeof useNavigate>;
function Probe() {
  location = useLocation();
  navigateTo = useNavigate();
  return null;
}

const newClient = () => new QueryClient({ defaultOptions: { queries: { retry: false } } });
function wrap(ui: React.ReactElement, entry: string) {
  return render(
    <QueryClientProvider client={newClient()}>
      <MemoryRouter initialEntries={[entry]}><Probe />{ui}</MemoryRouter>
    </QueryClientProvider>,
  );
}

const clickTab = (name: RegExp) => {
  const tab = screen.getByRole('tab', { name });
  fireEvent.mouseDown(tab);
  fireEvent.click(tab);
};

beforeEach(() => {
  vi.clearAllMocks();
  claimsFor = seedClaims();
  api.walletTopUps.mockImplementation(topUpsImpl as never);
  api.walletTopUp.mockImplementation(async (id: string) => allClaims().find((row) => row.id === id)!);
  api.payments.mockResolvedValue({ data: [], meta: meta(0) } as never);
});
afterEach(cleanup);

describe('Wallet Top-ups: restaurant filter from the URL', () => {
  it('shows the selected restaurant\'s full history in every status, not just pending claims', async () => {
    wrap(<FinanceWalletTopUps />, '/admin/finance?section=wallet-topups&business_id=biz-1');

    expect(await screen.findByText('HUB-PENDING')).toBeTruthy();
    for (const ref of ['HUB-VERIFIED', 'HUB-REJECTED', 'HUB-REVERSED']) expect(screen.getByText(ref)).toBeTruthy();
    expect(lastTopUpFilters()).toMatchObject({ business_id: 'biz-1', page: 1 });
    expect(lastTopUpFilters().status).toBeUndefined();
    expect((screen.getByLabelText('Filter top-up status') as HTMLSelectElement).value).toBe('');

    const banner = screen.getByTestId('topups-business-filter');
    expect(banner.textContent).toContain('Turkish Hub');
    expect(banner.textContent).toContain('biz-1');
    expect(banner.textContent).toContain('not wallet totals');
  });

  it('never shows another restaurant\'s claims', async () => {
    wrap(<FinanceWalletTopUps />, '/?business_id=biz-1');
    await screen.findByText('HUB-PENDING');
    expect(screen.queryByText('GRILL-1')).toBeNull();
    expect(screen.queryByText('Lahore Grill')).toBeNull();
    expect(api.walletTopUps.mock.calls.every(([filters]) => filters?.business_id === 'biz-1')).toBe(true);
  });

  it('still filters by status within the restaurant', async () => {
    wrap(<FinanceWalletTopUps />, '/?business_id=biz-1');
    await screen.findByText('HUB-PENDING');
    fireEvent.change(screen.getByLabelText('Filter top-up status'), { target: { value: 'rejected' } });
    expect(await screen.findByText('HUB-REJECTED')).toBeTruthy();
    expect(screen.queryByText('HUB-PENDING')).toBeNull();
    expect(lastTopUpFilters()).toMatchObject({ business_id: 'biz-1', status: 'rejected', page: 1 });
  });

  it('without a restaurant it is still the pending queue across all restaurants', async () => {
    wrap(<FinanceWalletTopUps />, '/admin/finance?section=wallet-topups');
    await screen.findByText('HUB-PENDING');
    expect(lastTopUpFilters()).toMatchObject({ status: 'pending_verification' });
    expect(lastTopUpFilters().business_id).toBeUndefined();
    expect(screen.queryByTestId('topups-business-filter')).toBeNull();
  });

  it('Clear filter removes only the restaurant from the URL and lists every restaurant again', async () => {
    wrap(<FinanceWalletTopUps />, '/admin/finance?section=wallet-topups&business_id=biz-1');
    await screen.findByText('HUB-PENDING');
    fireEvent.click(screen.getByRole('button', { name: 'Clear filter' }));

    expect(await screen.findByText('GRILL-1')).toBeTruthy();
    expect(screen.queryByTestId('topups-business-filter')).toBeNull();
    expect(new URLSearchParams(location.search).get('business_id')).toBeNull();
    expect(new URLSearchParams(location.search).get('section')).toBe('wallet-topups');
    expect(lastTopUpFilters().business_id).toBeUndefined();
  });

  it('resets to page 1 and the full history when the restaurant changes, with separate cached results', async () => {
    wrap(<FinanceWalletTopUps />, '/admin/finance?section=wallet-topups&business_id=biz-1');
    await screen.findByText('HUB-PENDING');
    fireEvent.change(screen.getByLabelText('Filter top-up status'), { target: { value: 'verified' } });
    await screen.findByText('HUB-VERIFIED');
    await waitFor(() => expect(screen.queryByText('HUB-PENDING')).toBeNull());
    await waitFor(() => expect((screen.getByRole('button', { name: 'Next' }) as HTMLButtonElement).disabled).toBe(false));
    fireEvent.click(screen.getByRole('button', { name: 'Next' }));
    await waitFor(() => expect(lastTopUpFilters()).toMatchObject({ business_id: 'biz-1', status: 'verified', page: 2 }));

    act(() => navigateTo('/admin/finance?section=wallet-topups&business_id=biz-2'));

    expect(await screen.findByText('GRILL-1')).toBeTruthy();
    expect(screen.queryByText('HUB-VERIFIED')).toBeNull();
    expect(lastTopUpFilters()).toMatchObject({ business_id: 'biz-2', page: 1 });
    expect(lastTopUpFilters().status).toBeUndefined();
    expect(screen.getByTestId('topups-business-filter').textContent).toContain('Lahore Grill');
  });

  it('shows loading, error with retry, and a restaurant-specific empty state', async () => {
    let fail = true;
    api.walletTopUps.mockImplementation((async (filters: { business_id?: string }) => {
      if (fail) throw new Error('boom');
      return filters.business_id === 'biz-empty' ? { data: [], meta: meta(0) } : topUpsImpl(filters);
    }) as never);
    wrap(<FinanceWalletTopUps />, '/?business_id=biz-empty');
    expect(screen.getByLabelText('Loading top-ups')).toBeTruthy();
    expect(await screen.findByText(/could not be loaded/)).toBeTruthy();

    fail = false;
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
    expect(await screen.findByText('No wallet top-ups found for this restaurant.')).toBeTruthy();
  });

  it('review and decisions keep working inside the filtered view', async () => {
    api.rejectWalletTopUp.mockResolvedValue(claim({ id: 'a1', status: 'rejected' }));
    wrap(<FinanceWalletTopUps />, '/?business_id=biz-1');
    await screen.findByText('HUB-PENDING');
    fireEvent.click(screen.getAllByRole('button', { name: 'Review' })[0]);
    await screen.findByText('Top-up review');
    fireEvent.click(await screen.findByRole('button', { name: 'Reject' }));
    fireEvent.change(screen.getByLabelText('Reason'), { target: { value: 'Reference not found' } });
    fireEvent.click(screen.getByRole('button', { name: 'Reject top-up' }));
    await waitFor(() => expect(api.rejectWalletTopUp).toHaveBeenCalledWith('a1', 'Reference not found'));
  });
});

describe('Wallet Top-ups: review state when the restaurant changes', () => {
  beforeEach(() => {
    (URL as any).createObjectURL = vi.fn(() => 'blob:proof-a');
    (URL as any).revokeObjectURL = vi.fn();
  });

  const openReviewOf = async (reference: string) => {
    const row = (await screen.findByText(reference)).closest('tr')!;
    fireEvent.click(within(row).getByRole('button', { name: 'Review' }));
    await screen.findByText('Top-up review');
  };

  it('closes restaurant A\'s review, proof preview and verify confirmation when navigating to restaurant B', async () => {
    claimsFor['biz-1'][0] = claim({ id: 'a1', status: 'pending_verification', reference: 'HUB-PENDING', has_proof: true, proof_mime_type: 'image/png' });
    api.walletTopUpProof.mockResolvedValue(new Blob(['x'], { type: 'image/png' }));
    wrap(<FinanceWalletTopUps />, '/admin/finance?section=wallet-topups&business_id=biz-1');
    await openReviewOf('HUB-PENDING');

    fireEvent.click(await screen.findByRole('button', { name: /View Proof/ }));
    expect(await screen.findByAltText('Payment proof')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Verify Payment' }));
    fireEvent.click(await screen.findByLabelText('I confirmed the funds were received'));
    expect((screen.getByRole('button', { name: 'Verify and credit wallet' }) as HTMLButtonElement).disabled).toBe(false);

    act(() => navigateTo('/admin/finance?section=wallet-topups&business_id=biz-2'));

    expect(await screen.findByText('GRILL-1')).toBeTruthy();
    await waitFor(() => expect(screen.queryByText('Top-up review')).toBeNull());
    expect(screen.queryByText('Verify wallet top-up')).toBeNull();
    expect(screen.queryByRole('button', { name: 'Verify and credit wallet' })).toBeNull();
    expect(screen.queryByAltText('Payment proof')).toBeNull();
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:proof-a');
    expect(api.verifyWalletTopUp).not.toHaveBeenCalled();
  });

  it('closes an open reject reason dialog when the restaurant filter is removed from the URL (e.g. browser back)', async () => {
    wrap(<FinanceWalletTopUps />, '/admin/finance?section=wallet-topups&business_id=biz-1');
    await openReviewOf('HUB-PENDING');
    fireEvent.click(await screen.findByRole('button', { name: 'Reject' }));
    fireEvent.change(screen.getByLabelText('Reason'), { target: { value: 'Wrong amount' } });

    // The modal blocks the page, so only a URL change (history, link) can change the scope while it is open.
    act(() => navigateTo('/admin/finance?section=wallet-topups'));

    expect(await screen.findByText('GRILL-1')).toBeTruthy();
    await waitFor(() => expect(screen.queryByText('Reject wallet top-up')).toBeNull());
    expect(screen.queryByText('Top-up review')).toBeNull();
    expect(api.rejectWalletTopUp).not.toHaveBeenCalled();
  });

  it('after switching, restaurant B\'s claim can be reviewed and verified normally', async () => {
    const pendingB = claim({ id: 'b2', business_id: 'biz-2', business_name: 'Lahore Grill', status: 'pending_verification', reference: 'GRILL-PENDING' });
    claimsFor['biz-2'].push(pendingB);
    api.verifyWalletTopUp.mockResolvedValue({ ...pendingB, status: 'verified' });
    wrap(<FinanceWalletTopUps />, '/admin/finance?section=wallet-topups&business_id=biz-1');
    await openReviewOf('HUB-PENDING');

    act(() => navigateTo('/admin/finance?section=wallet-topups&business_id=biz-2'));
    await waitFor(() => expect(screen.queryByText('Top-up review')).toBeNull());

    await openReviewOf('GRILL-PENDING');
    fireEvent.click(await screen.findByRole('button', { name: 'Verify Payment' }));
    expect(screen.getAllByText('Lahore Grill').length).toBeGreaterThan(0);
    fireEvent.click(await screen.findByLabelText('I confirmed the funds were received'));
    fireEvent.click(screen.getByRole('button', { name: 'Verify and credit wallet' }));
    await waitFor(() => expect(api.verifyWalletTopUp).toHaveBeenCalledTimes(1));
    expect(api.verifyWalletTopUp).toHaveBeenCalledWith('b2');
  });
});

describe('Finance section navigation', () => {
  const params = (search: string) => new URLSearchParams(search);

  it('carries the restaurant only between Weekly Payments and Wallet Top-ups', () => {
    expect(financeSectionParams(params('section=payments&business_id=biz-1'), 'payments', 'wallet-topups').toString())
      .toBe('section=wallet-topups&business_id=biz-1');
    expect(financeSectionParams(params('section=wallet-topups&business_id=biz-1'), 'wallet-topups', 'payments').toString())
      .toBe('section=payments&business_id=biz-1');
  });

  it('drops the restaurant and other section filters everywhere else', () => {
    expect(financeSectionParams(params('section=wallet-topups&business_id=biz-1'), 'wallet-topups', 'overview').toString()).toBe('section=overview');
    // The restaurant detail sheet's own params must not leak into the claim queues.
    expect(financeSectionParams(params('section=restaurants&business_id=biz-1&detail_tab=wallet'), 'restaurants', 'payments').toString()).toBe('section=payments');
    expect(financeSectionParams(params('section=overview&period=custom&start=2026-10-01'), 'overview', 'costs').toString()).toBe('section=costs');
  });

  it('switching tabs on the Finance page keeps the restaurant and browser history works', async () => {
    wrap(<FinancePage />, '/admin/finance?section=payments&business_id=biz-1');
    expect(await screen.findByRole('heading', { name: 'Weekly Payments' })).toBeTruthy();
    await waitFor(() => expect(api.payments).toHaveBeenCalledWith(expect.objectContaining({ business_id: 'biz-1' })));

    clickTab(/Wallet Top-ups/);
    expect(await screen.findByText('HUB-PENDING')).toBeTruthy();
    expect(location.search).toBe('?section=wallet-topups&business_id=biz-1');
    expect(lastTopUpFilters()).toMatchObject({ business_id: 'biz-1' });

    clickTab(/Overview/);
    expect(await screen.findByText('overview section')).toBeTruthy();
    expect(location.search).toBe('?section=overview');

    act(() => navigateTo(-1));
    expect(await screen.findByText('HUB-PENDING')).toBeTruthy();
    expect(location.search).toBe('?section=wallet-topups&business_id=biz-1');
    act(() => navigateTo(-1));
    expect(await screen.findByRole('heading', { name: 'Weekly Payments' })).toBeTruthy();
    expect(location.search).toBe('?section=payments&business_id=biz-1');
  });

  it('labels the weekly tab Weekly Payments', () => {
    wrap(<FinancePage />, '/admin/finance?section=overview');
    expect(screen.getByRole('tab', { name: 'Weekly Payments' })).toBeTruthy();
    expect(screen.getByRole('tab', { name: 'Wallet Top-ups' })).toBeTruthy();
  });
});

describe('Weekly Payments clarity', () => {
  it('explains it handles legacy weekly bill payments, not wallet top-ups, and keeps the restaurant filter', async () => {
    wrap(<FinancePayments />, '/admin/finance?section=payments&business_id=biz-1');
    expect(screen.getByRole('heading', { name: 'Weekly Payments' })).toBeTruthy();
    const scope = screen.getByTestId('weekly-payments-scope').textContent ?? '';
    expect(scope).toContain('legacy weekly billing');
    expect(scope).toContain('Wallet Top-ups');
    expect(screen.getByText('Filtered for Restaurant ID:')).toBeTruthy();
    await waitFor(() => expect(api.payments).toHaveBeenCalledWith(expect.objectContaining({ business_id: 'biz-1', status: 'pending_verification' })));
    expect(api.walletTopUps).not.toHaveBeenCalled();
  });
});

describe('Restaurant wallet tab navigation', () => {
  it('links to the restaurant\'s Wallet Top-ups history', async () => {
    api.restaurantWallet.mockResolvedValue({ billing_mode: 'prepaid_payg', is_prepaid: true, wallet: { currency: 'PKR', balance_minor: 0, reserved_minor: 0, available_minor: 0 } });
    api.restaurantWalletTransactions.mockResolvedValue({ data: [], meta: meta(0) } as never);
    api.restaurantWalletSummary.mockResolvedValue({ business_id: 'biz-1', period: { start: '', end: '', semantics: '[start,end)' }, currency: 'PKR', net_topups_received: { minor: 0, formatted: 'Rs. 0.00', currency: 'PKR' }, net_commissions_collected: { minor: 0, formatted: 'Rs. 0.00', currency: 'PKR' } });
    wrap(<RestaurantWalletTab businessId="biz-1" />, '/admin/finance?section=restaurants&business_id=biz-1&detail_tab=wallet');

    const link = await screen.findByRole('link', { name: /View in Wallet Top-ups/ });
    expect(link.getAttribute('href')).toBe('/admin/finance?section=wallet-topups&business_id=biz-1');
    fireEvent.click(link);
    expect(location.pathname).toBe('/admin/finance');
    expect(location.search).toBe('?section=wallet-topups&business_id=biz-1');
  });
});
