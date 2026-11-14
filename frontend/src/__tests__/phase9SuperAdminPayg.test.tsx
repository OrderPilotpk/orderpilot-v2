// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, useLocation } from 'react-router-dom';
import { ApiError } from '../api/http';

// Minimal DOM matchers (the project does not ship jest-dom).
interface DomMatchers<R = unknown> {
  toHaveTextContent(expected: string | RegExp): R; toHaveAttribute(name: string, value?: string): R; toBeInTheDocument(): R;
  toHaveClass(name: string): R; toBeDisabled(): R; toBeEnabled(): R;
}
declare module 'vitest' { interface Assertion<T = any> extends DomMatchers<T> {} interface AsymmetricMatchersContaining extends DomMatchers {} }
expect.extend({
  toHaveTextContent(el: HTMLElement, expected: string | RegExp) {
    const text = (el.textContent ?? '').replace(/\s+/g, ' ');
    const pass = typeof expected === 'string' ? text.includes(expected) : expected.test(text);
    return { pass, message: () => `expected text "${text}" ${pass ? 'not ' : ''}to match ${String(expected)}` };
  },
  toHaveAttribute(el: HTMLElement, name: string, value?: string) {
    const actual = el.getAttribute(name);
    const pass = value === undefined ? actual !== null : actual === value;
    return { pass, message: () => `expected attribute ${name}=${String(value)} but got ${String(actual)}` };
  },
  toBeInTheDocument(el: HTMLElement) { const pass = !!el && el.ownerDocument.contains(el); return { pass, message: () => 'expected element in document' }; },
  toHaveClass(el: HTMLElement, name: string) { const pass = el.classList.contains(name); return { pass, message: () => `expected class ${name} on "${el.className}"` }; },
  toBeDisabled(el: HTMLElement) { const pass = (el as HTMLButtonElement).disabled === true; return { pass, message: () => 'expected disabled' }; },
  toBeEnabled(el: HTMLElement) { const pass = (el as HTMLButtonElement).disabled === false; return { pass, message: () => 'expected enabled' }; },
});

const api = vi.hoisted(() => ({
  overview: vi.fn(), restaurants: vi.fn(), detail: vi.fn(), config: vi.fn(), catalog: vi.fn(), whatsappRates: vi.fn(),
  accessLifecycle: vi.fn(), entitlements: vi.fn(), whatsappUsage: vi.fn(), contribution: vi.fn(), audit: vi.fn(),
  incidents: vi.fn(), acknowledgeIncident: vi.fn(), resolveIncident: vi.fn(),
}));
const admin = vi.hoisted(() => ({ paygPricing: vi.fn() }));
vi.mock('../features/superadmin/api/prepaidAdminApi', async (importOriginal) => ({ ...(await importOriginal<object>()), prepaidAdminApi: api }));
vi.mock('../features/superadmin/api/commercialBillingAdminApi', async (importOriginal) => ({ ...(await importOriginal<object>()), commercialBillingAdminApi: admin }));
vi.mock('../features/superadmin/finance/RestaurantBillingDetailSheet', () => ({ RestaurantBillingDetailSheet: ({ businessId }: { businessId: string | null }) => (businessId ? <div data-testid="sheet">sheet {businessId}</div> : null) }));

import { PaygHealth } from '../features/superadmin/finance/payg/PaygHealth';
import { PaygRestaurants } from '../features/superadmin/finance/payg/PaygRestaurants';
import { PaygIncidents, incidentErrorMessage } from '../features/superadmin/finance/payg/PaygIncidents';
import { PaygPricingFeatures } from '../features/superadmin/finance/payg/PaygPricingFeatures';
import { PrepaidRestaurantPanel } from '../features/superadmin/finance/payg/PrepaidRestaurantPanel';
import { accessText, anomalyInfo, causeLabel, rateText, trialText } from '../features/superadmin/finance/payg/paygDisplay';

