// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, renderHook, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { toast } from 'sonner';

import { FinanceWalletTopUps } from '../features/superadmin/finance/FinanceWalletTopUps';
import { FinancePage } from '../features/superadmin/pages/FinancePage';
import { AdminSidebar } from '../features/superadmin/components/AdminSidebar';
import { DashboardPage } from '../features/superadmin/pages/DashboardPage';
import { commercialBillingAdminApi, type WalletTopUpClaim } from '../features/superadmin/api/commercialBillingAdminApi';
import { superAdminApi, type PendingWalletTopUpNotification, type SuperAdminNotifications } from '../api/superadmin.api';
import { useAdminNotifications } from '../hooks/useAdminNotifications';
import * as superadminHooks from '../hooks/useSuperAdmin';

vi.mock('sonner', () => ({ toast: { info: vi.fn(), success: vi.fn(), error: vi.fn() } }));
vi.mock('recharts', () => ({
  ResponsiveContainer: ({ children }: any) => <div>{children}</div>,
  LineChart: () => null, Line: () => null, XAxis: () => null, YAxis: () => null, CartesianGrid: () => null,
  Tooltip: () => null, PieChart: () => null, Pie: () => null, Cell: () => null, BarChart: () => null, Bar: () => null, Legend: () => null,
}));
vi.mock('../features/superadmin/api/commercialBillingAdminApi', () => ({
  commercialBillingAdminApi: {
    overview: vi.fn().mockResolvedValue({ net_revenue: { formatted: 'Rs. 0' } }),
    walletTopUps: vi.fn(), walletTopUp: vi.fn(), walletTopUpProof: vi.fn(),
    verifyWalletTopUp: vi.fn(), rejectWalletTopUp: vi.fn(), reverseWalletTopUp: vi.fn(),
  },
}));
// The other Finance sections are not under test here.
vi.mock('../features/superadmin/finance/FinanceOverview', () => ({ FinanceOverview: () => <div>overview section</div> }));
vi.mock('../features/superadmin/finance/FinanceRestaurantsDirectory', () => ({ FinanceRestaurantsDirectory: () => <div>restaurants section</div> }));
vi.mock('../features/superadmin/finance/FinanceTransactions', () => ({ FinanceTransactions: () => <div>transactions section</div> }));
vi.mock('../features/superadmin/finance/FinanceCosts', () => ({ FinanceCosts: () => <div>costs section</div> }));
vi.mock('../features/superadmin/finance/FinanceSettings', () => ({ FinanceSettings: () => <div>setup section</div> }));

const api = vi.mocked(commercialBillingAdminApi);

const claim = (over: Partial<WalletTopUpClaim> = {}): WalletTopUpClaim => ({
  id: 't1', business_id: 'biz-1', business_name: 'Turkish Hub', amount_minor: 125_000, currency: 'PKR', payment_method: 'jazzcash', reference: 'JC-77',
  status: 'pending_verification', notes: 'Paid at noon', has_proof: true, proof_mime_type: 'image/png', submitted_at: '2026-11-10T10:00:00Z',
  verified_at: null, rejected_at: null, rejection_reason: null, reversed_at: null, reversal_reason: null, ...over,
});

const page = (rows: WalletTopUpClaim[]) => ({ data: rows, meta: { current_page: 1, last_page: 1, per_page: 20, total: rows.length } });

const newClient = () => new QueryClient({ defaultOptions: { queries: { retry: false } } });
function wrap(ui: React.ReactElement, client = newClient(), entry = '/') {
  return render(<QueryClientProvider client={client}><MemoryRouter initialEntries={[entry]}>{ui}</MemoryRouter></QueryClientProvider>);
}

async function openReview(client = newClient()) {
  wrap(<FinanceWalletTopUps />, client);
  fireEvent.click(await screen.findByText('Review'));
  await screen.findByText('Top-up review');
  await screen.findByText('Paid at noon');
  return client;
}

