// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { useWorkspaceStore } from '../store/workspace.store';
import { walletBillingApi, type WalletLedgerRow } from '../features/settings/api/walletBillingApi';
import { billingSummaryApi, type BillingSummary, type CommissionTerms } from '../features/settings/api/billingSummaryApi';
import { whatsappUsageApi, type WhatsAppNumberUsage, type WhatsAppUsage } from '../features/settings/api/whatsappUsageApi';
import { WalletBillingSettings } from '../features/settings/components/WalletBillingSettings';
import { BillingTransactions } from '../features/settings/components/BillingTransactions';
import { META_BILLING_HUB_URL } from '../lib/billingDisplay';
import type { AccessStatus } from '../types';

vi.mock('../features/settings/api/walletBillingApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/walletBillingApi')>();
  return { ...actual, walletBillingApi: { getOverview: vi.fn(), getTopUps: vi.fn(), getReceivingAccounts: vi.fn(), submitTopUp: vi.fn(), getTransactions: vi.fn(), getTopUpProof: vi.fn() } };
});
vi.mock('../features/settings/api/billingSummaryApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/billingSummaryApi')>();
  return { ...actual, billingSummaryApi: { get: vi.fn() } };
});
vi.mock('../features/settings/api/whatsappUsageApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/whatsappUsageApi')>();
  return { ...actual, whatsappUsageApi: { get: vi.fn() } };
});
vi.mock('../hooks/useWhatsAppConnection', () => ({ useWhatsAppConnection: () => ({ connection: connectionState.value }) }));
vi.mock('../hooks/useAccessStatus', () => ({ useAccessStatus: () => ({ access: { billing_mode: 'prepaid' }, refresh: vi.fn().mockResolvedValue(undefined) }) }));

const connectionState: { value: any } = { value: undefined };
const wallet = vi.mocked(walletBillingApi);
const summaryApi = vi.mocked(billingSummaryApi);
const usageApi = vi.mocked(whatsappUsageApi);

const terms = (over: Partial<CommissionTerms> = {}): CommissionTerms => ({
  rate_basis_points: 500, minimum_fee_minor: null, maximum_fee_minor: null, eligible_value_components: ['items'], billable_sources: ['whatsapp_ai'],
  source: 'payg_global', effective_from: '2026-11-24T14:00:00+00:00', effective_until: null, ...over,
});
const month = { period_start: '2026-11-30T19:00:00+00:00', period_end: '2026-12-31T19:00:00+00:00', timezone: 'Asia/Karachi', gross_minor: 12_500, refunded_minor: 2_500, net_minor: 10_000, charged_orders: 2, refunds: 1 };
const summary = (over: Partial<BillingSummary> = {}): BillingSummary => ({
  server_time: '2026-12-01T12:00:00+00:00', billing_model: 'payg', timezone: 'Asia/Karachi',
  trial: { state: 'ended', started_at: '2026-11-10T14:00:00+00:00', ends_at: '2026-11-24T14:00:00+00:00' },
  ai_orders: { new_orders_permitted: true, reason_code: 'AI_ON', top_up_resolves: false },
  commission: { current: terms(), after_trial: null, this_month: month },
  commercial_access: { state: 'not_applicable', reason_code: 'LIFECYCLE_OFF', enforced: false, grace_started_at: null, grace_ends_at: null, public_ordering: { table_qr: true, web: true } },
  entitlements: [], addon_purchases_enabled: false, addon_periods: [],
  wallet: { currency: 'PKR', balance_minor: 0, reserved_minor: 0, available_minor: 0, pending_topups: 0 }, ...over,
});
const access = (): AccessStatus => ({ billing_mode: 'prepaid', trial_state: 'expired', wallet_state: 'sufficient', new_ai_orders_permitted: true, paid_features_restricted: false, reason_code: 'PREPAID_FUNDED' });
const overview = (balance = 500_000, reserved = 0, pending = 0) => ({ wallet: { currency: 'PKR', balance_minor: balance, reserved_minor: reserved, available_minor: balance - reserved }, minimum_topup_minor: 50_000, payment_methods: ['jazzcash'], pending_topups: pending });
const number = (id: string, over: Partial<WhatsAppNumberUsage> = {}): WhatsAppNumberUsage => ({
  phone_number_id: id, delivered: 860, delivered_by_category: { service: 840, utility: 20 }, free: 840, free_by_reason: {}, billable: 20, billable_by_category: { utility: 20 },
  unknown_pricing: 0, conflicting_pricing: 0, failed_not_delivered: 0,
  free_service_allowance: { '2026-12': { allowance_limit: 1000, service_delivered: 840, allowance_used: 840, allowance_remaining: 160, evidence_complete: true } },
  estimated_meta_charges: { USD: '0.160000000000' }, estimated_complete: true, meta_bills: 'you_directly', ...over,
});
const usage = (over: Partial<WhatsAppUsage> = {}): WhatsAppUsage => ({
  period: { start: '2026-12-01T00:00:00+00:00', end: '2027-01-01T00:00:00+00:00', semantics: '[start,end)' }, numbers: [number('pn-1')],
  evidence_coverage: { status: 'period_in_progress', complete: false, note: null }, charged_to_wallet: false, note: '', ...over,
});
const row = (over: Partial<WalletLedgerRow>): WalletLedgerRow => ({
  id: Math.random().toString(36).slice(2), type: 'debit', amount_minor: 2_500, balance_delta_minor: -2_500, reserved_delta_minor: 0, balance_after_minor: 47_500, currency: 'PKR',
  source_type: 'restaurant_order', source_id: 'o1', order_number: 'OP-1001', reference: null, reverses_transaction_id: null, reason: null, created_at: '2026-12-01T10:00:00+00:00', ...over,
});