const overview = {
  generated_at: '2026-11-14T10:00:00Z',
  lifecycle: { mode: 'observe', tracking: true, enforcing: false, grace_configured: false },
  cohorts: { payg_total: 12, legacy_weekly: 3, trial_active: 5, trial_ended: 7, no_trial_dates: 0, no_available_after_trial: 2, suspended: 1 },
  wallet_health: { negative_count: 1, negative_total_minor: 25_000 },
  access_states_recorded: { healthy: 9, grace: 1, paused: 0, not_tracked: 2 },
  incidents: { open: 1, acknowledged: 1, cleared_unresolved: 0, resolved: 4, outstanding: 2 },
  topups_pending: { count: 3, total_minor: 300_000, oldest_submitted_at: '2026-11-10T08:00:00Z' },
  platform_pricing: { available: true, version: 2, commission_basis_points: 250, source: 'superadmin' },
  anomalies: { no_stored_pricing: 0, pricing_unavailable: 0, ledger_mismatch_deleted: 1, ledger_mismatch: 1, negative_balance: 1, suspended_but_funded: 0, expired_addons: 2 },
};
const row = (over: Record<string, unknown> = {}) => ({
  id: 'b1', name: 'Karachi Kitchen', slug: 'karachi-kitchen', timezone: 'Asia/Karachi', approval_status: 'approved', is_active: true,
  trial: { state: 'ended', ends_at: '2026-10-01T00:00:00Z' }, wallet: { balance_minor: 10_000, reserved_minor: 2_000, available_minor: 8_000 },
  pending_topups: { count: 0, total_minor: 0 }, commission: { current_basis_points: 250, after_trial_basis_points: 250 },
  access: { state: 'healthy', reason_code: 'OK', enforced: false, grace_started_at: null, grace_ends_at: null, public_ordering: {} }, incident: null, anomalies: [], ...over,
});
const page = (rows: unknown[], extra = {}) => ({ data: rows, meta: { current_page: 1, last_page: 1, per_page: 25, total: rows.length, ...extra } });
const incident = (over: Record<string, unknown> = {}) => ({
  id: 'i1', business_id: 'b1', kind: 'negative_wallet', status: 'open', outstanding: true, opening_balance_minor: -5_000, opening_wallet_transaction_id: null, opening_cause: 'unresolved',
  detected_balance_minor: -5_000, opened_at: '2026-11-12T00:00:00Z', acknowledged_at: null, acknowledged_by_id: null, acknowledgement_note: null, cleared_at: null,
  clearing_balance_minor: null, clearing_wallet_transaction_id: null, clearing_cause: null, resolved_at: null, resolved_by_id: null, resolution_reason: null,
  business_name: 'Karachi Kitchen', current_balance_minor: -5_000, ...over,
});
const queue = (list: unknown[]) => ({ incidents: list, pagination: { page: 1, per_page: 25, total: list.length }, outstanding_total: list.length });

function Loc() { const l = useLocation(); return <div data-testid="loc">{l.search}</div>; }
function mount(ui: React.ReactElement, url = '/admin/finance?section=payg') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  return render(<QueryClientProvider client={client}><MemoryRouter initialEntries={[url]}>{ui}<Loc /></MemoryRouter></QueryClientProvider>);
}

beforeEach(() => { Object.values(api).forEach((f) => f.mockReset()); admin.paygPricing.mockReset(); });
afterEach(() => cleanup());