beforeEach(() => {
  vi.clearAllMocks();
  api.walletTopUps.mockResolvedValue(page([claim()]));
  api.walletTopUp.mockResolvedValue(claim());
  (URL as any).createObjectURL = vi.fn(() => 'blob:proof');
  (URL as any).revokeObjectURL = vi.fn();
});
afterEach(cleanup);

describe('the Wallet Top-ups section', () => {
  it('lists pending claims by default with the amount in PKR', async () => {
    wrap(<FinanceWalletTopUps />);
    const row = await screen.findByTestId('topup-claim-row');
    expect(row.textContent).toContain('Turkish Hub');
    expect(row.textContent).toContain('Rs. 1,250.00');
    expect(row.textContent).toContain('jazzcash');
    expect(row.textContent).toContain('JC-77');
    expect(row.textContent).toContain('Pending');
    expect(api.walletTopUps).toHaveBeenCalledWith(expect.objectContaining({ status: 'pending_verification', page: 1 }));
  });

  it('filters by status and shows empty and error states', async () => {
    api.walletTopUps.mockResolvedValueOnce(page([]));
    wrap(<FinanceWalletTopUps />);
    expect(await screen.findByText('No wallet top-ups need checking.')).toBeTruthy();

    api.walletTopUps.mockResolvedValue(page([claim({ id: 'v1', status: 'verified' })]));
    fireEvent.change(screen.getByLabelText('Filter top-up status'), { target: { value: 'verified' } });
    await waitFor(() => expect(api.walletTopUps).toHaveBeenLastCalledWith(expect.objectContaining({ status: 'verified' })));
    expect((await screen.findByTestId('topup-claim-row')).textContent).toContain('Verified');

    api.walletTopUps.mockRejectedValue(new Error('boom'));
    fireEvent.change(screen.getByLabelText('Filter top-up status'), { target: { value: 'rejected' } });
    expect(await screen.findByText(/could not be loaded/)).toBeTruthy();
  });

  it('review loads the chosen claim and shows its details, never a storage path', async () => {
    api.walletTopUps.mockResolvedValue(page([claim({ id: 'a', reference: 'A-1' }), claim({ id: 'b', reference: 'B-2' })]));
    api.walletTopUp.mockImplementation(async (id: string) => claim({ id, reference: id === 'b' ? 'B-2' : 'A-1', notes: 'Paid at noon' }));
    wrap(<FinanceWalletTopUps />);
    const buttons = await screen.findAllByText('Review');
    fireEvent.click(buttons[1]);
    await screen.findByText('Top-up review');
    await waitFor(() => expect(api.walletTopUp).toHaveBeenCalledWith('b'));
    expect(await screen.findByText('Paid at noon')).toBeTruthy();
    expect(screen.getAllByText('B-2').length).toBeGreaterThan(0);
    expect(document.body.textContent).not.toMatch(/private\/|proof_path|sha256/);
  });

  it('previews proof through the authenticated endpoint as a blob, image and PDF alike', async () => {
    api.walletTopUpProof.mockResolvedValue(new Blob(['x'], { type: 'image/png' }));
    await openReview();
    fireEvent.click(screen.getByText('View Proof'));
    const img = await screen.findByAltText('Payment proof');
    expect(api.walletTopUpProof).toHaveBeenCalledWith('t1');
    expect(img.getAttribute('src')).toBe('blob:proof');
    cleanup();

    api.walletTopUp.mockResolvedValue(claim({ proof_mime_type: 'application/pdf' }));
    await openReview();
    fireEvent.click(screen.getByText('View Proof'));
    expect((await screen.findByTitle('Payment proof preview')).getAttribute('src')).toBe('blob:proof');
  });

  it('shows a proof error without any false success', async () => {
    api.walletTopUpProof.mockRejectedValue(new Error('Payment proof file is unavailable.'));
    await openReview();
    fireEvent.click(screen.getByText('View Proof'));
    expect((await screen.findByRole('alert')).textContent).toContain('unavailable');
  });
});