function open(role = 'owner') {
  const store = useWorkspaceStore.getState();
  store.clearAuth();
  store.setBusinesses([{ id: 'a', role, access: access() }]);
  store.setWorkspace({ id: 'a', name: 'Hub', timezone: 'Asia/Karachi' } as any);
  store.setUser({ role: role as any });
}
const mount = (path = '/billing') => {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><MemoryRouter initialEntries={[path]}><WalletBillingSettings /></MemoryRouter></QueryClientProvider>);
};

beforeEach(() => {
  localStorage.clear();
  connectionState.value = undefined;
  wallet.getOverview.mockResolvedValue(overview() as any);
  wallet.getTopUps.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 10, total: 0 } } as any);
  wallet.getReceivingAccounts.mockResolvedValue([{ id: 'a1', method: 'jazzcash', label: 'JazzCash', account_title: 'OrderPilot', account_number: '0300', iban: null, raast_id: null, provider_name: null, instructions: null }] as any);
  wallet.getTransactions.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } });
  summaryApi.get.mockResolvedValue(summary());
  usageApi.get.mockResolvedValue(usage());
});
afterEach(() => { cleanup(); vi.clearAllMocks(); });

describe('commission terms are shown exactly as the server reports them', () => {
  it('shows a per-order cap and the items-and-delivery basis when that is what the server says (never hides or rewrites them)', async () => {
    open();
    summaryApi.get.mockResolvedValue(summary({ commission: { current: terms({ maximum_fee_minor: 10_000, eligible_value_components: ['items', 'delivery'], source: 'payg_override' }), after_trial: null, this_month: month } }));
    mount();
    expect((await screen.findByTestId('commission-rate')).textContent).toBe('5%');
    expect(screen.getByTestId('commission-limits').textContent).toBe('at most Rs. 100.00 per order (cap)');
    expect(screen.getByTestId('commission-basis').textContent).toContain('items and delivery');
    expect(screen.getByTestId('commission-source').textContent).toBe('These terms were set specifically for your restaurant by OrderPilot.');
  });

  it('shows the uncapped, items-only terms of a standard version without a cap or a source claim for other versions', async () => {
    open();
    mount();
    expect((await screen.findByTestId('commission-limits')).textContent).toBe('No minimum or cap per order');
    expect(screen.getByTestId('commission-basis').textContent).toContain('menu items after any discount');
    expect(screen.getByTestId('commission-source').textContent).toBe('These are OrderPilot\'s standard pay-as-you-go terms.');
    cleanup();
    summaryApi.get.mockResolvedValue(summary({ commission: { current: terms({ source: 'legacy_weekly' }), after_trial: null, this_month: month } }));
    mount();
    await screen.findByTestId('commission-rate');
    expect(screen.queryByTestId('commission-source')).toBeNull();            // nothing is claimed about a version OrderPilot cannot describe
  });

  it('an active trial with restaurant-specific post-trial terms (5% and a Rs. 100 cap on items and delivery) shows exactly those terms, and the trial 0%', async () => {
    open();
    const configured = terms({ rate_basis_points: 500, maximum_fee_minor: 10_000, eligible_value_components: ['items', 'delivery'], source: 'payg_override' });
    summaryApi.get.mockResolvedValue(summary({
      trial: { state: 'active', started_at: '2026-11-20T14:00:00+00:00', ends_at: '2026-12-04T14:00:00+00:00' },
      commission: { current: terms({ rate_basis_points: 0, source: 'payg_trial' }), after_trial: configured, this_month: month },
    }));
    mount();
    expect((await screen.findByTestId('commission-trial-rate')).textContent).toBe('0%');
    expect(screen.getByTestId('commission-rate').textContent).toBe('5%');
    expect(screen.getByTestId('commission-limits').textContent).toBe('at most Rs. 100.00 per order (cap)');
    expect(screen.getByTestId('commission-basis').textContent).toContain('items and delivery');
    expect(screen.getByTestId('commission-sentence').textContent).toContain('items and delivery after any discount (at most Rs. 100.00 per order)');
    expect(screen.getByTestId('commission-source').textContent).toContain('set specifically for your restaurant');
  });

  it('a minimum fee is shown with the cap when the server has one', async () => {
    open();
    summaryApi.get.mockResolvedValue(summary({ commission: { current: terms({ minimum_fee_minor: 2_000, maximum_fee_minor: 10_000 }), after_trial: null, this_month: month } }));
    mount();
    expect((await screen.findByTestId('commission-limits')).textContent).toBe('at least Rs. 20.00 per order, at most Rs. 100.00 per order (cap)');
  });

  it("this month's charged, refunded and net amounts and counts are visible without opening anything", async () => {
    open();
    mount();
    const box = await screen.findByTestId('commission-month-summary');
    expect(box.closest('details')).toBeNull();
    expect(box.textContent).toContain('Rs. 125.00');
    expect(box.textContent).toContain('2 orders');
    expect(box.textContent).toContain('Rs. 25.00');
    expect(box.textContent).toContain('1 refund');
    expect(box.textContent).toContain('Rs. 100.00');
  });
});