describe('display helpers', () => {
  it('never presents an unenforced state as a restriction and never invents a cause', () => {
    expect(accessText({ state: 'paused', reason_code: 'X', enforced: false, grace_started_at: null, grace_ends_at: null, public_ordering: {} }).note).toMatch(/not enforced/i);
    expect(accessText(null).label).toBe('Not tracked');
    expect(causeLabel('unresolved', null)).toMatch(/not identifiable/i);
    expect(causeLabel('identified', 'abcdef123456')).toBe('Ledger entry abcdef12');
    expect(anomalyInfo('something_new').label).toBe('something new');
  });
  it('states the paid rate separately from the trial rate and keeps unreadable terms visible', () => {
    expect(rateText({ trial: { state: 'active', ends_at: null }, commission: { current_basis_points: 0, after_trial_basis_points: 250 } })).toContain('after trial');
    expect(rateText({ trial: { state: 'active', ends_at: null }, commission: { current_basis_points: 0, after_trial_basis_points: null } })).toMatch(/paid rate unreadable/);
    expect(rateText({ trial: { state: 'ended', ends_at: null }, commission: { current_basis_points: null, after_trial_basis_points: null } })).toBe('Unreadable');
    expect(trialText({ state: 'none', ends_at: null }, 'Asia/Karachi')).toBe('No trial dates');
  });
});

describe('PaygHealth', () => {
  it('shows server counts, links each to its list and says what the lifecycle does', async () => {
    api.overview.mockResolvedValue(overview);
    const onOpen = vi.fn();
    mount(<PaygHealth onOpen={onOpen} />);
    expect(await screen.findByTestId('kpi-payg-total')).toHaveTextContent('12');
    expect(screen.getByTestId('lifecycle-note')).toHaveTextContent(/nothing is restricted/i);
    expect(screen.getByTestId('kpi-negative-total')).toHaveTextContent('250');
    expect(screen.getByTestId('anomaly-ledger_mismatch')).toHaveAttribute('data-count', '1');
    fireEvent.click(screen.getByRole('button', { name: 'Show restaurants: Ledger mismatch' }));
    expect(onOpen).toHaveBeenCalledWith({ tab: 'restaurants', cohort: 'mismatch' });
    fireEvent.click(screen.getByRole('button', { name: 'Open incident queue' }));
    expect(onOpen).toHaveBeenCalledWith({ tab: 'incidents' });
  });
  it('shows an error with retry and does not render zeros', async () => {
    api.overview.mockRejectedValueOnce(new Error('boom')).mockResolvedValue(overview);
    mount(<PaygHealth onOpen={vi.fn()} />);
    expect(await screen.findByTestId('error-box')).toBeInTheDocument();
    expect(screen.queryByTestId('kpi-payg-total')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: /retry/i }));
    expect(await screen.findByTestId('kpi-payg-total')).toBeInTheDocument();
  });
});

describe('PaygRestaurants', () => {
  it('lists rows from the server, filters through the URL and opens the shared sheet', async () => {
    api.restaurants.mockResolvedValue(page([row(), row({ id: 'b2', name: 'Lahore Grill', anomalies: ['ledger_mismatch'], wallet: { balance_minor: -500, reserved_minor: 0, available_minor: -500 } })]));
    mount(<PaygRestaurants />);
    expect(await screen.findAllByTestId('payg-row')).toHaveLength(2);
    expect(screen.getAllByTestId('row-available')[1]).toHaveClass('text-rose-700');
    expect(screen.getByText('Ledger mismatch')).toBeInTheDocument();
    fireEvent.change(screen.getByTestId('payg-cohort'), { target: { value: 'negative' } });
    await waitFor(() => expect(api.restaurants).toHaveBeenLastCalledWith(expect.objectContaining({ cohort: 'negative', page: 1 })));
    expect(screen.getByTestId('loc')).toHaveTextContent('pcohort=negative');
    fireEvent.click(screen.getAllByRole('button', { name: 'Open Karachi Kitchen' })[0]);
    expect(await screen.findByTestId('sheet')).toHaveTextContent('b1');
    expect(screen.getByTestId('loc')).toHaveTextContent('detail_tab=payg');
  });
  it('ignores an unknown cohort in the URL, debounces search and resets the page', async () => {
    api.restaurants.mockResolvedValue(page([row()], { last_page: 3, total: 60, current_page: 2 }));
    mount(<PaygRestaurants />, '/admin/finance?section=payg&payg=restaurants&pcohort=bogus&ppage=2');
    await screen.findByTestId('payg-table');
    expect(api.restaurants).toHaveBeenCalledWith(expect.objectContaining({ cohort: 'all', page: 2 }));
    fireEvent.change(screen.getByTestId('payg-search'), { target: { value: 'kar' } });
    await waitFor(() => expect(api.restaurants).toHaveBeenLastCalledWith(expect.objectContaining({ search: 'kar', page: 1 })), { timeout: 2000 });
    expect(screen.getByTestId('loc')).not.toHaveTextContent('ppage');
  });
  it('has distinct empty and error states', async () => {
    api.restaurants.mockResolvedValueOnce(page([]));
    mount(<PaygRestaurants />);
    expect(await screen.findByTestId('payg-empty')).toHaveTextContent(/no restaurant is on pay-as-you-go/i);
    cleanup();
    api.restaurants.mockRejectedValue(new Error('x'));
    mount(<PaygRestaurants />);
    expect(await screen.findByTestId('error-box')).toBeInTheDocument();
  });
  it('exposes a labelled table and named controls', async () => {
    api.restaurants.mockResolvedValue(page([row()]));
    mount(<PaygRestaurants />);
    const table = await screen.findByRole('table', { name: 'PAYG restaurants' });
    expect(within(table).getAllByRole('columnheader').length).toBeGreaterThanOrEqual(7);
    expect(screen.getByLabelText('Search by name or address')).toBeInTheDocument();
    expect(screen.getByLabelText('Group')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /sort direction/i })).toBeInTheDocument();
  });
});