describe('verifying', () => {
  it('needs an explicit confirmation of received funds, then calls the verify endpoint once and refreshes the notification count', async () => {
    api.verifyWalletTopUp.mockResolvedValue(claim({ status: 'verified' }));
    const client = newClient();
    const invalidate = vi.spyOn(client, 'invalidateQueries');
    await openReview(client);

    fireEvent.click(screen.getByText('Verify Payment'));
    expect(screen.getByText(/proof alone is not confirmation of payment/)).toBeTruthy();
    const confirm = screen.getByText('Verify and credit wallet') as HTMLButtonElement;
    expect(confirm.closest('button')!.disabled).toBe(true);
    fireEvent.click(confirm);
    expect(api.verifyWalletTopUp).not.toHaveBeenCalled();

    fireEvent.click(screen.getByLabelText('I confirmed the funds were received'));
    fireEvent.click(screen.getByText('Verify and credit wallet'));
    await waitFor(() => expect(toast.success).toHaveBeenCalled());
    expect(api.verifyWalletTopUp).toHaveBeenCalledTimes(1);
    expect(api.verifyWalletTopUp).toHaveBeenCalledWith('t1');
    expect(api.rejectWalletTopUp).not.toHaveBeenCalled();
    const keys = invalidate.mock.calls.map((c) => JSON.stringify((c[0] as any).queryKey));
    expect(keys).toContain(JSON.stringify(['admin-notifications']));
    expect(keys.some((k) => k.includes('finance-wallet-topups'))).toBe(true);
  });

  it('repeated clicks send one request while it is running', async () => {
    let finish: (v: any) => void = () => undefined;
    api.verifyWalletTopUp.mockImplementation(() => new Promise((resolve) => { finish = resolve; }));
    await openReview();
    fireEvent.click(screen.getByText('Verify Payment'));
    fireEvent.click(screen.getByLabelText('I confirmed the funds were received'));
    const button = screen.getByText('Verify and credit wallet');
    fireEvent.click(button);
    fireEvent.click(button);
    fireEvent.click(button);
    await waitFor(() => expect(api.verifyWalletTopUp).toHaveBeenCalledTimes(1));
    fireEvent.click(button); // still running
    await act(async () => { await new Promise((resolve) => setTimeout(resolve, 20)); });
    expect(api.verifyWalletTopUp).toHaveBeenCalledTimes(1);
    await act(async () => { finish(claim({ status: 'verified' })); });
    expect(api.verifyWalletTopUp).toHaveBeenCalledTimes(1);
  });

  it('a claim another admin already processed (422) shows the error, no false success, and re-reads the real state', async () => {
    api.verifyWalletTopUp.mockRejectedValue(new Error('WALLET_TOPUP_NOT_PENDING: This top-up was already processed.'));
    await openReview();
    const detailCalls = api.walletTopUp.mock.calls.length;
    fireEvent.click(screen.getByText('Verify Payment'));
    fireEvent.click(screen.getByLabelText('I confirmed the funds were received'));
    fireEvent.click(screen.getByText('Verify and credit wallet'));

    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('WALLET_TOPUP_NOT_PENDING: This top-up was already processed.'));
    expect(toast.success).not.toHaveBeenCalled();
    await waitFor(() => expect(api.walletTopUp.mock.calls.length).toBeGreaterThan(detailCalls));
  });
});