describe('wallet activity separates money that moved from money that did not', () => {
  it('a hold is "held, not spent", a release returns to available, a free-trial hold charges nothing, and a refund is a credit', async () => {
    open();
    wallet.getTransactions.mockResolvedValue({
      data: [
        row({ id: 'h', type: 'reservation', amount_minor: 2_500, balance_delta_minor: 0, reserved_delta_minor: 2_500 }),
        row({ id: 'r', type: 'release', amount_minor: 2_500, balance_delta_minor: 0, reserved_delta_minor: -2_500 }),
        row({ id: 'z', type: 'reservation', amount_minor: 0, balance_delta_minor: 0, reserved_delta_minor: 0 }),
        row({ id: 'd', type: 'debit', amount_minor: 2_500, balance_delta_minor: -2_500 }),
        row({ id: 'f', type: 'reversal', amount_minor: 2_500, balance_delta_minor: 2_500, reason: 'duplicate charge' }),
      ],
      meta: { current_page: 1, last_page: 1, per_page: 20, total: 5 },
    });
    render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter><BillingTransactions /></MemoryRouter></QueryClientProvider>);
    const rows = await screen.findAllByTestId('ledger-row');
    const text = (i: number) => rows[i].textContent!;
    expect(text(0)).toContain('Money held for an open order');
    expect(text(0)).toContain('Held Rs. 25.00');
    expect(text(0)).toContain('Held, not spent yet');
    expect(text(0)).not.toMatch(/Balance after/);                                  // a hold does not change the balance
    expect(text(1)).toContain('Money released');
    expect(text(1)).toContain('Returned to available');
    expect(text(2)).toContain('Free-trial order');
    expect(text(2)).toContain('No commission charged');
    expect(text(3)).toContain('Commission charged');
    expect(text(3)).toContain('-Rs. 25.00');
    expect(text(4)).toContain('Refund');
    expect(text(4)).toContain('+Rs. 25.00');
  });

  it('a held amount is never a deduction from the available figure, and pending money is never available', async () => {
    open();
    wallet.getOverview.mockResolvedValue(overview(1_000_000, 200_000, 2) as any);
    mount();
    expect((await screen.findByTestId('wallet-available')).textContent).toBe('Rs. 8,000.00');
    expect(screen.getByTestId('wallet-reserved').textContent).toBe('Rs. 2,000.00');
    expect(screen.getByTestId('wallet-held').textContent).toContain('not spent');
    expect(screen.getByTestId('pending-claims-link').textContent).toContain('Not part of your balance yet');
  });
});

