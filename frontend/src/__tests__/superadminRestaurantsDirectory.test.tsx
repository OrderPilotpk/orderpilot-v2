// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

const payg = vi.hoisted(() => ({
  overview: vi.fn(), restaurants: vi.fn(), detail: vi.fn(), whatsappUsage: vi.fn(), audit: vi.fn(), accessLifecycle: vi.fn(), entitlements: vi.fn(), contribution: vi.fn(),
}));
const commercial = vi.hoisted(() => ({
  businesses: vi.fn(), business: vi.fn(), restaurantWallet: vi.fn(), accountLimit: vi.fn(), statements: vi.fn(), payments: vi.fn(), orders: vi.fn(),
  restaurantWalletTransactions: vi.fn(), walletTopUps: vi.fn(), restaurantWalletSummary: vi.fn(),
}));
vi.mock('sonner', () => ({ toast: { info: vi.fn(), success: vi.fn(), error: vi.fn() } }));
vi.mock('../features/superadmin/api/prepaidAdminApi', async (importOriginal) => ({ ...(await importOriginal<object>()), prepaidAdminApi: payg }));
vi.mock('../features/superadmin/api/commercialBillingAdminApi', async (importOriginal) => ({ ...(await importOriginal<object>()), commercialBillingAdminApi: commercial }));

import { FinanceRestaurantsDirectory } from '../features/superadmin/finance/FinanceRestaurantsDirectory';
import { RestaurantFinanceProfilePage } from '../features/superadmin/pages/RestaurantFinanceProfilePage';

const text = (el: HTMLElement) => (el.textContent ?? '').replace(/\s+/g, ' ');
const rs = (minor: number) => ({ minor, formatted: `Rs. ${(minor / 100).toFixed(2)}`, currency: 'PKR' });
const meta = (total: number, last = 1, current = 1) => ({ current_page: current, last_page: last, per_page: 15, total });

const paygRow = (over: Record<string, unknown> = {}) => ({
  id: 'hub', name: 'Turkish Hub', slug: 'turkish-hub', timezone: 'Asia/Karachi', approval_status: 'approved', is_active: true,
  trial: { state: 'active', ends_at: '2026-12-02T18:39:00Z' }, wallet: { balance_minor: 205_000, reserved_minor: 0, available_minor: 205_000 },
  pending_topups: { count: 0, total_minor: 0 }, commission: { current_basis_points: 0, after_trial_basis_points: 500 },
  access: null, incident: null, anomalies: [], ...over,
});
const legacyRow = (over: Record<string, unknown> = {}) => ({
  id: 'arab', name: 'Arab Cuisine', slug: 'arab-cuisine', billing_status: 'active', current_rate: { version: 1, basis_points: 1000, percent: '10.00%' },
  billable_orders: 0, eligible_order_value: rs(0), estimated_open_charges: rs(0), finalized_payable: rs(0), collected: rs(0), outstanding: rs(0),
  receivables: { amount_due: rs(50_000), overdue: rs(20_000), outstanding_statement_count: 1, overdue_statement_count: 1 }, ...over,
});

let location: ReturnType<typeof useLocation>;
function Probe() { location = useLocation(); return null; }
function mount(entry: string) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[entry]}>
        <Probe />
        <Routes>
          <Route path="/admin/finance" element={<FinanceRestaurantsDirectory />} />
          <Route path="/admin/finance/restaurants/:businessId" element={<RestaurantFinanceProfilePage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  payg.overview.mockResolvedValue({ cohorts: { payg_total: 1, legacy_weekly: 74 } });
  payg.restaurants.mockResolvedValue({ data: [paygRow()], meta: meta(1) });
  commercial.businesses.mockResolvedValue({ data: [legacyRow()], meta: meta(1) });
});
afterEach(cleanup);