describe('rejecting and reversing', () => {
  it('reject needs a reason, calls the reject endpoint and never credits', async () => {
    api.rejectWalletTopUp.mockResolvedValue(claim({ status: 'rejected' }));
    await openReview();
    fireEvent.click(screen.getByText('Reject'));
    expect(screen.getByText(/does not credit the wallet/)).toBeTruthy();
    const submit = screen.getByText('Reject top-up').closest('button') as HTMLButtonElement;
    expect(submit.disabled).toBe(true);
    fireEvent.change(screen.getByLabelText('Reason'), { target: { value: '   ' } });
    expect(submit.disabled).toBe(true);

    fireEvent.change(screen.getByLabelText('Reason'), { target: { value: ' Money not received ' } });
    fireEvent.click(screen.getByText('Reject top-up'));
    await waitFor(() => expect(api.rejectWalletTopUp).toHaveBeenCalledWith('t1', 'Money not received'));
    expect(api.verifyWalletTopUp).not.toHaveBeenCalled();
    await waitFor(() => expect(toast.success).toHaveBeenCalledWith('Top-up rejected. Nothing was credited.'));
  });

  it('reverse is offered only for verified claims, warns about the balance, needs a reason and calls the reverse endpoint', async () => {
    api.walletTopUp.mockResolvedValue(claim({ status: 'verified', verified_at: '2026-11-10T11:00:00Z' }));
    api.reverseWalletTopUp.mockResolvedValue(claim({ status: 'reversed' }));
    await openReview();
    expect(screen.queryByText('Verify Payment')).toBeNull();
    fireEvent.click(screen.getByText('Reverse Verification'));
    expect(screen.getByText(/may reduce the restaurant/)).toBeTruthy();
    const submit = screen.getAllByText('Reverse verification').pop()!.closest('button') as HTMLButtonElement;
    expect(submit.disabled).toBe(true);
    fireEvent.change(screen.getByLabelText('Reason'), { target: { value: 'Bank returned it' } });
    fireEvent.click(submit);
    await waitFor(() => expect(api.reverseWalletTopUp).toHaveBeenCalledWith('t1', 'Bank returned it'));
    expect(api.verifyWalletTopUp).not.toHaveBeenCalled();
  });

  it('a failed reject shows the error and no success', async () => {
    api.rejectWalletTopUp.mockRejectedValue(new Error('Already processed.'));
    await openReview();
    fireEvent.click(screen.getByText('Reject'));
    fireEvent.change(screen.getByLabelText('Reason'), { target: { value: 'No funds' } });
    fireEvent.click(screen.getByText('Reject top-up'));
    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Already processed.'));
    expect(toast.success).not.toHaveBeenCalled();
  });
});

describe('the Finance page', () => {
  it('has a Wallets & Top-ups destination, and the old links still land there (weekly payment links land on the Overview)', async () => {
    wrap(<FinancePage />, newClient(), '/?section=wallets');
    expect(await screen.findByTestId('wallet-topups')).toBeTruthy();
    expect(screen.getAllByText('Wallets & Top-ups').length).toBeGreaterThan(0);
    cleanup();

    // Previous-layout link: ?section=wallet-topups.
    wrap(<FinancePage />, newClient(), '/?section=wallet-topups');
    expect(await screen.findByTestId('wallet-topups')).toBeTruthy();
    cleanup();

    // Weekly billing has been retired: its old destinations show the Overview, never the top-up queue.
    for (const old of ['/?section=payments', '/?section=legacy&view=payments']) {
      wrap(<FinancePage />, newClient(), old);
      expect(await screen.findByText('overview section')).toBeTruthy();
      expect(screen.queryByTestId('wallet-topups')).toBeNull();
      cleanup();
    }
  });
});

