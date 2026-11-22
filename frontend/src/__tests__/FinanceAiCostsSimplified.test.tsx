// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { FinanceCosts, hasAiActivity } from '../features/superadmin/finance/FinanceCosts';
import { FinancePage } from '../features/superadmin/pages/FinancePage';
import { adminAiApi } from '../features/superadmin/ai/api/adminAiApi';

vi.mock('../features/superadmin/ai/api/adminAiApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/superadmin/ai/api/adminAiApi')>();
  return { ...actual, adminAiApi: { getOverview: vi.fn(), getBusinesses: vi.fn(), getDiagnostics: vi.fn(), getBusinessUsage: vi.fn(), getModels: vi.fn() } };
});
const api = vi.mocked(adminAiApi);

const money = (amount: string, currency: 'PKR' | 'USD', minor: number) => ({ amount, currency, display_minor: minor });
const zeroSummary = { usd: money('0', 'USD', 0), pkr: money('0', 'PKR', 0), pkr_unconverted_call_count: 0 };

const overview = (calls: number) => ({
  period: { start: '2026-11-01T00:00:00Z', end: '2026-12-01T00:00:00Z', semantics: '[start,end)' },
  calls: { total: calls, successful: calls, failed: 0, fallbacks: 0, incomplete_metering: 0 },
  tokens: { input: 0, output: 0, thinking: 0, cached: 0, audio: 0 },
  internal_provider_cost: { usd: money('0', 'USD', 0), pkr: money('0', 'PKR', 0) },
  provider_costs: { total: zeroSummary, managed: zeroSummary, byok: zeroSummary, unclassified: zeroSummary, calculated_call_count: 0, unresolved_call_count: 0 },
  unresolved_cost_calls: 0,
  latency_ms: { p50: null, p95: null },
});

const row = (id: string, name: string, calls: number, over: Record<string, unknown> = {}) => ({
  id, name, type: 'restaurant', ai_enabled: true, provider_mode: 'managed', effective_model: 'm', model_inheritance: 'global' as const,
  calls, success_rate: calls ? 100 : 0, tokens: calls * 10, provider_cost: null,
  provider_costs: { total: zeroSummary, managed: zeroSummary, byok: zeroSummary, unclassified: zeroSummary },
  pkr_unconverted_call_count: 0, unresolved_cost_calls: 0, last_activity: calls ? '2026-11-10T10:00:00Z' : null, health: 'healthy', credential_configured: true, ...over,
});
const page = (rows: unknown[], current = 1, last = 1) => ({ data: rows, meta: { current_page: current, last_page: last, per_page: 15, total: rows.length } });