describe('PaygIncidents', () => {
  it('requires a reason, confirms, submits once and refreshes', async () => {
    api.incidents.mockResolvedValue(queue([incident()]));
    let release!: (v: unknown) => void;
    api.acknowledgeIncident.mockReturnValue(new Promise((r) => { release = r; }));
    mount(<PaygIncidents />);
    fireEvent.click(await screen.findByRole('button', { name: 'Acknowledge' }));
    const confirm = await screen.findByTestId('incident-confirm');
    expect(confirm).toBeDisabled();
    fireEvent.change(screen.getByTestId('incident-reason'), { target: { value: 'ab' } });
    expect(confirm).toBeDisabled();
    fireEvent.change(screen.getByTestId('incident-reason'), { target: { value: 'Called the owner' } });
    expect(confirm).toBeEnabled();
    fireEvent.click(confirm); fireEvent.click(confirm); fireEvent.click(confirm);
    await waitFor(() => expect(api.acknowledgeIncident).toHaveBeenCalledTimes(1));
    expect(api.acknowledgeIncident).toHaveBeenCalledWith('i1', 'Called the owner');
    release({ incident: incident({ status: 'acknowledged' }), replayed: false });
    expect(await screen.findByTestId('incident-notice')).toHaveTextContent(/acknowledged and audited/i);
    await waitFor(() => expect(api.incidents.mock.calls.length).toBeGreaterThan(1));
  });
  it('only offers Resolve on a cleared incident and describes the wallet state honestly', async () => {
    api.incidents.mockResolvedValue(queue([incident({ id: 'a', status: 'acknowledged' }), incident({ id: 'c', status: 'cleared', outstanding: false, current_balance_minor: 1_000 })]));
    mount(<PaygIncidents />);
    await screen.findAllByTestId('incident-row');
    expect(screen.getAllByRole('button', { name: 'Resolve…' })).toHaveLength(1);
    expect(within(screen.getAllByTestId('incident-row')[0]).getByRole('button', { name: 'Acknowledged' })).toBeDisabled();
    expect(screen.getAllByText('Wallet still negative').length).toBeGreaterThan(0);
  });
  it('shows a friendly message for a stale-state conflict and keeps the dialog open', async () => {
    api.incidents.mockResolvedValue(queue([incident({ status: 'cleared', outstanding: false })]));
    api.resolveIncident.mockRejectedValue(new ApiError('raw server text', 409, 'FINANCE_INCIDENT_ALREADY_RESOLVED'));
    mount(<PaygIncidents />);
    fireEvent.click(await screen.findByRole('button', { name: 'Resolve…' }));
    fireEvent.change(await screen.findByTestId('incident-reason'), { target: { value: 'Verified top-up covered it' } });
    fireEvent.click(screen.getByTestId('incident-confirm'));
    const message = await screen.findByTestId('incident-error');
    expect(message).toHaveTextContent(/already resolved/i);
    expect(message).not.toHaveTextContent('raw server text');
  });
  it('maps every known code and falls back safely', () => {
    for (const code of ['FINANCE_INCIDENT_ALREADY_ACKNOWLEDGED', 'FINANCE_INCIDENT_ALREADY_CLEARED', 'FINANCE_INCIDENT_NOT_CLEARED', 'FINANCE_INCIDENT_NOT_FOUND', 'FINANCE_INCIDENT_FORBIDDEN', 'FINANCE_INCIDENT_REASON_REQUIRED']) {
      expect(incidentErrorMessage(new ApiError('x', 409, code))).not.toMatch(/could not be saved/);
    }
    expect(incidentErrorMessage(new ApiError('x', 403))).toMatch(/not allowed/i);
    expect(incidentErrorMessage(new Error('weird'))).toMatch(/nothing was changed/i);
  });
  it('has an empty and an error state', async () => {
    api.incidents.mockResolvedValueOnce(queue([]));
    mount(<PaygIncidents />);
    expect(await screen.findByTestId('incidents-empty')).toBeInTheDocument();
    cleanup();
    api.incidents.mockRejectedValue(new Error('x'));
    mount(<PaygIncidents />);
    expect(await screen.findByTestId('error-box')).toBeInTheDocument();
  });
});

