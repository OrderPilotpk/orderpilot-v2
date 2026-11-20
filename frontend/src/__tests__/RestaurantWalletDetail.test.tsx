// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { RestaurantFinanceProfile } from '../features/superadmin/finance/profile/RestaurantFinanceProfile';
import { RestaurantWalletTab } from '../features/superadmin/finance/RestaurantWalletTab';
import { getFinancePeriodRange } from '../features/superadmin/finance/financePeriod';
import { commercialBillingAdminApi } from '../features/superadmin/api/commercialBillingAdminApi';

// The pay-as-you-go read-model sections are covered by phase9SuperAdminPayg.
vi.mock('../features/superadmin/finance/payg/PrepaidRestaurantPanel', () => {
  const stub = (id: string) => () => <div data-testid={`stub-${id}`} />;
  return {
    WalletPositionSection: stub('position'), CommissionTermsCard: stub('terms'), AccessSection: stub('access'), FeaturesSection: stub('features'),
    WhatsAppSection: stub('whatsapp'), ContributionSection: stub('contribution'), HistorySection: stub('history'),
  };
});
vi.mock('../features/superadmin/api/commercialBillingAdminApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/superadmin/api/commercialBillingAdminApi')>();
  return {
    ...actual,
    commercialBillingAdminApi: {
      business: vi.fn(),
      accountLimit: vi.fn(),
      restaurantWallet: vi.fn(),
      restaurantWalletTransactions: vi.fn(),
      restaurantWalletSummary: vi.fn(),
      walletTopUps: vi.fn(),
      statements: vi.fn(),
      payments: vi.fn(),
      orders: vi.fn(),
    },
  };
});

const api = vi.mocked(commercialBillingAdminApi);
const meta = (total: number, last = 1) => ({ current_page: 1, last_page: last, per_page: 20, total });
const text = () => document.body.textContent ?? '';
const byId = (id: string) => document.querySelector(`[data-testid="${id}"]`)?.textContent ?? '';

const topUp = (id: string, status: string, amount: number, reference: string) => ({
  id, business_id: 'biz-1', business_name: 'Karachi Biryani', amount_minor: amount, currency: 'PKR', payment_method: 'bank_transfer',
  reference, status, notes: null, has_proof: true, proof_mime_type: 'image/png', submitted_at: '2026-10-01T10:00:00Z',
  verified_at: null, rejected_at: null, rejection_reason: null, reversed_at: null, reversal_reason: null,
});

const tx = (id: string, type: string, extra: Record<string, unknown> = {}) => ({
  id, type, amount_minor: 0, balance_delta_minor: 0, reserved_delta_minor: 0, balance_after_minor: 0, currency: 'PKR',
  source_type: null, source_id: null, order_number: null, reference: null, reverses_transaction_id: null, reason: null,
  created_at: '2026-10-02T10:00:00Z', ...extra,
});

const rs = (minor: number) => ({ minor, formatted: `${minor < 0 ? '-' : ''}Rs. ${(Math.abs(minor) / 100).toFixed(2)}`, currency: 'PKR' });
const periodSummary = (topUps: number, commissions: number, businessId = 'biz-1') => ({
  business_id: businessId,
  period: { start: '2026-10-01T00:00:00+00:00', end: '2026-11-01T00:00:00+00:00', semantics: '[start,end)' },
  currency: 'PKR',
  net_topups_received: rs(topUps),
  net_commissions_collected: rs(commissions),
});

const prepaid = {
  billing_mode: 'prepaid_payg' as const,
  is_prepaid: true,
  wallet: { currency: 'PKR', balance_minor: 970000, reserved_minor: 40000, available_minor: 930000 },
};
const legacy = {
  billing_mode: 'legacy_weekly' as const,
  is_prepaid: false,
  wallet: { currency: 'PKR', balance_minor: 0, reserved_minor: 0, available_minor: 0 },
};