describe('WhatsApp usage: never an invented allowance, never zero for unknown', () => {
  // Meta's allowance, charges and payment card belong to a Meta Cloud connection; these tests describe that case.
  beforeEach(() => { connectionState.value = { status: 'connected', transport: 'meta_cloud', metaPhoneNumberId: 'pn-1' }; });

  it('capture off or evidence missing: no figure at all, on the report and on the dashboard', async () => {
    open();
    usageApi.get.mockResolvedValue(usage({ evidence_coverage: { status: 'capture_disabled', complete: false, note: 'Meta billing capture is off, so usage cannot be complete.' } }));
    mount();
    expect((await screen.findByTestId('usage-summary-unavailable')).textContent).toContain('Usage unavailable');
    expect(screen.queryByTestId('usage-summary-numbers')).toBeNull();
    cleanup();
    mount('/billing?section=whatsapp');
    await screen.findByTestId('usage-number');
    expect(screen.getByTestId('usage-unavailable')).toBeTruthy();
    expect(within(screen.getByTestId('usage-number')).getByTestId('allowance').textContent).toBe('Unavailable');
    expect(within(screen.getByTestId('usage-number')).getByTestId('delivered').textContent).toBe('Unavailable');
    expect(within(screen.getByTestId('usage-number')).getByTestId('estimate').textContent).toBe('Unavailable');
    expect(screen.getByTestId('billable').textContent).toBe('Unavailable');
    expect(screen.getByTestId('billing-whatsapp-usage').textContent).not.toMatch(/\b0\b.*service messages counted|840/);
  });

  it('several numbers stay separate (no combined quota); the connection record names its own number in words', async () => {
    open();
    connectionState.value = { status: 'connected', transport: 'meta_cloud', metaPhoneNumberId: 'pn-1', phone: '+92 300 1234567' };
    usageApi.get.mockResolvedValue(usage({
      numbers: [number('pn-1'), number('pn-2', { free_service_allowance: { '2026-12': { allowance_limit: 1000, service_delivered: 30, allowance_used: 30, allowance_remaining: 970, evidence_complete: true } }, delivered: 30 })],
    }));
    mount();
    const lines = await screen.findAllByTestId('usage-summary-number');
    expect(lines).toHaveLength(2);
    expect(lines[0].textContent).toContain('+92 300 1234567');
    expect(lines[0].textContent).toContain('840 of 1,000 free service messages used');
    expect(lines[1].textContent).toContain('Meta number ID pn-2');
    expect(lines[1].textContent).toContain('30 of 1,000 free service messages used');
    expect(screen.getByTestId('usage-summary-numbers').textContent).not.toContain('870');   // 840 + 30: never added up
    fireEvent.click(screen.getByTestId('open-whatsapp-usage'));
    const cards = await screen.findAllByTestId('usage-number');
    expect(cards.map((c) => within(c).getByTestId('allowance').textContent)).toEqual(['840', '30']);
    expect(within(cards[0]).getByTestId('number-label').textContent).toBe('+92 300 1234567');
    expect(within(cards[0]).getByTestId('number-label').getAttribute('title')).toBe('Meta number ID pn-1');   // kept, but out of the way
  });

  it('the dashboard says what it can and cannot know, and never calls the UTC month Meta\'s billing month', async () => {
    open();
    mount();
    await waitFor(() => expect(screen.getByTestId('whatsapp-usage-summary').textContent).toContain('December 2026 (UTC)'));
    fireEvent.click(screen.getByTestId('open-whatsapp-usage'));
    expect((await screen.findByTestId('usage-disclaimer')).textContent).toContain('UTC calendar months');
    expect(screen.getByTestId('usage-disclaimer').textContent).toContain('it is not a limit on how many messages you can send');
    expect(screen.getByTestId('billing-whatsapp-usage').textContent).not.toMatch(/Meta's billing month|messaging tier|buy more/i);
  });

  it('offers exactly one "Add payment method" link to Meta, with safe link attributes, the free limit and why it matters', async () => {
    open();
    usageApi.get.mockResolvedValue(usage({ numbers: [number('pn-1', { meta_bills: 'not_confirmed' })] }));
    mount('/billing?section=whatsapp');
    const link = (await screen.findByTestId('open-meta-billing')) as HTMLAnchorElement;
    expect(link.textContent).toContain('Add payment method');
    expect(link.getAttribute('href')).toBe(META_BILLING_HUB_URL);
    expect(META_BILLING_HUB_URL).toBe('https://business.facebook.com/latest/billing_hub/payment_methods/');
    expect(link.getAttribute('target')).toBe('_blank');
    expect(link.getAttribute('rel')).toBe('noopener noreferrer');
    expect(screen.getAllByTestId('open-meta-billing')).toHaveLength(1);
    const text = screen.getByTestId('meta-billing-card').textContent!;
    expect(text).toContain('1,000 service messages per number are free each month');   // the server's limit, not a constant
    expect(text).toContain('stop delivering your replies');
    expect(text).toContain('never takes these charges from your OrderPilot wallet');
    expect(text).toContain('OrderPilot never sees your card');
    expect(text).not.toMatch(/card is attached|payment method is attached|verified owner/i);
  });

  it('shows Meta\'s four message types with what is billed, and the banner warns when 20% or less of the free messages are left', async () => {
    open();
    mount('/billing?section=whatsapp');
    const card = await screen.findByTestId('usage-number');
    expect(within(card).getByTestId('type-marketing').textContent).toContain('0');
    expect(within(card).getByTestId('type-utility').textContent).toContain('20');
    expect(within(card).getByTestId('type-utility').textContent).toContain('20 billed');
    expect(within(card).getByTestId('type-authentication').textContent).toContain('0');
    expect(within(card).getByTestId('allowance').textContent).toBe('840');                // the service tile
    expect(within(card).getByTestId('delivered').textContent).toBe('860');                // the total
    expect(screen.getByTestId('meta-billing-card').getAttribute('data-urgency')).toBe('low');   // 160 of 1,000 left
    expect(screen.getByTestId('meta-billing-title').textContent).toContain('running out');
    cleanup();
    usageApi.get.mockResolvedValue(usage({ numbers: [number('pn-1', { free_service_allowance: { '2026-12': { allowance_limit: 1000, service_delivered: 10, allowance_used: 10, allowance_remaining: 990, evidence_complete: true } } })] }));
    mount('/billing?section=whatsapp');
    await screen.findByTestId('usage-number');
    expect(screen.getByTestId('meta-billing-card').getAttribute('data-urgency')).toBe('calm');
    expect(screen.getByTestId('meta-billing-title').textContent).toBe('Add a payment method to your WhatsApp account on Meta');
  });

  it('when Meta\'s own counts cover the month, the "counting started partway" notice goes, and the figures say they come from Meta', async () => {
    open();
    const meta = { covered: true, synced_at: new Date(Date.now() - 20 * 60_000).toISOString(), data_until: null, cost_reported: true, failing: false, free_tier_service: 840, free_entry_point: 0 };
    usageApi.get.mockResolvedValue(usage({ evidence_coverage: { status: 'before_first_retained_evidence', complete: false, note: null }, numbers: [number('pn-1', { meta })] }));
    mount();
    expect((await screen.findByTestId('usage-summary-number')).textContent).not.toContain('counting started');
    cleanup();
    mount('/billing?section=whatsapp');
    const card = await screen.findByTestId('usage-number');
    expect(screen.queryByTestId('usage-coverage')).toBeNull();
    expect(within(card).getByTestId('count-caption').textContent).not.toContain('earlier messages not included');
    expect(within(card).getByTestId('meta-updated').textContent).toContain('Updated from Meta 20 minutes ago');
    expect(within(card).getByTestId('estimate').textContent).toBe('≈ USD 0.16 (from Meta)');
    cleanup();
    // Meta not covering every number keeps the honest notice; a failed read says the figures are from delivery reports only.
    usageApi.get.mockResolvedValue(usage({
      evidence_coverage: { status: 'before_first_retained_evidence', complete: false, note: null },
      numbers: [number('pn-1', { meta }), number('pn-2', { meta: { ...meta, covered: false, failing: true, cost_reported: false } })],
    }));
    mount('/billing?section=whatsapp');
    const cards = await screen.findAllByTestId('usage-number');
    expect(screen.getByTestId('usage-coverage').textContent).toContain('Counting started partway');
    expect(within(cards[1]).getByTestId('meta-failing').textContent).toContain('delivery reports only');
    expect(within(cards[1]).getByTestId('estimate').textContent).toBe('≈ USD 0.16 (estimate)');
  });

  it('a number Meta bills to OrderPilot gets no payment action: the restaurant has nothing to add', async () => {
    open();
    usageApi.get.mockResolvedValue(usage({ numbers: [number('pn-1', { ownership_verified: true, meta_bills: 'orderpilot' })] }));
    mount('/billing?section=whatsapp');
    expect(await screen.findByTestId('meta-billing-orderpilot')).toBeTruthy();
    expect(screen.queryByTestId('open-meta-billing')).toBeNull();
    expect(screen.queryByRole('link', { name: /payment method|Meta Billing/i })).toBeNull();
    cleanup();
    // A mix: at least one number may need the restaurant's own payment method, so the action is offered once.
    usageApi.get.mockResolvedValue(usage({ numbers: [number('pn-1', { meta_bills: 'orderpilot' }), number('pn-2', { meta_bills: 'you_directly' })] }));
    mount('/billing?section=whatsapp');
    expect(await screen.findAllByTestId('open-meta-billing')).toHaveLength(1);
  });
});

describe('what each coverage state allows the usage screens to show', () => {
  beforeEach(() => { connectionState.value = { status: 'connected', transport: 'meta_cloud', metaPhoneNumberId: 'pn-1' }; });

  const cov = (status: string, complete = false, note: string | null = null) => ({ status, complete, note });
  it.each([
    ['before_first_retained_evidence'],
    ['out_of_retention'],
  ])('%s: the counted messages are shown with one line saying earlier messages are not included', async (status) => {
    open();
    usageApi.get.mockResolvedValue(usage({ evidence_coverage: cov(status, false, 'A backend note.') }));
    mount();
    const line = await screen.findByTestId('usage-summary-number');
    expect(line.textContent).toContain('840 of 1,000 free service messages used');
    expect(line.textContent).toContain('(counting started this month)');
    expect(screen.getByTestId('usage-summary-numbers').getAttribute('data-mode')).toBe('incomplete');
    cleanup();
    mount('/billing?section=whatsapp');
    const card = await screen.findByTestId('usage-number');
    expect(within(card).getByTestId('allowance').textContent).toBe('840');
    expect(within(card).getByTestId('delivered').textContent).toBe('860');
    expect(within(card).getByTestId('count-caption').textContent).toContain('earlier messages not included');
    expect(screen.getByTestId('usage-coverage').getAttribute('data-mode')).toBe('incomplete');
    expect(screen.getByTestId('usage-coverage').textContent).toContain('Counting started partway through');
    expect(screen.getAllByTestId('usage-coverage')).toHaveLength(1);    // one notice, not a stack of warnings
  });

  it('the running month and a complete month: counts are shown plainly, with no coverage banner', async () => {
    for (const coverage of [cov('period_in_progress'), cov('complete', true)]) {
      open();
      usageApi.get.mockResolvedValue(usage({ evidence_coverage: coverage }));
      mount();
      expect((await screen.findByTestId('usage-summary-number')).textContent).toContain('840 of 1,000 free service messages used');
      expect(screen.getByTestId('usage-summary-number').textContent).not.toMatch(/incomplete|counting started/);
      cleanup();
      mount('/billing?section=whatsapp');
      const card = await screen.findByTestId('usage-number');
      expect(within(card).getByTestId('allowance-remaining').textContent).toBe('160 of 1,000 left');
      expect(screen.queryByTestId('usage-coverage')).toBeNull();
      cleanup();
    }
  });

  it('capture on but nothing recorded yet: "not recorded yet", never a confirmed zero', async () => {
    open();
    usageApi.get.mockResolvedValue(usage({ numbers: [], evidence_coverage: cov('no_evidence') }));
    mount();
    expect((await screen.findByTestId('usage-summary-none')).textContent).toContain('not a confirmed zero');
    cleanup();
    mount('/billing?section=whatsapp');
    expect((await screen.findByTestId('usage-unconfirmed')).textContent).toContain('not a confirmed zero');
    expect(screen.queryByTestId('usage-empty')).toBeNull();
  });

  it('capture off: unavailable even if old records exist; an unknown status fails closed the same way', async () => {
    open();
    for (const status of ['capture_disabled', 'some_future_status']) {
      usageApi.get.mockResolvedValue(usage({ evidence_coverage: cov(status) }));
      mount();
      expect((await screen.findByTestId('usage-summary-unavailable')).textContent).toContain('Usage unavailable');
      expect(screen.queryByTestId('usage-summary-number')).toBeNull();
      cleanup();
    }
  });

  it('the current month with no number yet is "so far", never a final zero', async () => {
    open();
    usageApi.get.mockResolvedValue(usage({ numbers: [], evidence_coverage: cov('period_in_progress') }));
    mount();
    expect((await screen.findByTestId('usage-summary-none')).textContent).toContain('not a final zero');
  });

  it('there is no wallet action next to the Meta billing explanation: Meta is paid on Meta', async () => {
    open();
    mount('/billing?section=whatsapp');
    await screen.findByTestId('meta-billing-card');
    const page = screen.getByTestId('billing-whatsapp-usage');
    expect(within(page).queryByRole('button', { name: /add money|add funds|top.?up/i })).toBeNull();
    expect(page.textContent).not.toMatch(/increase.*(limit|tier|throughput)|buy more messages/i);
    expect(screen.getByTestId('meta-billing-card').textContent).toContain('never takes these charges from your OrderPilot wallet');
  });
});

describe('trial states', () => {
  it('trial expired without enough funds: AI paused with the owner\'s top-up action, and the wallet caption says so', async () => {
    open();
    wallet.getOverview.mockResolvedValue(overview(0, 0, 0) as any);
    summaryApi.get.mockResolvedValue(summary({ ai_orders: { new_orders_permitted: false, reason_code: 'PREPAID_TOP_UP_REQUIRED', top_up_resolves: true } }));
    mount();
    expect((await screen.findByTestId('ai-orders-status')).textContent).toContain('Add money to resume new AI orders');
    await waitFor(() => expect(screen.getByTestId('wallet-balance-caption').textContent).toBe('Not enough to cover a new order commission.'));
    fireEvent.click(screen.getByTestId('overview-add-funds'));
    expect(await screen.findByRole('dialog')).toBeTruthy();
  });

  it('trial expired with enough funds: no alert, the plain pay-as-you-go status, the wallet is for commissions', async () => {
    open();
    mount();
    expect((await screen.findByTestId('payg-status-rows')).textContent).toContain('Paid from your wallet');
    expect(screen.queryByTestId('billing-status')).toBeNull();
    expect(screen.getByTestId('wallet-balance-caption').textContent).toBe('Available for WhatsApp AI order commissions.');
  });
});
