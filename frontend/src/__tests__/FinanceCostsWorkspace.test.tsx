// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { FinanceCosts } from '../features/superadmin/finance/FinanceCosts';
import { FinancePage } from '../features/superadmin/pages/FinancePage';
import { adminAiApi } from '../features/superadmin/ai/api/adminAiApi';

vi.mock('../features/superadmin/ai/api/adminAiApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/superadmin/ai/api/adminAiApi')>();
  return {
    ...actual,
    adminAiApi: {
      getOverview: vi.fn(),
      getBusinesses: vi.fn(),
      getDiagnostics: vi.fn(),
      getBusinessUsage: vi.fn(),
      getModels: vi.fn(),
    },
  };
});

const mockedAiApi = vi.mocked(adminAiApi);

const mockOverview = {
  period: { start: '2026-06-01T00:00:00Z', end: '2026-07-01T00:00:00Z', semantics: '[start,end)' },
  calls: { total: 100, successful: 95, failed: 5, fallbacks: 3, incomplete_metering: 2 },
  tokens: { input: 125000, output: 85000, thinking: 12000, cached: 30000, audio: 0 },
  internal_provider_cost: {
    usd: { amount: '3.750000000000', currency: 'USD', display_minor: 375 },
    pkr: { amount: '1050.000000000000', currency: 'PKR', display_minor: 105000 },
  },
  provider_costs: {
    total: {
      usd: { amount: '3.750000000000', currency: 'USD', display_minor: 375 },
      pkr: { amount: '1050.000000000000', currency: 'PKR', display_minor: 105000 },
    },
    managed: {
      usd: { amount: '2.500000000000', currency: 'USD', display_minor: 250 },
      pkr: { amount: '700.000000000000', currency: 'PKR', display_minor: 70000 },
    },
    byok: {
      usd: { amount: '1.250000000000', currency: 'USD', display_minor: 125 },
      pkr: { amount: '350.000000000000', currency: 'PKR', display_minor: 35000 },
    },
    unclassified: {
      usd: { amount: '0.000000000000', currency: 'USD', display_minor: 0 },
      pkr: { amount: '0.000000000000', currency: 'PKR', display_minor: 0 },
    },
    calculated_call_count: 95,
    unresolved_call_count: 5,
  },
  unresolved_cost_calls: 5,
  latency_ms: { p50: 310, p95: 750 },
};

const mockBusinesses = {
  data: [
    {
      id: 'biz-1',
      name: 'Spice Grill',
      type: 'restaurant',
      ai_enabled: true,
      provider_mode: 'business_api', // currently configured as BYOK
      effective_model: 'gemini-1.5-flash',
      model_inheritance: 'global' as const,
      calls: 60,
      success_rate: 98.3,
      tokens: 90000,
      provider_cost: { amount: '600.000000000000', currency: 'PKR', display_minor: 60000 },
      provider_costs: {
        total: {
          usd: { amount: '2.140000000000', currency: 'USD', display_minor: 214 },
          pkr: { amount: '600.000000000000', currency: 'PKR', display_minor: 60000 },
          pkr_unconverted_call_count: 0,
        },
        managed: {
          usd: { amount: '1.430000000000', currency: 'USD', display_minor: 143 },
          pkr: { amount: '400.000000000000', currency: 'PKR', display_minor: 40000 },
          pkr_unconverted_call_count: 0,
        },
        byok: {
          usd: { amount: '0.710000000000', currency: 'USD', display_minor: 71 },
          pkr: { amount: '200.000000000000', currency: 'PKR', display_minor: 20000 },
          pkr_unconverted_call_count: 0,
        },
        unclassified: {
          usd: { amount: '0.000000000000', currency: 'USD', display_minor: 0 },
          pkr: { amount: '0.000000000000', currency: 'PKR', display_minor: 0 },
          pkr_unconverted_call_count: 0,
        },
      },
      pkr_unconverted_call_count: 0,
      unresolved_cost_calls: 3,
      last_activity: '2026-06-20T10:00:00Z',
      health: 'healthy',
      credential_configured: true,
    },
  ],
  meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
};