describe('Restaurants directory', () => {
  it('opens on pay-as-you-go with one choice of billing model, never a merged or summed list', async () => {
    mount('/admin/finance?section=restaurants');
    const row = await screen.findByTestId('payg-row');
    expect(row.textContent).toContain('Turkish Hub');
    expect(row.textContent).toContain('Pay-as-you-go');
    expect(row.textContent).toContain('0% now, 5% after trial');
    expect(row.textContent).toMatch(/2,?050\.00/); // balance of this wallet only
    expect(commercial.businesses).not.toHaveBeenCalled();
    // The model choice shows each model's own count, read from the server.
    expect(text(await screen.findByTestId('model-payg'))).toContain('1');
    expect(text(screen.getByTestId('model-legacy'))).toContain('74');
    expect(screen.queryByRole('tab')).toBeNull();
  });

  it('switches to legacy weekly billing, shows what is owed and flags overdue amounts', async () => {
    mount('/admin/finance?section=restaurants');
    await screen.findByTestId('payg-row');
    fireEvent.click(screen.getByTestId('model-legacy'));
    const row = await screen.findByTestId('restaurant-row-arab');
    expect(new URLSearchParams(location.search).get('model')).toBe('legacy');
    expect(row.textContent).toContain('Legacy weekly');
    expect(row.textContent).toContain('10.00%');
    expect(row.textContent).toContain('Rs. 500.00');
    expect(row.textContent).toContain('Overdue Rs. 200.00');
    expect(screen.queryByTestId('row-balance')).toBeNull(); // a legacy restaurant is not shown a wallet
  });

  it('maps legacy filters to the server, resets the page on a filter change and clears them again', async () => {
    commercial.businesses.mockImplementation(async (f: { page?: number }) => ({ data: [legacyRow()], meta: meta(40, 3, f.page ?? 1) }));
    mount('/admin/finance?section=restaurants&model=legacy');
    await screen.findByTestId('restaurant-row-arab');
    fireEvent.click(screen.getByRole('button', { name: 'Next' }));
    await waitFor(() => expect(commercial.businesses).toHaveBeenLastCalledWith(expect.objectContaining({ page: 2 })));

    fireEvent.change(screen.getByLabelText('Show'), { target: { value: 'overdue' } });
    await waitFor(() => expect(commercial.businesses).toHaveBeenLastCalledWith(expect.objectContaining({ page: 1, overdue_only: true })));
    expect((commercial.businesses.mock.lastCall?.[0] as Record<string, unknown>).amount_due_only).toBeUndefined();

    fireEvent.change(screen.getByLabelText('Pricing'), { target: { value: 'missing' } });
    await waitFor(() => expect(commercial.businesses).toHaveBeenLastCalledWith(expect.objectContaining({ pricing: 'missing', overdue_only: true, page: 1 })));

    fireEvent.click(screen.getByTestId('legacy-clear-filters'));
    await waitFor(() => expect(commercial.businesses).toHaveBeenLastCalledWith(expect.objectContaining({ page: 1, pricing: undefined, overdue_only: undefined })));
    expect(screen.queryByTestId('legacy-clear-filters')).toBeNull();
  });

  it('maps pay-as-you-go filters to the server through the URL, resets the page and shows only real problems', async () => {
    payg.restaurants.mockImplementation(async (f: { page?: number }) => ({
      data: [paygRow({ anomalies: ['no_stored_pricing', 'negative_balance'], wallet: { balance_minor: -500, reserved_minor: 0, available_minor: -500 } })], meta: meta(60, 3, f.page ?? 1),
    }));
    mount('/admin/finance?section=restaurants&ppage=2');
    const row = await screen.findByTestId('payg-row');
    expect(payg.restaurants).toHaveBeenCalledWith(expect.objectContaining({ page: 2, cohort: 'all' }));
    expect(row.textContent).toContain('Negative balance');
    expect(row.textContent).not.toContain('No stored price'); // expected before the first order: not a problem

    fireEvent.change(screen.getByLabelText('Show'), { target: { value: 'negative' } });
    await waitFor(() => expect(payg.restaurants).toHaveBeenLastCalledWith(expect.objectContaining({ cohort: 'negative', page: 1 })));
    expect(new URLSearchParams(location.search).get('pcohort')).toBe('negative');
    expect(new URLSearchParams(location.search).get('ppage')).toBeNull();

    fireEvent.click(screen.getByTestId('payg-clear-filters'));
    await waitFor(() => expect(payg.restaurants).toHaveBeenLastCalledWith(expect.objectContaining({ cohort: 'all' })));
  });

  it('opens the restaurant\'s full-page profile from a row, and from an old drawer link', async () => {
    commercial.business.mockRejectedValue(new Error('not under test'));
    commercial.restaurantWallet.mockRejectedValue(new Error('not under test'));
    commercial.accountLimit.mockRejectedValue(new Error('not under test'));
    mount('/admin/finance?section=restaurants');
    fireEvent.click(await screen.findByRole('button', { name: 'Open Turkish Hub' }));
    await waitFor(() => expect(location.pathname).toBe('/admin/finance/restaurants/hub'));
    cleanup();

    mount('/admin/finance?section=restaurants&business_id=hub');
    await waitFor(() => expect(location.pathname).toBe('/admin/finance/restaurants/hub'));
  });

  it('has loading, empty and error states for each model', async () => {
    payg.restaurants.mockResolvedValueOnce({ data: [], meta: meta(0) });
    mount('/admin/finance?section=restaurants');
    expect(text(await screen.findByTestId('payg-empty'))).toMatch(/no restaurant is on pay-as-you-go/i);
    cleanup();
    commercial.businesses.mockRejectedValueOnce(new Error('boom'));
    mount('/admin/finance?section=restaurants&model=legacy');
    expect(await screen.findByTestId('error-box')).toBeTruthy();
    cleanup();
    commercial.businesses.mockResolvedValueOnce({ data: [], meta: meta(0) });
    mount('/admin/finance?section=restaurants&model=legacy&balance=overdue');
    expect(text(await screen.findByTestId('legacy-empty'))).toMatch(/no legacy weekly restaurant matches/i);
  });
});