describe('PaygPricingFeatures (read-only)', () => {
  const config = { items: [
    { key: 'COMMERCIAL_PREPAID_BILLING_ENABLED', label: 'Prepaid billing', kind: 'switch', value: false, state: 'off', note: '' },
    { key: 'COMMERCIAL_ACCESS_GRACE_HOURS', label: 'Grace length', kind: 'setting', value: null, state: 'not_configured', note: 'No default.' },
  ], facts: { addon_catalog_versions: 0, addon_catalog_versions_approved: 0, addon_skus_sellable_now: 0, meta_pass_through: 'not_implemented', automatic_addon_renewal: 'not_implemented' }, notes: ['Flags are deployment settings.'] };
  it('shows flags, versions and rates with no way to change them', async () => {
    api.config.mockResolvedValue(config);
    admin.paygPricing.mockResolvedValue({ fixed_rules: { trial_commission_basis_points: 0 }, history: [{ version: 2, commission_basis_points: 250, max_fee_minor: null, minimum_topup_minor: 50_000, effective_from: '2026-10-01T00:00:00Z', status: 'current', source: 'superadmin' }] });
    api.catalog.mockResolvedValue({ addon_purchases_enabled: false, features: [{ feature: 'ai', name: 'AI assistant', tier: 'addon' }], skus: [], versions: [] });
    api.whatsappRates.mockResolvedValue([]);
    mount(<PaygPricingFeatures />);
    expect(await screen.findAllByTestId('config-item')).toHaveLength(2);
    expect(screen.getByText('Not configured')).toBeInTheDocument();
    expect(screen.getByTestId('config-facts')).toHaveTextContent('Not implemented');
    expect(await screen.findByTestId('pricing-table')).toHaveTextContent('v2');
    expect(await screen.findByTestId('catalog-empty')).toHaveTextContent(/nothing is for sale/i);
    expect(screen.getByTestId('rates-empty')).toBeInTheDocument();
    expect(screen.getByTestId('trial-rule')).toHaveTextContent(/free trial charges/i);
    expect(screen.queryByRole('textbox')).toBeNull();
    expect(screen.queryByRole('switch')).toBeNull();
    expect(screen.queryByRole('checkbox')).toBeNull();
    expect(screen.queryByRole('button')).toBeNull();
  });
  it('degrades per section when one source fails', async () => {
    api.config.mockRejectedValue(new Error('x'));
    admin.paygPricing.mockResolvedValue({ fixed_rules: { trial_commission_basis_points: 0 }, history: [] });
    api.catalog.mockResolvedValue({ addon_purchases_enabled: false, features: [], skus: [], versions: [] });
    api.whatsappRates.mockResolvedValue([]);
    mount(<PaygPricingFeatures />);
    expect(await screen.findByTestId('error-box')).toBeInTheDocument();
    expect(await screen.findByTestId('catalog-empty')).toBeInTheDocument();
  });
});