describe('AI Costs destination', () => {
  let container: HTMLDivElement;
  let root: Root;

  beforeEach(() => {
    vi.clearAllMocks();
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    api.getOverview.mockResolvedValue(overview(0) as never);
    api.getBusinesses.mockResolvedValue(page([]) as never);
    api.getDiagnostics.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 10, total: 0 } } as never);
  });
  afterEach(async () => {
    await act(async () => { root.unmount(); });
    container.remove();
  });

  const settle = async () => { for (let i = 0; i < 14; i++) await act(async () => { await new Promise((r) => setTimeout(r, 30)); }); };
  const mount = async (url = '/admin/finance?section=ai-costs', element = <FinancePage />) => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
    await act(async () => {
      root.render(<QueryClientProvider client={client}><MemoryRouter initialEntries={[url]}><Routes><Route path="/admin/finance" element={element} /></Routes></MemoryRouter></QueryClientProvider>);
    });
    await settle();
  };
  const click = async (el: Element | null | undefined) => { await act(async () => { (el as HTMLElement).click(); }); await settle(); };

  it('shows no success rate or latency placeholder when there were no calls', async () => {
    await mount();
    const line = container.querySelector('[data-testid="usage-line"]')?.textContent ?? '';
    expect(line).toBe('No AI calls in this period.');
    expect(container.textContent).not.toContain('Success Rate');
    expect(container.textContent).not.toContain('100%');
    expect(container.textContent).not.toContain('Latency');
    expect(container.textContent).toContain('No calls to calculate'); // not "all calls calculated"
  });

  it('shows success rate and latency once there are calls and a latency exists', async () => {
    api.getOverview.mockResolvedValue({ ...overview(10), calls: { total: 10, successful: 9, failed: 1, fallbacks: 0, incomplete_metering: 0 }, latency_ms: { p50: 300, p95: 700 } } as never);
    await mount();
    const line = container.querySelector('[data-testid="usage-line"]')?.textContent ?? '';
    expect(line).toContain('10 calls');
    expect(line).toContain('success 90%');
    expect(line).toContain('latency p50 / p95 300 / 700 ms');
  });

  it('lists only restaurants with activity by default and reveals idle ones with the toggle', async () => {
    api.getBusinesses.mockResolvedValue(page([
      row('a', 'Busy Grill', 40),
      row('b', 'Quiet Cafe', 0),
      row('c', 'Unpriced Bistro', 2, { unresolved_cost_calls: 2 }),
      row('d', 'Idle Diner', 0),
    ]) as never);
    await mount();
    const names = () => Array.from(container.querySelectorAll('tbody tr')).map((r) => r.textContent ?? '');
    expect(names().some((t) => t.includes('Busy Grill'))).toBe(true);
    expect(names().some((t) => t.includes('Unpriced Bistro'))).toBe(true);
    expect(names().some((t) => t.includes('Quiet Cafe'))).toBe(false);
    expect(container.querySelector('[data-testid="idle-hidden-note"]')?.textContent).toContain('2 restaurants with no AI activity in this period are hidden on this page');

    await click(container.querySelector('[data-testid="show-idle"]'));
    expect(names().some((t) => t.includes('Quiet Cafe'))).toBe(true);
    expect(names().some((t) => t.includes('Idle Diner'))).toBe(true);
    expect(container.querySelector('[data-testid="idle-hidden-note"]')).toBeNull();
    // Toggling reads the same server page: no extra request is made for it.
    expect(api.getBusinesses).toHaveBeenCalledTimes(1);
  });

  it('says plainly when nobody had activity (busiest-first page one) instead of a table of zeros', async () => {
    api.getBusinesses.mockResolvedValue(page([row('b', 'Quiet Cafe', 0), row('d', 'Idle Diner', 0)]) as never);
    await mount();
    expect(container.querySelector('[data-testid="costs-empty"]')?.textContent).toBe('No restaurant had AI activity in this period.');
    expect(container.querySelector('[data-testid="idle-hidden-note"]')).not.toBeNull();
  });

  it('keeps server-side sorting, search and pagination parameters', async () => {
    api.getBusinesses.mockResolvedValue(page([row('a', 'Busy Grill', 40)], 1, 3) as never);
    await mount();
    expect(api.getBusinesses).toHaveBeenLastCalledWith(expect.objectContaining({ sort: 'calls', direction: 'desc', page: 1, per_page: 15 }));
    const next = Array.from(container.querySelectorAll('button')).find((b) => b.textContent === 'Next');
    await click(next);
    expect(api.getBusinesses).toHaveBeenLastCalledWith(expect.objectContaining({ page: 2 }));
    const sort = container.querySelector('select[aria-label="Sort by cost metric"]') as HTMLSelectElement;
    await act(async () => {
      sort.value = 'managed_cost';
      sort.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await settle();
    expect(api.getBusinesses).toHaveBeenLastCalledWith(expect.objectContaining({ sort: 'managed_cost', page: 1 }));
  });

  it('separates OrderPilot expense from customer-key usage in the table and never merges them', async () => {
    api.getBusinesses.mockResolvedValue(page([row('a', 'Key Owner', 20, {
      provider_mode: 'business_api',
      provider_costs: { total: zeroSummary, managed: zeroSummary, byok: { usd: money('1', 'USD', 100), pkr: money('280', 'PKR', 28000), pkr_unconverted_call_count: 0 }, unclassified: zeroSummary },
    })]) as never);
    await mount();
    const headers = Array.from(container.querySelectorAll('thead th')).map((h) => h.textContent);
    expect(headers).toContain('OrderPilot expense (managed)');
    expect(headers).toContain('Customer-key usage');
    expect(headers).not.toContain('Total Metered Cost');
    const cells = Array.from(container.querySelectorAll('tbody tr:first-child td')).map((c) => c.textContent ?? '');
    expect(cells[1]).toContain('0.00'); // managed
    expect(cells[2]).toContain('280.00'); // customer-key
  });

  it('points to AI Monitoring for diagnostics', async () => {
    await mount();
    const link = container.querySelector('[data-testid="ai-monitoring-link"]');
    expect(link?.getAttribute('href')).toBe('/admin/ai-monitoring');
    expect(container.textContent).toContain('provider expense accounting');
  });

  it('keeps the old ?section=costs link working (redirected) with its period', async () => {
    await mount('/admin/finance?section=costs&period=previous');
    expect(container.querySelector('[data-testid="finance-section-ai-costs"]')).not.toBeNull();
    expect(container.textContent).toContain('Previous Month');
    expect(api.getOverview).toHaveBeenCalled();
  });

  it('shows a concise detail view: three figures, one-line empty state, no historical-mode banner', async () => {
    api.getBusinesses.mockResolvedValue(page([row('a', 'Busy Grill', 40)]) as never);
    await mount();
    await click(container.querySelector('tbody tr'));
    const body = document.body;
    expect(body.querySelector('[data-testid="cost-detail-figures"]')?.textContent).toContain('OrderPilot expense');
    expect(body.querySelector('[data-testid="cost-detail-figures"]')?.textContent).toContain('Customer-key usage');
    expect(body.querySelector('[data-testid="cost-detail-no-calls"]')?.textContent).toBe('No calls in this period.');
    expect(body.textContent).not.toContain('Historical Mode Truth');
    expect(body.textContent).toContain('not today');
  });

  it('classifies activity from calls or uncalculated calls only', () => {
    expect(hasAiActivity({ calls: 0, unresolved_cost_calls: 0 })).toBe(false);
    expect(hasAiActivity({ calls: 1, unresolved_cost_calls: 0 })).toBe(true);
    expect(hasAiActivity({ calls: 0, unresolved_cost_calls: 2 })).toBe(true);
  });

  it('renders on its own outside the page shell', async () => {
    await mount('/admin/finance', <FinanceCosts />);
    expect(container.textContent).toContain('AI Costs');
  });
});