describe('notifications', () => {
  const notice = (id: string, name = 'Turkish Hub', amount = 'Rs. 1,250'): PendingWalletTopUpNotification => ({
    id, business_id: `b-${id}`, business_name: name, amount_minor: 125_000, amount_formatted: amount, currency: 'PKR', payment_method: 'jazzcash', reference: `R-${id}`, submitted_at: '2026-11-10T10:00:00Z',
  });
  const data = (topUps: PendingWalletTopUpNotification[], count = topUps.length, payments = 0): SuperAdminNotifications => ({
    pending_payments: { count: payments, items: [] }, pending_wallet_topups: { count, items: topUps },
  });
  const wrapper = (client: QueryClient) => ({ children }: { children: React.ReactNode }) => (
    <QueryClientProvider client={client}><MemoryRouter>{children}</MemoryRouter></QueryClientProvider>
  );

  it('announces a newly submitted claim once, not the ones already waiting, and routes Review to the section', async () => {
    const client = newClient();
    const spy = vi.spyOn(superAdminApi, 'getNotifications').mockResolvedValue(data([notice('old', 'Pizza Place')]));
    const { result } = renderHook(() => useAdminNotifications({ announce: true }), { wrapper: wrapper(client) });
    await waitFor(() => expect(result.current.pendingWalletTopUpCount).toBe(1));
    expect(toast.info).not.toHaveBeenCalled();

    spy.mockResolvedValue(data([notice('new'), notice('old', 'Pizza Place')]));
    await act(async () => { await client.invalidateQueries({ queryKey: ['admin-notifications'] }); });
    await waitFor(() => expect(toast.info).toHaveBeenCalledTimes(1));
    const [title, options] = (toast.info as any).mock.calls[0];
    expect(title).toBe('New wallet top-up to verify');
    expect(options.description).toBe('Turkish Hub submitted Rs. 1,250 (jazzcash)');
    expect(options.action.label).toBe('Review');

    await act(async () => { await client.invalidateQueries({ queryKey: ['admin-notifications'] }); });
    expect(toast.info).toHaveBeenCalledTimes(1);
  });

  it('tolerates an API that still sends weekly payment claims, or no wallet field at all, without counting them', async () => {
    const client = newClient();
    vi.spyOn(superAdminApi, 'getNotifications').mockResolvedValue({ pending_payments: { count: 2, items: [] } } as SuperAdminNotifications);
    const { result } = renderHook(() => useAdminNotifications(), { wrapper: wrapper(client) });
    await waitFor(() => expect(result.current.isLoading).toBe(false));
    expect(result.current).not.toHaveProperty('pendingPaymentCount');
    expect(result.current.pendingWalletTopUpCount).toBe(0);
  });

  it('shows the top-up count on the Finance badge and points it at the wallet section', async () => {
    vi.spyOn(superAdminApi, 'getNotifications').mockResolvedValue(data([notice('1')], 3));
    wrap(<AdminSidebar />);
    expect((await screen.findByLabelText('3 waiting')).textContent).toBe('3');
    expect(screen.getByRole('link', { name: /Finance/ }).getAttribute('href')).toBe('/admin/finance?section=wallets');
    cleanup();

    // Weekly payment claims some API may still send are not counted and do not change where the badge points.
    vi.spyOn(superAdminApi, 'getNotifications').mockResolvedValue(data([notice('1')], 3, 2));
    wrap(<AdminSidebar />);
    expect((await screen.findByLabelText('3 waiting')).textContent).toBe('3');
    expect(screen.getByRole('link', { name: /Finance/ }).getAttribute('href')).toBe('/admin/finance?section=wallets');
  });

  it('the dashboard shows a Wallet Top-ups to verify panel only when claims are pending', async () => {
    vi.spyOn(superadminHooks, 'useSuperAdminOverview').mockReturnValue({
      data: { kpis: {}, trial_alerts: [], businesses_by_type: {}, growth_trend: [], platform_activity: [], recent_businesses: [] }, isLoading: false,
    } as any);
    vi.spyOn(superadminHooks, 'useSuperAdminHealth').mockReturnValue({ data: null } as any);
    const spy = vi.spyOn(superAdminApi, 'getNotifications').mockResolvedValue(data([notice('1')], 4));

    const { unmount } = wrap(<DashboardPage />);
    const panel = await screen.findByTestId('pending-wallet-topups-panel');
    expect(panel.textContent).toContain('Wallet top-ups to verify');
    expect(panel.textContent).toContain('Turkish Hub sent Rs. 1,250');
    expect(panel.textContent).toContain('4 waiting');
    expect(panel.textContent).toContain('and 3 more waiting');
    unmount();

    spy.mockResolvedValue(data([], 0));
    wrap(<DashboardPage />);
    await waitFor(() => expect(spy).toHaveBeenCalledTimes(2));
    expect(screen.queryByTestId('pending-wallet-topups-panel')).toBeNull();
  });

  it('the dashboard lists pending plan change requests with a link that opens them, instead of saying nothing needs attention', async () => {
    vi.spyOn(superadminHooks, 'useSuperAdminOverview').mockReturnValue({
      data: { kpis: {}, trial_alerts: [], businesses_by_type: {}, growth_trend: [], platform_activity: [], recent_businesses: [] }, isLoading: false,
    } as any);
    vi.spyOn(superadminHooks, 'useSuperAdminHealth').mockReturnValue({ data: null } as any);
    vi.spyOn(superAdminApi, 'getNotifications').mockResolvedValue({
      pending_wallet_topups: { count: 0, items: [] },
      pending_upgrade_requests: { count: 2, items: [{ id: 'u1', business_id: 'b1', business_name: 'Lock Kitchen', feature: 'plan_change', created_at: '2026-12-12T10:00:00Z' }] },
      open_issues: { count: 0, items: [] },
    } as any);
    wrap(<DashboardPage />);
    const panel = await screen.findByTestId('admin-attention-upgrades');
    expect(screen.queryByTestId('admin-attention-empty')).toBeNull();
    expect(panel.textContent).toContain('Upgrade requests');
    expect(panel.textContent).toContain('Older plan change request');
    expect(panel.textContent).not.toMatch(/Approving schedules/);
    expect(panel.textContent).toContain('2 waiting');
    expect(panel.textContent).toContain('Lock Kitchen');
    expect(panel.textContent).toContain('and 1 more waiting');
    fireEvent.click(screen.getByTestId('admin-attention-upgrades-review'));
  });

  it('the dashboard lists monthly subscription payments waiting for verification once, and links to them', async () => {
    vi.spyOn(superadminHooks, 'useSuperAdminOverview').mockReturnValue({
      data: { kpis: {}, trial_alerts: [], businesses_by_type: {}, growth_trend: [], platform_activity: [], recent_businesses: [] }, isLoading: false,
    } as any);
    vi.spyOn(superadminHooks, 'useSuperAdminHealth').mockReturnValue({ data: null } as any);
    vi.spyOn(superAdminApi, 'getNotifications').mockResolvedValue({
      pending_wallet_topups: { count: 0, items: [] },
      pending_subscription_payments: { count: 3, items: [{ id: 'sp1', business_id: 'b1', business_name: 'Karachi Kebab House', amount_formatted: 'Rs. 4,500', submitted_at: '2026-12-12T10:00:00Z' }] },
      pending_upgrade_requests: { count: 0, items: [] },
    } as any);
    wrap(<DashboardPage />);
    const panel = await screen.findByTestId('admin-attention-subscription-payments');
    expect(screen.queryByTestId('admin-attention-empty')).toBeNull();
    expect(screen.queryByTestId('admin-attention-upgrades')).toBeNull();
    expect(panel.textContent).toContain('3 waiting');
    expect(panel.textContent).toContain('Karachi Kebab House');
    expect(panel.textContent).toContain('and 2 more waiting');
    expect(screen.getAllByTestId('admin-attention-subscription-payments')).toHaveLength(1);
  });

  it('refetches Pending top-ups fresh on remount even when QueryClient has a 5-minute global staleTime', async () => {
    const client = new QueryClient({
      defaultOptions: { queries: { retry: false, staleTime: 5 * 60 * 1000, refetchOnWindowFocus: false } },
    });
    api.walletTopUps.mockResolvedValueOnce(page([])).mockResolvedValueOnce(page([claim({ business_name: 'Urban Bites Hyderabad', amount_minor: 660_000 })]));

    const first = wrap(<FinanceWalletTopUps />, client);
    expect(await screen.findByText('No wallet top-ups need checking.')).toBeTruthy();
    first.unmount();

    wrap(<FinanceWalletTopUps />, client);
    expect(await screen.findByText('Urban Bites Hyderabad')).toBeTruthy();
    expect(api.walletTopUps).toHaveBeenCalledTimes(2);
  });
});
