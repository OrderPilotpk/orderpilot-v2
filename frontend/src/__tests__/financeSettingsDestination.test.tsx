// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, useLocation } from 'react-router-dom';
import { FinanceSettings } from '../features/superadmin/finance/FinanceSettings';

const admin = vi.hoisted(() => ({
  paygPricing: vi.fn(), receivingAccounts: vi.fn(), setupPolicy: vi.fn(), setupAudit: vi.fn(),
  createReceivingAccount: vi.fn(), updateReceivingAccount: vi.fn(), updatePaygPricing: vi.fn(), updateSetupPolicy: vi.fn(),
}));
const prepaid = vi.hoisted(() => ({ config: vi.fn(), catalog: vi.fn(), whatsappRates: vi.fn() }));
vi.mock('../features/superadmin/api/commercialBillingAdminApi', async (importOriginal) => ({ ...(await importOriginal<object>()), commercialBillingAdminApi: admin }));
vi.mock('../features/superadmin/api/prepaidAdminApi', async (importOriginal) => ({ ...(await importOriginal<object>()), prepaidAdminApi: prepaid }));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));

const terms = (over: Record<string, unknown> = {}) => ({
  version: 1, commission_basis_points: 500, commission_percent: '5', max_fee_minor: 10_000, minimum_topup_minor: 50_000,
  eligible_value_components: ['items', 'delivery'], effective_from: '2026-11-18T18:34:00Z', ...over,
});
const pricingView = {
  prepaid_billing_enabled: true, current: terms(), scheduled: null,
  history: [
    { id: 'v1', ...terms(), status: 'current', reason: 'test' },
    { id: null, ...terms({ version: 0, commission_basis_points: 300, commission_percent: '3', max_fee_minor: 7_500, effective_from: null }), status: 'superseded', reason: 'Approved launch defaults' },
  ],
  limits: { max_fee_minor: [1, 100_000_000], minimum_topup_minor: [100, 100_000_000] }, fixed_rules: { trial_commission_basis_points: 0 },
};
const policy = {
  pricing_template: { configured: true, rate_percent: '12.00%', rate_basis_points: 1200, billable_sources: ['whatsapp_ai'], eligible_components: ['items'], discount_treatment: 'before_discount' },
  billing_schedule: { frequency: 'weekly', week_start: 'monday', semantics: 'business_local_closed_week', editable: false },
  payment_terms_days: 7, pdf_generation_enabled: false,
  automatic_reminders: { enabled: true, schedule: { bill_ready: true, pre_due_days: 2, due_date: true, overdue_days: [3, 7] }, editable_cadence: false },
};
const config = {
  items: [
    { key: 'COMMERCIAL_ACCESS_LIFECYCLE_MODE', label: 'Commercial access lifecycle', kind: 'setting', value: 'off', state: 'value', note: 'off = nothing recorded or restricted.' },
    { key: 'META_BILLING_CAPTURE_ENABLED', label: 'Capture Meta billing facts from status webhooks', kind: 'switch', value: false, state: 'off', note: '' },
  ],
  facts: { addon_catalog_versions: 0, addon_catalog_versions_approved: 0, addon_skus_sellable_now: 0, meta_pass_through: 'not_implemented', automatic_addon_renewal: 'not_implemented' }, notes: [],
};
const account = (id: string, method: string, active: boolean) => ({ id, method, label: id, provider_name: null, account_title: 'OrderPilot', account_number: '1', iban: null, raast_id: null, instructions: null, is_active: active, display_order: 1, created_at: '', updated_at: '' });

function LocationProbe() { const l = useLocation(); return <output data-testid="loc">{l.pathname}{l.search}</output>; }
function mount(entry = '/admin/finance?section=settings') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  return render(<QueryClientProvider client={client}><MemoryRouter initialEntries={[entry]}><FinanceSettings /><LocationProbe /></MemoryRouter></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  admin.paygPricing.mockResolvedValue(pricingView);
  admin.receivingAccounts.mockResolvedValue([account('a1', 'bank_transfer', true), account('a2', 'easypaisa', false), account('a3', 'jazzcash', true)]);
  admin.setupPolicy.mockResolvedValue(policy);
  admin.setupAudit.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 } });
  prepaid.config.mockResolvedValue(config);
  prepaid.catalog.mockResolvedValue({ addon_purchases_enabled: false, features: [], skus: [], versions: [] });
  prepaid.whatsappRates.mockResolvedValue([]);
});
afterEach(cleanup);

