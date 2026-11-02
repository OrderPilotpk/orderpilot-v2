// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { MonthlyFinanceWorkspace } from '../features/superadmin/finance/MonthlyFinanceWorkspace';
import { subscriptionBillingAdminApi } from '../features/superadmin/api/subscriptionBillingAdminApi';

vi.mock('../features/superadmin/api/subscriptionBillingAdminApi', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../features/superadmin/api/subscriptionBillingAdminApi')>()),
  subscriptionBillingAdminApi: { overview: vi.fn(), businesses: vi.fn(), business: vi.fn(), invoices: vi.fn(), invoice: vi.fn(), plans: vi.fn() },
}));

const api = vi.mocked(subscriptionBillingAdminApi);
const plan = { plan_id: 'plan-1', version_id: 'version-1', version: 2, name: 'Growth', description: 'For growing restaurants', price_minor: 129900, currency: 'PKR', staff_limit: 5, features: { ai: true }, plan_active: true, plan_public: true, effective_from: '2026-01-01T00:00:00Z', effective_until: null };

describe('Monthly SuperAdmin finance workspace', () => {
  let container: HTMLDivElement; let root: Root;
  beforeEach(() => {
    vi.clearAllMocks(); container = document.createElement('div'); document.body.appendChild(container); root = createRoot(container);
    api.overview.mockResolvedValue({ subscriptions_by_status: { trialing: 2, active: 3, grace_period: 1, suspended: 1 }, effective_monthly_businesses: 7, current_subscriptions: 7, outstanding_receivables: [{ currency: 'PKR', outstanding_minor: 129900, invoice_count: 1 }], unpaid_invoices: 1, pending_verification_payments: 2, suspended_subscriptions: 1 });
    api.plans.mockResolvedValue([plan]);
    api.businesses.mockResolvedValue({ data: [{ id: 'sub-1', status: 'active', plan, trial_started_at: null, trial_ends_at: null, current_period_start: '2026-10-01T00:00:00Z', current_period_end: '2026-11-01T00:00:00Z', grace_ends_at: null, cancel_at_period_end: false, business: { id: 'business-1', name: 'Monthly Cafe', slug: 'monthly-cafe' }, amount_due_minor: 129900 }], meta: { current_page: 1, last_page: 2, per_page: 15, total: 16 } });
    api.business.mockResolvedValue({ business: { id: 'business-1', name: 'Monthly Cafe', slug: 'monthly-cafe' }, billing_model: 'pay_per_order', subscription: { id: 'sub-1', status: 'active', plan, trial_started_at: null, trial_ends_at: null, current_period_start: '2026-10-01T00:00:00Z', current_period_end: '2026-11-01T00:00:00Z', grace_ends_at: null, cancel_at_period_end: false, business: { id: 'business-1', name: 'Monthly Cafe', slug: 'monthly-cafe' }, amount_due_minor: 129900 }, pending_verification_payments: 0, outstanding_balances: [{ currency: 'PKR', outstanding_minor: 129900 }] });
    api.invoices.mockResolvedValue({ data: [{ id: 'invoice-1', invoice_number: 'SUB-001', subscription_id: 'sub-1', plan_version_id: 'version-1', period_start: '2026-10-01T00:00:00Z', period_end: '2026-11-01T00:00:00Z', amount_minor: 129900, adjustments_minor: 0, final_payable_minor: 129900, settled_minor: 0, outstanding_minor: 129900, currency: 'PKR', invoice_status: 'finalized', collection_status: 'unpaid', issued_at: '2026-10-01T00:00:00Z', due_at: '2026-10-05T00:00:00Z', finalized_at: '2026-10-01T00:00:00Z', plan_snapshot: { version: 2, price_minor: 129900, currency: 'PKR' } }], meta: { current_page: 1, last_page: 1, per_page: 10, total: 1 } });
    api.invoice.mockResolvedValue({ id: 'invoice-1', invoice_number: 'SUB-001', subscription_id: 'sub-1', plan_version_id: 'version-1', period_start: '2026-10-01T00:00:00Z', period_end: '2026-11-01T00:00:00Z', amount_minor: 129900, adjustments_minor: 0, final_payable_minor: 129900, settled_minor: 0, outstanding_minor: 129900, currency: 'PKR', invoice_status: 'finalized', collection_status: 'unpaid', issued_at: null, due_at: null, finalized_at: null, plan_snapshot: { version: 2, price_minor: 129900, currency: 'PKR', features: { ai: true } } });
  });
  afterEach(() => { act(() => root.unmount()); container.remove(); });
  const render = async (url: string) => { await act(async () => { root.render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter initialEntries={[url]}><Routes><Route path="/admin/finance" element={<MonthlyFinanceWorkspace />} /></Routes></MemoryRouter></QueryClientProvider>); }); for (let i = 0; i < 4; i++) await act(async () => { await new Promise(resolve => setTimeout(resolve, 10)); }); };

  it('renders monthly KPIs from server fields without PPO metrics', async () => { await render('/admin/finance?section=monthly&sub_tab=overview'); expect(document.body.textContent).toContain('Effective Monthly businesses'); expect(document.body.textContent).toContain('PKR 1,299'); expect(document.body.textContent).toContain('Outstanding subscription receivables'); expect(document.body.textContent).not.toContain('Billable Sales'); });
  it('uses namespaced subscription filters and pagination', async () => { await render('/admin/finance?section=monthly&sub_tab=restaurants&sub_status=active&sub_page=2'); expect(api.businesses).toHaveBeenCalledWith(expect.objectContaining({ status: 'active', page: 2 })); expect(document.body.textContent).toContain('Monthly Cafe'); expect(document.body.textContent).toContain('PKR 1,299'); });
  it('shows effective PPO model as a historical subscription record and reads scoped invoices', async () => { await render('/admin/finance?section=monthly&sub_tab=restaurants&sub_business_id=business-1'); expect(api.business).toHaveBeenCalledWith('business-1'); expect(api.invoices).toHaveBeenCalledWith('business-1', expect.anything()); expect(document.body.textContent).toContain('Pay Per Order'); expect(document.body.textContent).toContain('historical record'); expect(document.body.textContent).toContain('SUB-001'); });
  it('keeps plan catalog read-only', async () => { await render('/admin/finance?section=monthly&sub_tab=plans'); expect(document.body.textContent).toContain('Growth'); expect(document.body.textContent).toContain('v2'); expect(document.body.textContent).not.toContain('Edit Plan'); });
});
