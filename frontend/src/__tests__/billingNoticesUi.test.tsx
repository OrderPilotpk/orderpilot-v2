// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { useWorkspaceStore } from '../store/workspace.store';
import { paygNotificationsApi, type PaygNotice } from '../features/settings/api/paygNotificationsApi';
import { walletBillingApi } from '../features/settings/api/walletBillingApi';
import { billingSummaryApi } from '../features/settings/api/billingSummaryApi';
import { BillingNotices } from '../features/settings/components/BillingNotices';
import { WalletBillingSettings } from '../features/settings/components/WalletBillingSettings';
import { BillingNoticeBanner } from '../features/dashboard/BillingNoticeBanner';
import { TopWalletBannerContext } from '../components/layout/appShellContext';

vi.mock('../features/settings/api/paygNotificationsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/paygNotificationsApi')>();
  return { ...actual, paygNotificationsApi: { list: vi.fn() } };
});
vi.mock('../features/settings/api/walletBillingApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/walletBillingApi')>();
  return { ...actual, walletBillingApi: { getOverview: vi.fn(), getTopUps: vi.fn(), getReceivingAccounts: vi.fn(), submitTopUp: vi.fn(), getTransactions: vi.fn(), getTopUpProof: vi.fn() } };
});
vi.mock('../features/settings/api/billingSummaryApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/billingSummaryApi')>();
  return { ...actual, billingSummaryApi: { get: vi.fn() } };
});

const api = vi.mocked(paygNotificationsApi);
const wallet = vi.mocked(walletBillingApi);
const summaryApi = vi.mocked(billingSummaryApi);

/**
 * T35: the Billing Hub shows the trial notices Laravel returns (read-only, owner and manager). It never derives a notice, a date or
 * a wallet state: an empty server answer (notifications off or observing) is simply an empty section.
 */
const notice = (over: Partial<PaygNotice> = {}): PaygNotice => ({
  id: 'n1', kind: 'payg_trial_d2', occurred_at: '2026-12-13T09:00:00+00:00', title: 'Your OrderPilot free trial ends on 15 Dec 2026, 2:00 pm PKT',
  message: 'The free trial of Hub ends on 15 Dec 2026, 2:00 pm PKT.\n\nWhen this notice was prepared, your wallet did not pass the minimum funds check for new paid WhatsApp AI orders after the trial.',
  timezone: 'Asia/Karachi', trial_ends_at: '2026-12-15T09:00:00+00:00', wallet_state: 'unfunded', applies: true, ...over,
});

function open(role: string, id = 'biz-1') {
  const store = useWorkspaceStore.getState();
  store.clearAuth();
  store.setBusinesses([{ id, role }]);
  store.setWorkspace({ id, name: 'Hub', timezone: 'Asia/Karachi' } as any);
  store.setUser({ role: role as any });
}

function wrap(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><MemoryRouter initialEntries={['/billing']}>{ui}</MemoryRouter></QueryClientProvider>);
}

beforeEach(() => { localStorage.clear(); vi.clearAllMocks(); });
afterEach(() => cleanup());