describe('Finance Settings destination', () => {
  it('opens on Commission Pricing by default, with current terms first, then new terms, then history', async () => {
    mount();
    const now = await screen.findByTestId('payg-terms-now');
    expect(within(now).getByTestId('payg-current-commission').textContent).toBe('5%');
    expect(within(now).getByTestId('payg-current-cap').textContent).toBe('PKR 100');
    const change = screen.getByTestId('payg-terms-change');
    const history = screen.getByTestId('payg-terms-history');
    expect(now.compareDocumentPosition(change) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(change.compareDocumentPosition(history) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(screen.getByTestId('settings-section-pricing')).toBeTruthy();
    expect(screen.getAllByTestId('payg-history-row')).toHaveLength(2);
    // Restaurant-specific terms (e.g. an agreed 5% / Rs.100 cap) are never overwritten by a platform change.
    expect(screen.getByTestId('payg-override-note').textContent).toMatch(/restaurant&apos;s profile|restaurant's profile/);
    expect(screen.getByTestId('payg-override-note').textContent).toMatch(/never overwrites/);
    expect(screen.getByTestId('settings-account-limits-pointer')).toBeTruthy();
  });

  it('shows before/after and the effective time prominently, and still needs a reason before saving', async () => {
    mount();
    await screen.findByTestId('payg-terms-change');
    expect(screen.getByText('Takes effect')).toBeTruthy();
    fireEvent.change(screen.getByLabelText('New commission percent'), { target: { value: '4' } });
    const save = screen.getByText('Save as a new version').closest('button') as HTMLButtonElement;
    expect(save.disabled).toBe(true); // no reason yet
    fireEvent.change(screen.getByLabelText('Reason for this change'), { target: { value: 'Raise to 4 percent' } });
    expect(save.disabled).toBe(false);
    fireEvent.click(save);
    await waitFor(() => expect(admin.updatePaygPricing).toHaveBeenCalledWith(expect.objectContaining({ commission_basis_points: 400, reason: 'Raise to 4 percent' })));
  });

  it('switches sections through the s parameter and falls back to pricing for an unknown value', async () => {
    mount('/admin/finance?section=settings&s=nonsense');
    expect(await screen.findByTestId('settings-section-pricing')).toBeTruthy();
    fireEvent.click(screen.getByTestId('settings-nav-funding'));
    expect(await screen.findByTestId('settings-section-funding')).toBeTruthy();
    expect(screen.getByTestId('loc').textContent).toBe('/admin/finance?section=settings&s=funding');
    fireEvent.change(screen.getByTestId('settings-select'), { target: { value: 'access' } });
    expect(await screen.findByTestId('settings-section-access')).toBeTruthy();
    expect(screen.getByTestId('loc').textContent).toContain('s=access');
    expect(screen.getByTestId('settings-nav-access').getAttribute('aria-current')).toBe('page');
  });

  it('Wallet Funding shows the minimum top-up read-only, the offered methods and the receiving-account editor', async () => {
    mount('/admin/finance?section=settings&s=funding');
    expect(await screen.findByTestId('funding-minimum-value')).toHaveProperty('textContent', 'PKR 500');
    expect(screen.getByTestId('funding-to-pricing').getAttribute('href')).toBe('/admin/finance?section=settings&s=pricing');
    const methods = await screen.findByTestId('funding-methods-list');
    expect(methods.textContent).toContain('Bank transfer');
    expect(methods.textContent).toContain('JazzCash');
    expect(methods.textContent).not.toContain('Easypaisa'); // its only account is disabled
    expect(await screen.findByTestId('add-receiving-account-btn')).toBeTruthy();
    expect(screen.queryByLabelText('New minimum top-up')).toBeNull(); // editing stays in the one audited pricing version
  });

  it('Wallet Funding says so when no receiving account is active', async () => {
    admin.receivingAccounts.mockResolvedValue([account('a2', 'easypaisa', false)]);
    mount('/admin/finance?section=settings&s=funding');
    expect((await screen.findByTestId('funding-methods-none')).textContent).toMatch(/cannot start a top-up/);
  });

  it('Access & Features shows the access policy and the add-on catalog without technical names', async () => {
    mount('/admin/finance?section=settings&s=access');
    const item = await screen.findByTestId('access-policy-item');
    expect(item.textContent).toContain('Commercial access lifecycle');
    expect(await screen.findByTestId('catalog-empty')).toBeTruthy();
    expect(document.body.textContent).not.toMatch(/COMMERCIAL_[A-Z_]+|META_[A-Z_]+/);
  });

  it('Advanced & Legacy holds the weekly policy editor, the rate card, collapsed technical names and the policy history', async () => {
    mount('/admin/finance?section=settings&s=advanced');
    expect(await screen.findByTestId('finance-setup-container')).toBeTruthy();
    expect((document.querySelector('#default-fee-rate') as HTMLInputElement).value).toBe('12.00');
    expect(await screen.findByTestId('rates-empty')).toBeTruthy();
    expect(screen.getByTestId('finance-setup-audit-section')).toBeTruthy();
    const details = screen.getByTestId('technical-details') as HTMLDetailsElement;
    expect(details.open).toBe(false);
    expect(details.textContent).toContain('META_BILLING_CAPTURE_ENABLED');
    // Environment-style names appear only inside the collapsed technical block.
    const outside = (document.body.textContent ?? '').replace(details.textContent ?? '', '');
    expect(outside).not.toMatch(/COMMERCIAL_[A-Z_]+|META_BILLING_[A-Z_]+/);
    expect(screen.queryByTestId('payg-pricing-section')).toBeNull();
  });

  it('shows an error with Retry when the pricing terms cannot be loaded', async () => {
    admin.paygPricing.mockRejectedValue(new Error('down'));
    mount();
    expect(await screen.findByText(/Could not load the PAYG pricing/)).toBeTruthy();
    admin.paygPricing.mockResolvedValue(pricingView);
    fireEvent.click(screen.getByRole('button', { name: 'Retry' }));
    expect(await screen.findByTestId('payg-terms-now')).toBeTruthy();
  });
});