describe('Restaurant profile page', () => {
  const profileDetail = (over: Record<string, unknown> = {}) => ({
    generated_at: '2026-11-14T10:00:00Z', business: { id: 'hub', name: 'Turkish Hub', slug: 'turkish-hub', timezone: 'Asia/Karachi', approval_status: 'approved', is_active: true, suspension: null },
    billing_mode: 'prepaid_payg', is_prepaid: true, pricing: { stored_version_in_force: true, effective: { source: 'payg_override', stored: true, rate_basis_points: 500 } },
    trial: { state: 'active', started_at: null, ends_at: '2026-12-02T18:39:00Z' },
    wallet: { currency: 'PKR', balance_minor: 205_000, reserved_minor: 0, available_minor: 205_000 },
    ledger: { entries: 1, derived_balance_minor: 205_000, derived_reserved_minor: 0, breakdown: { topup_credits_minor: 205_000, topup_reversals_minor: 0, commission_debits_minor: 0, commission_refunds_minor: 0, addon_debits_minor: 0, addon_refunds_minor: 0 }, active_holds: { count: 0, total_minor: 0 }, integrity: { ok: true, issues: [] }, matches_wallet: true },
    topups: { pending: { count: 0, total_minor: 0, oldest_submitted_at: null }, verified: { count: 1, total_minor: 205_000 }, rejected: { count: 1, total_minor: 200_000 }, reversed: { count: 0, total_minor: 0 } },
    commission: {
      current: { rate_basis_points: 0, minimum_fee_minor: null, maximum_fee_minor: null, eligible_value_components: ['items'], billable_sources: ['whatsapp_ai'], source: 'payg_trial', effective_from: '2026-11-18T00:00:00Z', effective_until: '2026-12-02T18:39:00Z' },
      after_trial: { rate_basis_points: 500, minimum_fee_minor: null, maximum_fee_minor: 10_000, eligible_value_components: ['delivery', 'items'], billable_sources: ['whatsapp_ai'], source: 'payg_override', effective_from: '2026-11-18T18:34:00Z', effective_until: null },
    },
    access: { state: 'not_applicable', reason_code: 'LIFECYCLE_OFF', enforced: false, grace_started_at: null, grace_ends_at: null, public_ordering: {} },
    incidents: { total: 0, outstanding: 0, latest: null }, ...over,
  });
  const version = { id: 'v1', version: 1, billing_model: 'percentage', rate_basis_points: 500, percent: '5.00%', minimum_fee_minor: null, maximum_fee_minor: 10_000, billable_sources: ['whatsapp_ai'], eligible_value_components: ['delivery', 'items'], discount_treatment: 'after_discount', charge_trigger: 'order_completed', billing_cycle: 'wallet', currency: 'PKR', effective_from: '2026-11-18T18:34:00Z', effective_until: null, created_by: null, created_at: null, used: true };
  const businessBody = (over: Record<string, unknown> = {}) => ({
    business: { id: 'hub', name: 'Turkish Hub', slug: 'turkish-hub', currency: 'PKR' }, billing_status: 'active',
    overview: { period: { start: '', end: '', label: 'November 2026' }, orders_handled: 0, eligible_order_value: rs(0), current_fee_rate: { configured: true, basis_points: 500, percent: '5.00%', effective_from: '2026-11-18T18:34:00Z' }, estimated_charges: rs(0), pricing_explanation: '', free_trial: { active: true, ends_at: '2026-12-02T18:39:00Z', days_remaining: 12 } },
    current_pricing_version: version, pricing_versions: [version], ...over,
  });
  const accountLimit = { configured: false, account_limit: null, state: 'not_configured', restriction: { state: 'unrestricted', is_restricted: false, new_billable_orders_allowed: true, restricted_at: null, reason: null, restricted_by_id: null }, exposure: { amount_minor: 0, currency: 'PKR' }, breakdown: { finalized_outstanding_minor: 0, unbilled_fee_minor: 0, unbilled_adjustments_minor: 0, unbilled_accrued_minor: 0 }, remaining_headroom_minor: null, over_limit_minor: null, other_currency_exposure: [] };
  const empty = { data: [], meta: meta(0) };

  beforeEach(() => {
    commercial.accountLimit.mockResolvedValue(accountLimit);
    commercial.statements.mockResolvedValue(empty);
    commercial.payments.mockResolvedValue(empty);
    commercial.orders.mockResolvedValue(empty);
    commercial.walletTopUps.mockResolvedValue(empty);
    commercial.restaurantWalletTransactions.mockResolvedValue(empty);
    commercial.restaurantWalletSummary.mockResolvedValue({ business_id: 'hub', period: { start: '', end: '', semantics: '' }, currency: 'PKR', net_topups_received: rs(0), net_commissions_collected: rs(0) });
    payg.whatsappUsage.mockRejectedValue(new Error('not under test'));
    payg.audit.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 30, total: 0 } });
  });

  it('shows a pay-as-you-go restaurant with its trial, wallet and the exact stored commission terms, source and dates', async () => {
    commercial.business.mockResolvedValue(businessBody());
    commercial.restaurantWallet.mockResolvedValue({ billing_mode: 'prepaid_payg', is_prepaid: true, wallet: { currency: 'PKR', balance_minor: 205_000, reserved_minor: 0, available_minor: 205_000 } });
    payg.detail.mockResolvedValue(profileDetail());
    mount('/admin/finance/restaurants/hub');

    expect(text(await screen.findByTestId('profile-name'))).toContain('Turkish Hub');
    expect(text(screen.getByTestId('billing-mode-badge'))).toContain('Pay-as-you-go');
    expect(text(screen.getByTestId('free-trial-badge'))).toContain('12 days left');
    expect((await screen.findByTestId('wallet-balance')).textContent).toContain('2,050.00'); // wallet from the ledger-explained position
    // Pricing: what is in force, what follows the trial, where each comes from, and when it applies. Nothing hardcoded.
    expect(text(await screen.findByTestId('terms-current'))).toContain('0% on items (no per-order cap)');
    expect(text(screen.getByTestId('terms-current-source'))).toContain('Free trial terms, from 2026-11-18');
    expect(text(screen.getByTestId('terms-after'))).toContain('5% on delivery + items (max Rs. 100.00)');
    expect(text(screen.getByTestId('terms-after-source'))).toContain('Restaurant-specific terms, from 2026-11-18, no end date');
    const history = screen.getByTestId('pricing-history');
    expect(within(history).getByTestId('pricing-version-row').textContent).toContain('PKR 100');
    expect(within(history).getByTestId('pricing-version-row').textContent).toContain('In force');
    // One page of sections; no tab list and no drawer.
    expect(screen.queryByRole('tablist')).toBeNull();
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(screen.getByTestId('back-to-restaurants').getAttribute('href')).toBe('/admin/finance?section=restaurants');
    // Weekly bills are not forced on a pay-as-you-go restaurant.
    expect(commercial.statements).not.toHaveBeenCalled();
  });

  it('shows a legacy weekly restaurant by what it owes, with no wallet operations and a way back to the legacy list', async () => {
    commercial.business.mockResolvedValue(businessBody({
      business: { id: 'arab', name: 'Arab Cuisine', slug: 'arab-cuisine', currency: 'PKR' },
      overview: { period: { start: '', end: '', label: 'November 2026' }, orders_handled: 0, eligible_order_value: rs(0), current_fee_rate: { configured: true, basis_points: 1000, percent: '10.00%', effective_from: '2026-09-30T00:00:00Z' }, estimated_charges: rs(0), pricing_explanation: '', receivables: { amount_due: rs(50_000), overdue: rs(20_000), outstanding_statement_count: 1, overdue_statement_count: 1, next_due_at: null } },
      pricing_versions: [], current_pricing_version: null,
    }));
    commercial.restaurantWallet.mockResolvedValue({ billing_mode: 'legacy_weekly', is_prepaid: false, wallet: { currency: 'PKR', balance_minor: 0, reserved_minor: 0, available_minor: 0 } });
    mount('/admin/finance/restaurants/arab');

    expect(text(await screen.findByTestId('profile-name'))).toContain('Arab Cuisine');
    expect(text(await screen.findByTestId('billing-mode-badge'))).toContain('Legacy weekly billing');
    expect(text(await screen.findByTestId('detail-amount-due'))).toContain('Rs. 500.00');
    expect(text(screen.getByTestId('detail-overdue'))).toContain('Rs. 200.00');
    expect(text(screen.getByTestId('pricing-fee-rate'))).toContain('10.00%');
    expect(payg.detail).not.toHaveBeenCalled(); // no pay-as-you-go wallet reads for a legacy restaurant
    expect(screen.queryByTestId('wallet-position')).toBeNull();
    expect(commercial.restaurantWalletTransactions).not.toHaveBeenCalled(); // wallet history stays collapsed until asked for
    expect(screen.getByTestId('pricing-history-empty')).toBeTruthy();
    expect(screen.getByTestId('back-to-restaurants').getAttribute('href')).toBe('/admin/finance?section=restaurants&model=legacy');
  });

  it('shows an honest error with a retry when the restaurant cannot be loaded', async () => {
    commercial.business.mockRejectedValueOnce(new Error('boom')).mockResolvedValue(businessBody());
    commercial.restaurantWallet.mockResolvedValue({ billing_mode: 'legacy_weekly', is_prepaid: false, wallet: { currency: 'PKR', balance_minor: 0, reserved_minor: 0, available_minor: 0 } });
    mount('/admin/finance/restaurants/hub');
    expect(text(await screen.findByTestId('profile-error'))).toMatch(/could not be loaded/i);
    fireEvent.click(screen.getByRole('button', { name: /retry/i }));
    expect(await screen.findByTestId('profile-name')).toBeTruthy();
  });
});