describe('Billing Hub trial notices (T35)', () => {
  it('shows the server-rendered notices with dates in the restaurant time zone, for an owner and for a manager', async () => {
    for (const role of ['owner', 'manager']) {
      cleanup();
      open(role);
      api.list.mockResolvedValue([notice(), notice({ id: 'n0', kind: 'payg_trial_d4', applies: false, wallet_state: 'funded', occurred_at: '2026-12-11T09:00:00+00:00', title: 'Your OrderPilot free trial ends on 15 Dec 2026, 2:00 pm PKT' })]);
      wrap(<BillingNotices />);

      const items = await screen.findAllByTestId('billing-notice');
      expect(items).toHaveLength(2);
      expect(screen.getByRole('heading', { name: 'Billing notices' })).toBeTruthy();
      expect(screen.queryByText('Trial notices')).toBeNull();
      expect(within(items[0]).getByText(/ends on 15 Dec 2026, 2:00 pm PKT/, { selector: 'p.font-medium' })).toBeTruthy();
      expect(within(items[0]).getByText('Minimum funds check not met')).toBeTruthy();
      expect(within(items[0]).getByText(/Notice date: 13 Dec 2026, 2:00 pm/)).toBeTruthy();   // 09:00 UTC shown in Asia/Karachi
      expect(within(items[1]).getByText('Earlier notice')).toBeTruthy();
      expect(within(items[1]).getByText('Minimum funds check passed')).toBeTruthy();
      expect(screen.queryByRole('button', { name: /dismiss|unsubscribe|opt out|settings/i })).toBeNull();   // read-only, no preferences
    }
  });

  it('never calls the API or renders for any other role', async () => {
    for (const role of ['operator', 'staff', 'kitchen', '']) {
      cleanup();
      open(role || 'operator');
      useWorkspaceStore.getState().setUser({ role: role as any });
      wrap(<BillingNotices />);
      expect(screen.queryByTestId('billing-notices')).toBeNull();
    }
    expect(api.list).not.toHaveBeenCalled();
  });

  it('is hidden when the server returns nothing (notifications off or observing)', async () => {
    open('owner');
    api.list.mockResolvedValue([]);
    wrap(<BillingNotices />);

    // An empty list is hidden entirely (no empty "notices" card on the page).
    await waitFor(() => expect(api.list).toHaveBeenCalled());
    await waitFor(() => expect(screen.queryByTestId('billing-notices')).toBeNull());
    expect(screen.queryByTestId('billing-notices-empty')).toBeNull();
    expect(screen.queryByTestId('billing-notice')).toBeNull();
  });

  it('shows no placeholder while loading, then an error with a retry', async () => {
    open('owner');
    let reject!: (e: Error) => void;
    api.list.mockReturnValueOnce(new Promise((_, r) => { reject = r; }));
    wrap(<BillingNotices />);
    expect(screen.queryByTestId('billing-notices')).toBeNull();      // no placeholder card pushing the dashboard down while loading

    reject(new Error('boom'));
    expect(await screen.findByRole('alert')).toBeTruthy();
    api.list.mockResolvedValue([notice()]);
    screen.getByRole('button', { name: 'Try again' }).click();
    expect(await screen.findByTestId('billing-notice')).toBeTruthy();
  });

  it('lists wallet notices (provisional T34 wording) with their own labels and no wallet badge', async () => {
    open('manager');
    api.list.mockResolvedValue([
      notice({ id: 'w1', kind: 'payg_wallet_spent_90', wallet_state: 'unknown', title: 'At least 90% of your latest wallet top-up has been used', message: 'Funds affect new paid WhatsApp AI orders only.', trial_ends_at: null }),
      notice({ id: 'w2', kind: 'payg_wallet_insufficient', wallet_state: 'unknown', title: 'Your wallet is below the minimum funds check for new paid WhatsApp AI orders', message: 'Add funds from Billing.', trial_ends_at: null }),
    ]);
    wrap(<BillingNotices />);

    const items = await screen.findAllByTestId('billing-notice');
    expect(items.map((i) => i.getAttribute('data-kind'))).toEqual(['payg_wallet_spent_90', 'payg_wallet_insufficient']);
    expect(within(items[0]).getByText('Wallet funds used')).toBeTruthy();
    expect(within(items[1]).getByText('Wallet below minimum')).toBeTruthy();
    expect(screen.queryByText('Minimum funds check passed')).toBeNull();
    expect(screen.queryByText('Minimum funds check not met')).toBeNull();
  });

  it('lists access notices (provisional wording) with their own labels and no wallet badge', async () => {
    open('owner');
    api.list.mockResolvedValue([
      notice({ id: 'a1', kind: 'payg_access_paused', wallet_state: 'unknown', title: 'Your wallet is still below the minimum funds check', message: 'OrderPilot is only monitoring this at the moment; no ordering restriction is applied.', trial_ends_at: null }),
      notice({ id: 'a0', kind: 'payg_access_grace', wallet_state: 'unknown', applies: false, title: 'Your wallet is below the minimum funds check', message: 'A grace period is active.', trial_ends_at: null }),
    ]);
    wrap(<BillingNotices />);

    const items = await screen.findAllByTestId('billing-notice');
    expect(items.map((i) => i.getAttribute('data-kind'))).toEqual(['payg_access_paused', 'payg_access_grace']);
    expect(within(items[0]).getByText('Access: paused')).toBeTruthy();
    expect(within(items[1]).getByText('Access: grace period')).toBeTruthy();
    expect(within(items[1]).getByText('Earlier notice')).toBeTruthy();
    expect(screen.queryByText('Minimum funds check passed')).toBeNull();
  });

  it('is shown on the Wallet & Billing page even when the status snapshot cannot be loaded', async () => {
    open('owner');
    wallet.getOverview.mockResolvedValue({ wallet: { currency: 'PKR', balance_minor: 0, reserved_minor: 0, available_minor: 0 }, minimum_topup_minor: 50_000, payment_methods: ['jazzcash'], pending_topups: 0 } as any);
    wallet.getTopUps.mockResolvedValue({ data: [], meta: {} } as any);
    wallet.getReceivingAccounts.mockResolvedValue([]);
    summaryApi.get.mockRejectedValue(new Error('no summary'));
    api.list.mockResolvedValue([notice({ kind: 'payg_trial_ended', title: 'Your OrderPilot free trial ended on 15 Dec 2026, 2:00 pm PKT' })]);

    wrap(<WalletBillingSettings />);

    await waitFor(() => expect(screen.getByTestId('billing-notices')).toBeTruthy());
    expect(await screen.findByText('Trial ended')).toBeTruthy();
    expect(api.list).toHaveBeenCalledTimes(1);
  });

  it('Wallet & Billing keeps every notice that still applies open; only stale ones wait behind one link', async () => {
    open('owner');
    api.list.mockResolvedValue([
      notice({ id: 'n3', kind: 'payg_trial_ended', title: 'Your OrderPilot free trial ended' }),
      notice({ id: 'n2', kind: 'payg_trial_d2', applies: false, title: 'Trial ends in 2 days' }),
      notice({ id: 'n1', kind: 'payg_trial_d4', applies: false, title: 'Trial ends in 4 days' }),
    ]);
    wrap(<BillingNotices />);

    await screen.findAllByTestId('billing-notice');
    const earlier = screen.getByTestId('billing-notices-earlier') as HTMLDetailsElement;
    expect(earlier.open).toBe(false);
    expect(within(earlier).getByText('Earlier notices (2)')).toBeTruthy();
    expect(within(earlier).getAllByTestId('billing-notice')).toHaveLength(2);
    // the notice that still applies sits outside the collapsed block
    expect(screen.getAllByTestId('billing-notice').filter((el) => !earlier.contains(el)).map((el) => el.getAttribute('data-kind'))).toEqual(['payg_trial_ended']);
  });

  it('the Overview shows one line for the current notice with a link to billing, nothing for earlier ones or other roles', async () => {
    open('owner');
    api.list.mockResolvedValue([
      notice({ id: 'n3', kind: 'payg_trial_ended', title: 'Your OrderPilot free trial ended' }),
      notice({ id: 'n2', kind: 'payg_trial_d2', applies: false, title: 'Trial ends in 2 days' }),
    ]);
    wrap(<BillingNoticeBanner />);
    const banner = await screen.findByTestId('home-billing-notice');
    expect(within(banner).getByText('Your OrderPilot free trial ended')).toBeTruthy();
    expect(within(banner).getByRole('link', { name: 'View billing' }).getAttribute('href')).toBe('/billing');
    expect(screen.queryByText('Trial ends in 2 days')).toBeNull();

    cleanup();
    open('owner');
    api.list.mockResolvedValue([notice({ applies: false })]);
    wrap(<BillingNoticeBanner />);
    await waitFor(() => expect(api.list).toHaveBeenCalledTimes(2));
    expect(screen.queryByTestId('home-billing-notice')).toBeNull();

    cleanup();
    open('operator');
    api.list.mockClear();
    wrap(<BillingNoticeBanner />);
    expect(screen.queryByTestId('home-billing-notice')).toBeNull();
    expect(api.list).not.toHaveBeenCalled();
  });

  it('an unfixed problem is never hidden: two notices that both still apply are both open, and the Overview says how many', async () => {
    open('owner');
    api.list.mockResolvedValue([
      notice({ id: 'w2', kind: 'payg_wallet_insufficient', wallet_state: 'unknown', title: 'Your wallet is below the minimum' }),
      notice({ id: 'a1', kind: 'payg_access_paused', wallet_state: 'unknown', title: 'Access paused' }),
    ]);
    wrap(<><BillingNotices /><BillingNoticeBanner /></>);
    await screen.findAllByTestId('billing-notice');
    expect(screen.queryByTestId('billing-notices-earlier')).toBeNull();
    expect(screen.getAllByTestId('billing-notice')).toHaveLength(2);
    expect(within(screen.getByTestId('home-billing-notice')).getByText('+1 more')).toBeTruthy();
  });
  it('the Overview does not repeat a wallet top-up notice while the top-of-page wallet banner shows it, but still shows other notices', async () => {
    open('owner');
    api.list.mockResolvedValue([
      notice({ id: 'w3', kind: 'payg_wallet_insufficient', title: 'Your wallet is below the minimum' }),
      notice({ id: 'm1', kind: 'payg_meta_allowance_80', title: 'Your free WhatsApp messages are running out' }),
    ]);
    wrap(<TopWalletBannerContext.Provider value={true}><BillingNoticeBanner /></TopWalletBannerContext.Provider>);
    const banner = await screen.findByTestId('home-billing-notice');
    expect(within(banner).getByText('Your free WhatsApp messages are running out')).toBeTruthy();
    expect(screen.queryByText('Your wallet is below the minimum')).toBeNull();
    expect(within(banner).queryByText('+1 more')).toBeNull();

    cleanup();
    open('owner');
    api.list.mockResolvedValue([notice({ id: 'w4', kind: 'payg_access_paused', title: 'Access paused' })]);
    wrap(<TopWalletBannerContext.Provider value={true}><BillingNoticeBanner /></TopWalletBannerContext.Provider>);
    await waitFor(() => expect(api.list).toHaveBeenCalled());
    expect(screen.queryByTestId('home-billing-notice')).toBeNull();
  });
});