describe('PrepaidRestaurantPanel', () => {
  const detail = (over: Record<string, unknown> = {}) => ({
    generated_at: '2026-11-14T10:00:00Z', business: { id: 'b1', name: 'K', slug: 'k', timezone: 'Asia/Karachi', approval_status: 'approved', is_active: true, suspension: null },
    billing_mode: 'prepaid_payg', is_prepaid: true, pricing: { stored_version_in_force: true, effective: { source: 'payg_global', stored: true, rate_basis_points: 250 } }, trial: { state: 'ended', started_at: null, ends_at: null },
    wallet: { currency: 'PKR', balance_minor: 10_000, reserved_minor: 2_000, available_minor: 8_000 },
    ledger: { entries: 5, derived_balance_minor: 10_000, derived_reserved_minor: 2_000, breakdown: { topup_credits_minor: 20_000, topup_reversals_minor: 0, commission_debits_minor: 9_000, commission_refunds_minor: 0, addon_debits_minor: 1_000, addon_refunds_minor: 0 }, active_holds: { count: 1, total_minor: 2_000 }, integrity: { ok: true, issues: [] }, matches_wallet: true },
    topups: { pending: { count: 1, total_minor: 5_000, oldest_submitted_at: null }, verified: { count: 1, total_minor: 20_000 }, rejected: { count: 0, total_minor: 0 }, reversed: { count: 0, total_minor: 0 } },
    commission: { current: { rate_basis_points: 250, minimum_fee_minor: null, maximum_fee_minor: null, eligible_value_components: ['items'], billable_sources: ['web'], source: 'superadmin', effective_from: null, effective_until: null }, after_trial: null },
    access: { state: 'healthy', reason_code: 'OK', enforced: false, grace_started_at: null, grace_ends_at: null, public_ordering: {} }, incidents: { total: 0, outstanding: 0, latest: null }, ...over,
  });
  it('explains the balance from ledger figures and has no mutation controls', async () => {
    api.detail.mockResolvedValue(detail());
    mount(<PrepaidRestaurantPanel businessId="b1" />);
    expect(await screen.findByTestId('wallet-balance')).toHaveTextContent('100');
    expect(screen.getByTestId('bk-total')).toHaveTextContent(screen.getByTestId('wallet-balance').textContent ?? '');
    expect(screen.getByTestId('tu-pending')).toHaveTextContent('1');
    expect(screen.queryByTestId('mismatch-alert')).toBeNull();
    expect(screen.queryByRole('button', { name: /approve|reject|reverse|resolve|acknowledge/i })).toBeNull();
  });
  it('raises an alert and says not to hand-correct when the wallet disagrees with the ledger', async () => {
    api.detail.mockResolvedValue(detail({ ledger: { ...detail().ledger, matches_wallet: false, derived_balance_minor: 9_000, integrity: { ok: false, issues: ['balance differs'] } } }));
    mount(<PrepaidRestaurantPanel businessId="b1" />);
    const alert = await screen.findByTestId('mismatch-alert');
    expect(alert).toHaveAttribute('role', 'alert');
    expect(alert).toHaveTextContent(/do not correct the wallet by hand/i);
    expect(alert).toHaveTextContent('balance differs');
  });
  it('states that a legacy weekly restaurant has no wallet', async () => {
    api.detail.mockResolvedValue(detail({ is_prepaid: false, billing_mode: 'legacy_weekly' }));
    mount(<PrepaidRestaurantPanel businessId="b1" />);
    expect(await screen.findByTestId('not-payg')).toBeInTheDocument();
  });
  it('separates the WhatsApp estimate from any invoice and warns on unknown billing owners', async () => {
    api.whatsappUsage.mockResolvedValue({
      period: { start: '2026-11-01T00:00:00Z', end: '2026-12-01T00:00:00Z', semantics: 'x' }, business: { id: 'b1', name: 'K' }, basis: 'estimated', invoice_verified: false,
      usage: { numbers: [{ phone_number_id: '123', delivered: 10, free: 4, billable: 6, unknown_pricing: 1, conflicting_pricing: 0, failed_not_delivered: 0, owners_seen: ['unknown', 'orderpilot'], months: {}, cost: { by_currency: {}, estimated_complete: false, unresolved_market: 0, unresolved_category: 0, unresolved_rate: 1 } }],
        evidence_coverage: { status: 'partial', complete: false }, orderpilot_borne: { estimated_pkr: '12.3456', billable_messages: 6, priced_messages: 5, unpriced_messages: 1, unconverted_messages: 0, undetermined_messages: 0, complete: false }, unknown_owner_billable_messages: 2, unknown_owner_undetermined_messages: 0, unresolved_messages: 1 },
    });
    mount(<PrepaidRestaurantPanel businessId="b1" />, '/x?pa=whatsapp');
    expect(await screen.findByTestId('estimate-note')).toHaveTextContent(/not verified against any meta invoice/i);
    expect(screen.getByTestId('wa-estimate')).toHaveTextContent('12.3456 · estimate');
    expect(screen.getByTestId('invoice-state')).toHaveTextContent('not verified');
    expect(screen.getByTestId('wa-complete')).toHaveTextContent(/incomplete/i);
    expect(screen.getByTestId('unknown-owner')).toHaveTextContent('2');
    expect(screen.getByTestId('wa-number')).toHaveTextContent('Not confirmed');
  });
  it('switches sections through the URL and reads history for this restaurant only', async () => {
    api.detail.mockResolvedValue(detail());
    api.audit.mockResolvedValue({ data: [{ id: 'a1', action: 'finance_incident.acknowledged', actor: { name: 'Root' }, reason: 'called', created_at: '2026-11-13T00:00:00Z' }], meta: { current_page: 1, last_page: 1, per_page: 30, total: 1 } });
    mount(<PrepaidRestaurantPanel businessId="b1" />);
    await screen.findByTestId('ledger-section');
    fireEvent.click(screen.getByRole('button', { name: 'History' }));
    expect(await screen.findByTestId('audit-row')).toHaveTextContent('Root');
    expect(api.audit).toHaveBeenCalledWith('b1', 1);
    expect(screen.getByTestId('loc')).toHaveTextContent('pa=history');
  });
});