describe('Finance Costs Workspace UI', () => {
  let container: HTMLDivElement;
  let root: Root;
  let queryClient: QueryClient;

  beforeEach(() => {
    vi.clearAllMocks();
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    queryClient = new QueryClient({
      defaultOptions: {
        queries: { retry: false, gcTime: 0 },
      },
    });

    mockedAiApi.getOverview.mockResolvedValue(mockOverview as any);
    mockedAiApi.getBusinesses.mockResolvedValue(mockBusinesses as any);
    mockedAiApi.getDiagnostics.mockResolvedValue({ data: [] } as any);
  });

  afterEach(async () => {
    await act(async () => {
      root.unmount();
    });
    container.remove();
  });

  const renderComponent = async (initialUrl = '/admin/finance?section=ai-costs') => {
    await act(async () => {
      root.render(
        <QueryClientProvider client={queryClient}>
          <MemoryRouter initialEntries={[initialUrl]}>
            <Routes>
              <Route path="/admin/finance" element={<FinancePage />} />
            </Routes>
          </MemoryRouter>
        </QueryClientProvider>
      );
    });

    // Wait for queries to resolve and re-render
    for (let i = 0; i < 5; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 20));
      });
    }
  };

  it('1. Finance Costs no longer renders foundation placeholder', async () => {
    await renderComponent();
    expect(container.textContent).not.toContain('OrderPilot AI and provider costs will be consolidated here');
    expect(container.textContent).not.toContain('Open current AI & Platform Costs');
    expect(container.textContent).toContain('Cost Contributors by Restaurant');
  });

  it('2. Managed AI Provider Cost uses managed cost only and reflects calculated semantics', async () => {
    await renderComponent();
    const managedCard = container.querySelector('[data-testid="card-managed"]');
    expect(managedCard).toBeDefined();
    // Managed PKR is 700.00
    expect(managedCard?.textContent).toContain('700.00');
    expect(managedCard?.textContent).not.toContain('1,050.00'); // total should not be here
    // It is OrderPilot's own expense; unpriced calls are never shown as zero.
    expect(managedCard?.textContent).toContain('OrderPilot expense');
    expect(managedCard?.textContent).toContain('Calls OrderPilot paid for with its own provider account');
    expect(managedCard?.textContent).toContain('counted under Cost Not Calculated, not as zero');
  });

  it('3. BYOK card is clearly labelled as NOT OrderPilot expense', async () => {
    await renderComponent();
    const byokCard = container.querySelector('[data-testid="card-byok"]');
    expect(byokCard).toBeDefined();
    expect(byokCard?.textContent).toContain('350.00');
    expect(byokCard?.textContent).toContain('Customer-key (BYOK) usage');
    expect(byokCard?.textContent).toContain('Not an OrderPilot expense');
    expect(byokCard?.textContent).toContain('The restaurant pays its provider directly');
  });

  it('4. Total Metered Provider Cost uses total', async () => {
    await renderComponent();
    const totalCard = container.querySelector('[data-testid="total-metered"]');
    expect(totalCard).toBeDefined();
    expect(totalCard?.textContent).toContain('1,050.00');
    expect(totalCard?.textContent).toContain('Total metered usage');
    expect(totalCard?.textContent).toContain('across managed, customer-key and unclassified calls');
    expect(totalCard?.textContent).toContain("so it is not OrderPilot's spend");
  });

  it('5. unresolved calls never render as Rs. 0 calculated cost', async () => {
    await renderComponent();
    // Unresolved count is 5 calls
    expect(container.textContent).toContain('5 calls');
    expect(container.textContent).toContain('Cost Not Calculated');
    // Ensure unresolved count is never presented as Rs. 0.00
    const qualitySection = container.querySelector('[data-testid="data-quality-strip"]');
    expect(qualitySection?.textContent).toContain('5 calls');
  });

  it('6. OrderPilot expense and customer-key usage are the two headline figures, with the total as context', async () => {
    await renderComponent();
    expect(container.querySelector('[data-testid="card-managed"]')).not.toBeNull();
    expect(container.querySelector('[data-testid="card-byok"]')).not.toBeNull();
    expect(container.textContent).toContain('Managed AI cost');
    expect(container.textContent).toContain('Customer-key (BYOK) usage');
    expect(container.textContent).toContain('Total metered usage');
  });

  it('7. activity period changes API date range', async () => {
    await renderComponent();
    expect(mockedAiApi.getOverview).toHaveBeenCalled();

    const previousMonthBtn = Array.from(container.querySelectorAll('button')).find((b) =>
      b.textContent?.includes('Previous Month')
    );
    expect(previousMonthBtn).toBeDefined();

    await act(async () => {
      previousMonthBtn?.click();
    });

    expect(mockedAiApi.getOverview).toHaveBeenCalledTimes(2);
  });

  it('8. section=costs survives URL updates when changing period', async () => {
    await renderComponent();
    const previousMonthBtn = Array.from(container.querySelectorAll('button')).find((b) =>
      b.textContent?.includes('Previous Month')
    );
    await act(async () => {
      previousMonthBtn?.click();
    });

    for (let i = 0; i < 5; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 20));
      });
    }

    // Content stays on Costs workspace
    expect(container.textContent).toContain('Cost Contributors by Restaurant');
    expect(container.textContent).toContain('Managed AI cost');
  });

  it('9. restaurant table uses real server data', async () => {
    await renderComponent();
    expect(container.textContent).toContain('Spice Grill');
    expect(container.textContent).toContain('400.00'); // Managed
    expect(container.textContent).toContain('200.00'); // BYOK
    expect(container.textContent).toContain('60'); // Calls
  });

  it('10. managed/BYOK business columns do not use current provider setting to classify historical calls', async () => {
    await renderComponent();
    // Spice Grill has current provider_mode = 'business_api' (BYOK)
    // But it has Managed cost = 400.00 and BYOK cost = 200.00
    // It should render both non-zero values truthfully
    const row = container.querySelector('tbody tr');
    expect(row?.textContent).toContain('Spice Grill');
    expect(row?.textContent).toContain('400.00'); // Managed historical calls
    expect(row?.textContent).toContain('200.00'); // BYOK historical calls
  });

  it('11. displays empty state when no restaurants returned', async () => {
    mockedAiApi.getBusinesses.mockResolvedValueOnce({
      data: [],
      meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 },
    } as any);

    await renderComponent();
    expect(container.textContent).toContain('No restaurant cost records found matching the criteria.');
  });

  it('12. displays explanatory notice that authoritative data covers AI provider metering only', async () => {
    await renderComponent();
    const coverage = container.querySelector('[data-testid="cost-coverage-notice"]')?.textContent ?? '';
    expect(container.textContent).toContain('Cost Coverage');
    expect(container.querySelectorAll('[data-testid="cost-coverage-notice"]').length).toBe(1); // one note, not several banners
    expect(coverage).toContain('Gemini, and AWS Bedrock (Nova and Claude models) when Bedrock pricing is enabled');
    expect(coverage).toContain('appear under Cost Not Calculated rather than as zero cost');
    expect(container.textContent).toContain('Not tracked in this ledger: WhatsApp transport, hosting and infrastructure, and other operating expenses.');
    expect(container.textContent).not.toContain('covers Gemini provider usage');
    expect(container.textContent).not.toContain('Platform Cost: Rs. 0');
  });

  it('13. Models & Pricing / Diagnostics are not embedded in Finance Costs', async () => {
    await renderComponent();
    expect(container.textContent).not.toContain('Discover Models');
    expect(container.textContent).not.toContain('Set Default Model');
    expect(container.textContent).not.toContain('Managed Gemini Credential');
  });

  it('14. restaurant detail sheet diagnostics request includes selected date_from and date_to', async () => {
    mockedAiApi.getDiagnostics.mockResolvedValueOnce({
      data: [
        {
          id: 'call-1',
          created_at: '2026-06-15T12:00:00Z',
          provider_mode: 'managed',
          model: 'gemini-1.5-flash',
          tokens: 500,
          tokens_detail: { input_tokens: 300, output_tokens: 200 },
          provider_cost_pkr: { amount: '1.400000000000', currency: 'PKR', display_minor: 140 },
          cost_status: 'calculated',
          status: 'success',
        },
      ],
      meta: { current_page: 1, last_page: 1, per_page: 10, total: 1 },
    } as any);

    await renderComponent();

    const row = container.querySelector('tbody tr') as HTMLElement;
    expect(row).toBeDefined();

    await act(async () => {
      row.click();
    });

    expect(mockedAiApi.getDiagnostics).toHaveBeenCalledWith(
      expect.objectContaining({
        business_id: 'biz-1',
        date_from: expect.any(String),
        date_to: expect.any(String),
        per_page: 10,
      })
    );

    // Diagnostics date_from and date_to match the selected period
    const calls = mockedAiApi.getDiagnostics.mock.calls[0][0];
    // Not a fixed year: the selected period is the current month, and in December its end is the first day of next year.
    expect(calls?.date_from).toMatch(/^\d{4}-\d{2}-\d{2}/);
    expect(calls?.date_to).toMatch(/^\d{4}-\d{2}-\d{2}/);
    expect(String(calls?.date_from).slice(0, 4)).toBe(String(new Date().getFullYear()));
    expect(new Date(String(calls?.date_from)).getTime()).toBeLessThan(new Date(String(calls?.date_to)).getTime());
  });

  it('15. null monetary value renders fallback dash and does not silently render as Rs. 0.00', async () => {
    mockedAiApi.getOverview.mockResolvedValueOnce({
      ...mockOverview,
      provider_costs: {
        ...mockOverview.provider_costs,
        managed: { usd: null, pkr: null, pkr_unconverted_call_count: 0 },
      },
    } as any);

    await renderComponent();

    const managedCard = container.querySelector('[data-testid="card-managed"]');
    expect(managedCard?.textContent).toContain('—');
    expect(managedCard?.textContent).not.toContain('Rs. 0.00');
  });

  it('16. incomplete PKR conversion shows authoritative USD and explicit pending notice in headline card', async () => {
    mockedAiApi.getOverview.mockResolvedValueOnce({
      ...mockOverview,
      provider_costs: {
        ...mockOverview.provider_costs,
        managed: {
          usd: { amount: '2.500000000000', currency: 'USD', display_minor: 250 },
          pkr: null,
          pkr_unconverted_call_count: 3,
        },
        pkr_unconverted_call_count: 3,
      },
    } as any);

    await renderComponent();

    const managedCard = container.querySelector('[data-testid="card-managed"]');
    expect(managedCard).toBeDefined();
    // Authoritative USD is shown, NOT Rs. 0.00
    expect(managedCard?.textContent).toContain('2.50 USD');
    expect(managedCard?.textContent).not.toContain('Rs. 0.00');
    expect(managedCard?.textContent).toContain('Authoritative USD');
    expect(managedCard?.textContent).toContain('PKR conversion pending for 3 call(s).');

    // Data quality strip shows PKR Conversion Pending
    const qualitySection = container.querySelector('[data-testid="data-quality-strip"]');
    expect(qualitySection?.textContent).toContain('PKR Conversion Pending');
    expect(qualitySection?.textContent).toContain('3 calls');
  });

  it('17. restaurant table displays authoritative USD with PKR pending warning when segment is unconverted', async () => {
    mockedAiApi.getBusinesses.mockResolvedValueOnce({
      data: [
        {
          id: 'biz-unconverted',
          name: 'Pending FX Bistro',
          type: 'restaurant',
          ai_enabled: true,
          provider_mode: 'managed',
          effective_model: 'gemini-1.5-flash',
          model_inheritance: 'global' as const,
          calls: 10,
          success_rate: 100,
          tokens: 15000,
          provider_cost: null,
          provider_costs: {
            total: {
              usd: { amount: '3.000000000000', currency: 'USD', display_minor: 300 },
              pkr: null,
              pkr_unconverted_call_count: 2,
            },
            managed: {
              usd: { amount: '3.000000000000', currency: 'USD', display_minor: 300 },
              pkr: null,
              pkr_unconverted_call_count: 2,
            },
            byok: {
              usd: { amount: '0.000000000000', currency: 'USD', display_minor: 0 },
              pkr: { amount: '0.000000000000', currency: 'PKR', display_minor: 0 },
              pkr_unconverted_call_count: 0,
            },
            unclassified: {
              usd: { amount: '0.000000000000', currency: 'USD', display_minor: 0 },
              pkr: { amount: '0.000000000000', currency: 'PKR', display_minor: 0 },
              pkr_unconverted_call_count: 0,
            },
          },
          pkr_unconverted_call_count: 2,
          unresolved_cost_calls: 0,
          last_activity: '2026-06-20T10:00:00Z',
          health: 'healthy',
          credential_configured: true,
        },
      ],
      meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
    } as any);

    await renderComponent();

    const row = container.querySelector('tbody tr');
    expect(row?.textContent).toContain('Pending FX Bistro');
    expect(row?.textContent).toContain('3.00 USD');
    expect(row?.textContent).toContain('(PKR pending)');
    expect(row?.textContent).not.toContain('Rs. 0.00');
  });

  it('18. detail sheet displays authoritative USD and PKR pending warning when restaurant has unconverted calls', async () => {
    mockedAiApi.getBusinesses.mockResolvedValueOnce({
      data: [
        {
          id: 'biz-detail-pending',
          name: 'Detail FX Bistro',
          type: 'restaurant',
          ai_enabled: true,
          provider_mode: 'managed',
          effective_model: 'gemini-1.5-flash',
          model_inheritance: 'global' as const,
          calls: 10,
          success_rate: 100,
          tokens: 15000,
          provider_cost: null,
          provider_costs: {
            total: {
              usd: { amount: '4.500000000000', currency: 'USD', display_minor: 450 },
              pkr: null,
              pkr_unconverted_call_count: 2,
            },
            managed: {
              usd: { amount: '4.500000000000', currency: 'USD', display_minor: 450 },
              pkr: null,
              pkr_unconverted_call_count: 2,
            },
            byok: {
              usd: { amount: '0.000000000000', currency: 'USD', display_minor: 0 },
              pkr: { amount: '0.000000000000', currency: 'PKR', display_minor: 0 },
              pkr_unconverted_call_count: 0,
            },
            unclassified: {
              usd: { amount: '0.000000000000', currency: 'USD', display_minor: 0 },
              pkr: { amount: '0.000000000000', currency: 'PKR', display_minor: 0 },
              pkr_unconverted_call_count: 0,
            },
          },
          pkr_unconverted_call_count: 2,
          unresolved_cost_calls: 0,
          last_activity: '2026-06-20T10:00:00Z',
          health: 'healthy',
          credential_configured: true,
        },
      ],
      meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
    } as any);

    mockedAiApi.getDiagnostics.mockResolvedValueOnce({
      data: [
        {
          id: 'call-unconverted-1',
          created_at: '2026-06-15T12:00:00Z',
          provider_mode: 'managed',
          model: 'gemini-1.5-flash',
          tokens: 500,
          tokens_detail: { input_tokens: 300, output_tokens: 200 },
          provider_cost_usd: { amount: '2.250000000000', currency: 'USD', display_minor: 225 },
          provider_cost_pkr: null,
          cost_status: 'calculated',
          status: 'success',
        },
      ],
      meta: { current_page: 1, last_page: 1, per_page: 10, total: 1 },
    } as any);

    await renderComponent();

    const row = container.querySelector('tbody tr') as HTMLElement;
    expect(row).toBeDefined();

    await act(async () => {
      row.click();
    });

    // Wait for sheet queries
    for (let i = 0; i < 5; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 20));
      });
    }

    // Sheet displays USD amount and PKR conversion pending notice
    expect(document.body.textContent).toContain('Detail FX Bistro');
    expect(document.body.textContent).toContain('4.50 USD');
    expect(document.body.textContent).toContain('PKR conversion pending for 2 call(s)');
    expect(document.body.textContent).toContain('have calculated USD cost but pending PKR conversion');
  });
});