describe('Restaurant financial profile: wallet visibility', () => {
  let container: HTMLDivElement;
  let root: Root;

  beforeEach(() => {
    vi.clearAllMocks();
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);

    api.business.mockResolvedValue({
      business: { id: 'biz-1', name: 'Karachi Biryani', slug: 'karachi-biryani', currency: 'PKR' },
      billing_status: 'active',
      overview: { period: { start: '2026-10-01T00:00:00Z', end: '2026-11-01T00:00:00Z', label: 'October 2026' }, orders_handled: 0 },
      current_pricing_version: null,
      pricing_versions: [],
    } as never);
    api.accountLimit.mockResolvedValue({
      configured: false,
      account_limit: null,
      state: 'not_configured',
      restriction: { state: 'unrestricted', is_restricted: false, new_billable_orders_allowed: true, restricted_at: null, reason: null, restricted_by_id: null },
      exposure: { amount_minor: 0, currency: 'PKR' },
      breakdown: { finalized_outstanding_minor: 0, unbilled_fee_minor: 0, unbilled_adjustments_minor: 0, unbilled_accrued_minor: 0 },
      remaining_headroom_minor: null,
      over_limit_minor: null,
      other_currency_exposure: [],
    } as never);
    api.statements.mockResolvedValue({ data: [], meta: meta(0) } as never);
    api.payments.mockResolvedValue({ data: [], meta: meta(0) } as never);
    api.orders.mockResolvedValue({ data: [], meta: meta(0) } as never);
    api.walletTopUps.mockResolvedValue({ data: [], meta: meta(0) });
    api.restaurantWalletTransactions.mockResolvedValue({ data: [], meta: meta(0) });
    api.restaurantWalletSummary.mockResolvedValue(periodSummary(0, 0));
  });

  afterEach(() => {
    act(() => root.unmount());
    container.remove();
  });

  const mount = async (element: React.ReactElement, url = '/admin/finance/restaurants/biz-1') => {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
    await act(async () => {
      root.render(
        <QueryClientProvider client={queryClient}>
          <MemoryRouter initialEntries={[url]}>
            <Routes><Route path="*" element={element} /></Routes>
          </MemoryRouter>
        </QueryClientProvider>,
      );
    });
    for (let i = 0; i < 6; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 20));
      });
    }
  };
  const renderProfile = () => mount(<RestaurantFinanceProfile businessId="biz-1" />);
  /** The wallet activity list as the profile's Activity section shows it (and with its own position cards). */
  const renderWallet = (period?: ReturnType<typeof getFinancePeriodRange>) => mount(<RestaurantWalletTab businessId="biz-1" period={period} />);
  const clickByText = async (label: string) => {
    const el = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes(label));
    expect(el, label).toBeDefined();
    await act(async () => { (el as HTMLButtonElement).click(); });
    for (let i = 0; i < 4; i++) await act(async () => { await new Promise((r) => setTimeout(r, 20)); });
  };

  it('shows Pay-as-you-go with the page sections of the profile, not tabs', async () => {
    api.restaurantWallet.mockResolvedValue(prepaid);
    await renderProfile();

    expect(byId('billing-mode-badge')).toBe('Pay-as-you-go');
    expect(document.querySelector('[data-testid="stub-position"]')).not.toBeNull(); // the ledger-explained wallet
    expect(document.querySelector('[data-testid="stub-terms"]')).not.toBeNull(); // the commission terms
    for (const id of ['position', 'pricing', 'activity', 'whatsapp', 'controls', 'history']) expect(document.getElementById(id), id).not.toBeNull();
    expect(document.querySelector('[role="tablist"]')).toBeNull();
    expect(document.querySelector('[data-testid="profile-anchors"]')?.textContent).toContain('Financial position');
  });

  it('shows Legacy weekly billing with what is owed and no wallet screens of zeros', async () => {
    api.restaurantWallet.mockResolvedValue(legacy);
    await renderProfile();

    expect(byId('billing-mode-badge')).toBe('Legacy weekly billing');
    expect(document.querySelector('[data-testid="stub-position"]')).toBeNull();
    expect(document.querySelector('[data-testid="detail-amount-due"]')).not.toBeNull();
    expect(document.querySelector('[data-testid="wallet-position"]')).toBeNull();
    expect(document.querySelector('[data-testid="restaurant-wallet-tab"]')).toBeNull(); // wallet history stays collapsed until asked for
    expect(api.restaurantWalletTransactions).not.toHaveBeenCalled();
  });

  it('keeps historical weekly bills and payments reachable, on request, for a converted pay-as-you-go restaurant', async () => {
    api.restaurantWallet.mockResolvedValue(prepaid);
    api.statements.mockResolvedValue({
      data: [{
        id: 'st-1', statement_number: 'ST-OLD-1', period: { start: '2026-08-01T00:00:00Z', end: '2026-08-08T00:00:00Z' },
        statement_status: 'finalized', collection_status: 'paid', billable_orders: 3,
        eligible_order_value: { minor: 1000, formatted: 'Rs. 10.00', currency: 'PKR' }, gross_fee: { minor: 100, formatted: 'Rs. 1.00', currency: 'PKR' },
        final_payable: { minor: 100, formatted: 'Rs. 1.00', currency: 'PKR' }, settled: { minor: 100, formatted: 'Rs. 1.00', currency: 'PKR' },
        outstanding: { minor: 0, formatted: 'Rs. 0.00', currency: 'PKR' }, due_at: '2026-08-15T00:00:00Z', currency: 'PKR',
      }],
      meta: meta(1),
    } as never);
    await renderProfile();
    expect(text()).not.toContain('ST-OLD-1'); // not forced on a pay-as-you-go restaurant
    await clickByText('Earlier weekly bills and payments');
    expect(text()).toContain('ST-OLD-1');
    expect(text()).toContain('No payment claims submitted for this restaurant yet.');
  });

  it('Wallet tab lists top-ups in every status and wallet transactions with references', async () => {
    api.restaurantWallet.mockResolvedValue(prepaid);
    api.walletTopUps.mockResolvedValue({
      data: [
        topUp('t1', 'pending_verification', 50000, 'PEND-1'),
        topUp('t2', 'verified', 100000, 'VERIF-2'),
        topUp('t3', 'rejected', 70000, 'REJ-3'),
        topUp('t4', 'reversed', 80000, 'REV-4'),
      ] as never,
      meta: meta(4),
    });
    api.restaurantWalletTransactions.mockResolvedValue({
      data: [
        tx('x1', 'reversal', { amount_minor: 80000, balance_delta_minor: -80000, balance_after_minor: 20000, reason: 'bank recall', reverses_transaction_id: 'x0' }),
        tx('x2', 'debit', { amount_minor: 3000, balance_delta_minor: -3000, balance_after_minor: 100000, source_type: 'restaurant_order', order_number: 'ORD-1001' }),
        tx('x3', 'reservation', { amount_minor: 5000, reserved_delta_minor: 5000, balance_after_minor: 103000, source_type: 'restaurant_order', order_number: 'ORD-1001' }),
        tx('x4', 'release', { amount_minor: 2000, reserved_delta_minor: -2000, balance_after_minor: 103000, source_type: 'restaurant_order', order_number: 'ORD-1002' }),
        tx('x5', 'credit', { amount_minor: 100000, balance_delta_minor: 100000, balance_after_minor: 103000, source_type: 'wallet_topup', reference: 'VERIF-2' }),
      ] as never,
      meta: meta(5),
    });
    await renderWallet();

    expect(api.walletTopUps).toHaveBeenCalledWith(expect.objectContaining({ business_id: 'biz-1' }));
    const topUps = byId('wallet-topups-table');
    for (const word of ['Pending review', 'Verified', 'Rejected', 'Reversed', 'PEND-1', 'REV-4']) expect(topUps).toContain(word);

    const ledger = byId('wallet-transactions-table');
    for (const word of ['Reversal', 'Order fee', 'Reservation', 'Release', 'Top-up credit', 'Order ORD-1001', 'Order ORD-1002', 'VERIF-2']) {
      expect(ledger).toContain(word);
    }
    expect(ledger).toContain('PKR -800'); // reversal reduces the balance
    expect(ledger).toContain('PKR -30'); // order debit
    expect(ledger).toContain('(held funds)'); // reservations/releases are not balance movements
    // Read-only: no buttons inside the wallet tab, so no verify/reject/reverse/proof controls.
    expect(document.querySelectorAll('[data-testid="restaurant-wallet-tab"] button').length).toBe(0);
  });

  it('Wallet tab shows empty states for a restaurant with no wallet activity', async () => {
    api.restaurantWallet.mockResolvedValue({ ...prepaid, wallet: { currency: 'PKR', balance_minor: 0, reserved_minor: 0, available_minor: 0 } });
    await renderWallet();

    expect(text()).toContain('No top-ups yet for this restaurant.');
    expect(text()).toContain('No wallet transactions yet.');
    expect(byId('wallet-balance')).toContain('PKR 0');
  });

  it('Wallet tab shows the legacy note and surfaces history load errors independently', async () => {
    api.restaurantWallet.mockResolvedValue(legacy);
    api.walletTopUps.mockRejectedValue(new Error('boom'));
    api.restaurantWalletTransactions.mockRejectedValue(new Error('boom'));
    await renderWallet();

    expect(byId('wallet-legacy-note')).toContain('billed weekly');
    expect(text()).toContain('Failed to load top-ups');
    expect(text()).toContain('Failed to load wallet transactions');
    expect(byId('wallet-balance')).toContain('PKR 0');
  });

  it('Wallet tab shows period totals for the Restaurant Billing period from the URL, beside the live position', async () => {
    api.restaurantWallet.mockResolvedValue(prepaid);
    api.restaurantWalletSummary.mockResolvedValue(periodSummary(120000, 4500));
    await renderWallet(getFinancePeriodRange('custom', '2026-10-01', '2026-10-31'));

    // The custom range is inclusive of its end day, so the API gets the exclusive UTC end of 1 Nov.
    expect(api.restaurantWalletSummary).toHaveBeenCalledWith('biz-1', {
      period_start: '2026-10-01T00:00:00.000Z',
      period_end: '2026-11-01T00:00:00.000Z',
    });
    expect(byId('wallet-period-label')).toContain('2026-10-01 to 2026-10-31');
    expect(byId('wallet-period-topups')).toContain('Rs. 1200.00');
    expect(byId('wallet-period-commissions')).toContain('Rs. 45.00');
    const totals = byId('wallet-period-totals');
    expect(totals).toContain('not OrderPilot revenue');
    expect(totals).toContain('Already part of accrued fees');
    // The live position, top-up history and ledger are all still there.
    expect(byId('wallet-balance')).toContain('PKR 9,700');
    expect(document.querySelector('[data-testid="wallet-topups-table"]')).not.toBeNull();
    expect(document.querySelector('[data-testid="wallet-transactions-table"]')).not.toBeNull();
  });

  it('Wallet tab period totals default to the current UTC month and show an empty note when nothing was posted', async () => {
    api.restaurantWallet.mockResolvedValue(prepaid);
    await renderWallet();

    const now = new Date();
    const start = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), 1)).toISOString();
    const end = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + 1, 1)).toISOString();
    expect(api.restaurantWalletSummary).toHaveBeenCalledWith('biz-1', { period_start: start, period_end: end });
    expect(byId('wallet-period-label')).toContain('Current Month');
    expect(byId('wallet-period-empty')).toContain('No wallet top-ups or commissions were posted in this period.');
  });

  it('Wallet tab shows negative period totals as they are (a later reversal), never clamped', async () => {
    api.restaurantWallet.mockResolvedValue(prepaid);
    api.restaurantWalletSummary.mockResolvedValue(periodSummary(-100000, -3000));
    await renderWallet();
    expect(byId('wallet-period-topups')).toContain('-Rs. 1000.00');
    expect(byId('wallet-period-commissions')).toContain('-Rs. 30.00');
    expect(document.querySelector('[data-testid="wallet-period-empty"]')).toBeNull();
  });

  it('Wallet tab shows a period totals error with retry, independently of the live position', async () => {
    api.restaurantWallet.mockResolvedValue(prepaid);
    api.restaurantWalletSummary.mockRejectedValueOnce(new Error('boom')).mockResolvedValue(periodSummary(5000, 0));
    await renderWallet();

    expect(text()).toContain('Failed to load period totals');
    expect(byId('wallet-balance')).toContain('PKR 9,700');
    const retry = [...document.querySelectorAll('[data-testid="wallet-period-totals"] button')].find((b) => b.textContent?.includes('Retry'))!;
    await act(async () => { (retry as HTMLButtonElement).click(); });
    for (let i = 0; i < 4; i++) await act(async () => { await new Promise((r) => setTimeout(r, 20)); });
    expect(byId('wallet-period-topups')).toContain('Rs. 50.00');
  });

  it('Wallet tab shows an error when the wallet summary cannot be loaded', async () => {
    api.restaurantWallet.mockRejectedValue(new Error('boom'));
    await renderWallet();
    expect(text()).toContain('Failed to load wallet');
  });
});