describe('pricing classification (review round 1)', () => {
  it('the restaurant panel says nothing is missing when only the stored version is absent, and says so when unresolvable', async () => {
    const base = { generated_at: '2026-11-14T10:00:00Z', business: { id: 'b1', name: 'K', slug: 'k', timezone: 'Asia/Karachi', approval_status: 'approved', is_active: true, suspension: null }, billing_mode: 'prepaid_payg', is_prepaid: true, trial: { state: 'ended', started_at: null, ends_at: null }, wallet: { currency: 'PKR', balance_minor: 0, reserved_minor: 0, available_minor: 0 }, ledger: { entries: 0, derived_balance_minor: 0, derived_reserved_minor: 0, breakdown: { topup_credits_minor: 0, topup_reversals_minor: 0, commission_debits_minor: 0, commission_refunds_minor: 0, addon_debits_minor: 0, addon_refunds_minor: 0 }, active_holds: { count: 0, total_minor: 0 }, integrity: { ok: true, issues: [] }, matches_wallet: true }, topups: { pending: { count: 0, total_minor: 0, oldest_submitted_at: null }, verified: { count: 0, total_minor: 0 }, rejected: { count: 0, total_minor: 0 }, reversed: { count: 0, total_minor: 0 } }, commission: { current: null, after_trial: null }, access: { state: 'healthy', reason_code: 'OK', enforced: false, grace_started_at: null, grace_ends_at: null, public_ordering: {} }, incidents: { total: 0, outstanding: 0, latest: null } };
    api.detail.mockResolvedValueOnce({ ...base, pricing: { stored_version_in_force: false, effective: { source: 'payg_global', stored: false, rate_basis_points: 250 } } });
    mount(<PrepaidRestaurantPanel businessId="b1" />);
    expect((await screen.findByTestId('pricing-state')).textContent).toMatch(/nothing is missing/i);
    cleanup();
    api.detail.mockResolvedValueOnce({ ...base, pricing: { stored_version_in_force: false, effective: null } });
    mount(<PrepaidRestaurantPanel businessId="b1" />);
    expect((await screen.findByTestId('pricing-state')).textContent).toMatch(/cannot be determined/i);
  });
  it('never calls a restaurant without a stored version unpriced, and reserves the alarm for unresolvable platform terms', () => {
    expect(anomalyInfo('no_stored_pricing').tone).toBe('neutral');
    expect(anomalyInfo('no_stored_pricing').explain).toMatch(/can still be priced/i);
    expect(anomalyInfo('no_stored_pricing').explain).not.toMatch(/cannot be priced/i);
    expect(anomalyInfo('pricing_unavailable').tone).toBe('danger');
    expect(anomalyInfo('missing_pricing').label).toBe('missing pricing');
  });
  it('the health screen separates the two and reports deleted-restaurant mismatches apart', async () => {
    api.overview.mockResolvedValue({ ...overview, anomalies: { ...overview.anomalies, no_stored_pricing: 2, pricing_unavailable: 0, ledger_mismatch_deleted: 3 } });
    mount(<PaygHealth onOpen={vi.fn()} />);
    expect(await screen.findByTestId('anomaly-no_stored_pricing')).toHaveAttribute('data-count', '2');
    expect(screen.getByTestId('anomaly-pricing_unavailable')).toHaveAttribute('data-count', '0');
    expect(screen.getByTestId('anomaly-ledger_mismatch_deleted')).toHaveTextContent(/not in the list above/i);
    expect(screen.getByTestId('anomaly-ledger_mismatch_deleted')).toHaveAttribute('data-count', '3');
  });
});

describe('visual-review fixes', () => {
  it('returns focus to the button that opened the incident dialog', async () => {
    api.incidents.mockResolvedValue(queue([incident()]));
    mount(<PaygIncidents />);
    const opener = await screen.findByRole('button', { name: 'Acknowledge' });
    opener.focus();
    fireEvent.click(opener);
    await screen.findByTestId('incident-reason');
    fireEvent.keyDown(screen.getByTestId('incident-reason'), { key: 'Escape' });
    await waitFor(() => expect(screen.queryByTestId('incident-reason')).toBeNull());
    await waitFor(() => expect(document.activeElement).toBe(opener));
  });
  it('labels every restaurant cell for the stacked mobile layout', async () => {
    api.restaurants.mockResolvedValue(page([row()]));
    mount(<PaygRestaurants />);
    const rowEl = await screen.findByTestId('payg-row');
    const labels = Array.from(rowEl.querySelectorAll('td')).map((td) => td.getAttribute('data-label'));
    expect(labels).toEqual(['Restaurant', 'Trial', 'Wallet', 'Commission', 'Commercial access', 'Incident', 'Needs attention']);
  });
});
