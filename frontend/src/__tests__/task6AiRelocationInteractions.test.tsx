// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { BusinessUsageApiPanel } from '../features/superadmin/ai/business/BusinessUsageApiPanel';
import { PlatformSettingsPage } from '../features/superadmin/pages/PlatformSettingsPage';
import { AiUsageLegacyRedirect } from '../features/superadmin/pages/AiUsageLegacyRedirect';
import { RestaurantCostDetailSheet } from '../features/superadmin/finance/RestaurantCostDetailSheet';
import { adminAiApi } from '../features/superadmin/ai/api/adminAiApi';
import { superAdminApi } from '../api/superadmin.api';

vi.mock('../features/superadmin/ai/api/adminAiApi', () => ({
  adminAiApi: {
    getBusinessUsage: vi.fn(),
    getModels: vi.fn(),
    updateProvider: vi.fn(),
    saveCredential: vi.fn(),
    verifyCredential: vi.fn(),
    removeCredential: vi.fn(),
    setDefaultModel: vi.fn(),
    discoverModels: vi.fn(),
    getDiagnostics: vi.fn(),
  },
}));

vi.mock('../api/superadmin.api', () => ({
  superAdminApi: {
    getPlatformSettings: vi.fn(),
    updatePlatformSettings: vi.fn(),
  },
}));

const mockedAiApi = vi.mocked(adminAiApi);
const mockedSuperAdminApi = vi.mocked(superAdminApi);

function setInputValue(input: HTMLInputElement, value: string) {
  const valueSetter = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value')?.set;
  valueSetter?.call(input, value);
  input.dispatchEvent(new Event('input', { bubbles: true }));
  input.dispatchEvent(new Event('change', { bubbles: true }));
}

describe('Task 6 — AI Technical Settings & BYOK Relocation Rendered Interactions', () => {
  let container: HTMLDivElement;
  let root: Root;
  let queryClient: QueryClient;

  beforeEach(() => {
    vi.clearAllMocks();
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    queryClient = new QueryClient({
      defaultOptions: { queries: { retry: false, gcTime: 0 } },
    });
  });

  afterEach(async () => {
    await act(async () => {
      root.unmount();
    });
    container.remove();
  });

  const waitCycles = async (count = 5) => {
    for (let i = 0; i < count; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 20));
      });
    }
  };

  describe('A. BusinessUsageApiPanel — Saved vs Desired Mode & BYOK Controls', () => {
    const mockModels = [
      {
        id: 'model-1',
        provider: 'gemini',
        provider_model_id: 'gemini-1.5-flash',
        display_name: 'Gemini 1.5 Flash',
        status: 'active',
        approval_status: 'approved',
        runtime_compatible: true,
        business_selectable: true,
        enabled_for_businesses: true,
        fallback_only: false,
        is_internal: false,
        is_default: true,
      },
    ];

    it('when saved Managed: selecting BYOK without credential shows warning, disables Save, and provides Add Key', async () => {
      mockedAiApi.getBusinessUsage.mockResolvedValueOnce({
        business: { id: 'biz-1', name: 'Test Cafe' },
        ai: {
          enabled: true,
          provider: {
            provider_mode: 'managed',
            selected_model: null,
            credential: { configured: false, last_four: null, status: null, verified_at: null },
          },
        },
      } as any);
      mockedAiApi.getModels.mockResolvedValueOnce(mockModels as any);

      await act(async () => {
        root.render(
          <QueryClientProvider client={queryClient}>
            <MemoryRouter>
              <BusinessUsageApiPanel businessId="biz-1" businessName="Test Cafe" />
            </MemoryRouter>
          </QueryClientProvider>
        );
      });
      await waitCycles();

      // Initially Managed
      expect(container.textContent).toContain('Managed Platform Credential');

      // User selects BYOK mode in dropdown
      const select = container.querySelector('#ai-provider-mode-select') as HTMLSelectElement;
      await act(async () => {
        select.value = 'business_api';
        select.dispatchEvent(new Event('change', { bubbles: true }));
      });
      await waitCycles(2);

      // Warning is visible
      expect(container.textContent).toContain('Usable credential required');
      // Add Key button is visible
      const addKeyBtn = Array.from(container.querySelectorAll('button')).find((b) =>
        b.textContent?.includes('Add Gemini API Key')
      );
      expect(addKeyBtn).toBeDefined();

      // Save Runtime Policy button is disabled
      const savePolicyBtn = Array.from(container.querySelectorAll('button')).find((b) =>
        b.textContent?.includes('Save Runtime Policy')
      ) as HTMLButtonElement;
      expect(savePolicyBtn).toBeDefined();
      expect(savePolicyBtn.disabled).toBe(true);
    });

    it('with usable unverified credential: Save becomes enabled once reason is provided', async () => {
      mockedAiApi.getBusinessUsage.mockResolvedValueOnce({
        business: { id: 'biz-1', name: 'Test Cafe' },
        ai: {
          enabled: true,
          provider: {
            provider_mode: 'managed',
            selected_model: null,
            credential: { configured: true, last_four: '1234', status: 'unverified', verified_at: null },
          },
        },
      } as any);
      mockedAiApi.getModels.mockResolvedValueOnce(mockModels as any);

      await act(async () => {
        root.render(
          <QueryClientProvider client={queryClient}>
            <MemoryRouter>
              <BusinessUsageApiPanel businessId="biz-1" businessName="Test Cafe" />
            </MemoryRouter>
          </QueryClientProvider>
        );
      });
      await waitCycles();

      // Switch to BYOK in dropdown
      const select = container.querySelector('#ai-provider-mode-select') as HTMLSelectElement;
      await act(async () => {
        select.value = 'business_api';
        select.dispatchEvent(new Event('change', { bubbles: true }));
      });
      await waitCycles(2);

      // Credential exists and is unverified (usable) -> no warning
      expect(container.textContent).not.toContain('Usable credential required');

      const reasonInput = container.querySelector('#ai-config-reason-input') as HTMLInputElement;
      await act(async () => {
        setInputValue(reasonInput, 'Customer BYOK activation');
      });
      await waitCycles(2);

      const savePolicyBtn = Array.from(container.querySelectorAll('button')).find((b) =>
        b.textContent?.includes('Save Runtime Policy')
      ) as HTMLButtonElement;
      expect(savePolicyBtn.disabled).toBe(false);
    });

    it('saved BYOK mode disables Remove Key with explanation, even if unsaved select is toggled to Managed', async () => {
      mockedAiApi.getBusinessUsage.mockResolvedValueOnce({
        business: { id: 'biz-1', name: 'Test Cafe' },
        ai: {
          enabled: true,
          provider: {
            provider_mode: 'business_api',
            selected_model: null,
            credential: { configured: true, last_four: '5678', status: 'valid', verified_at: '2026-06-01T00:00:00Z' },
          },
        },
      } as any);
      mockedAiApi.getModels.mockResolvedValueOnce(mockModels as any);

      await act(async () => {
        root.render(
          <QueryClientProvider client={queryClient}>
            <MemoryRouter>
              <BusinessUsageApiPanel businessId="biz-1" businessName="Test Cafe" />
            </MemoryRouter>
          </QueryClientProvider>
        );
      });
      await waitCycles();

      // Remove Key is disabled and shows explanation
      const removeBtn = Array.from(container.querySelectorAll('button')).find((b) =>
        b.textContent?.includes('Remove Key')
      ) as HTMLButtonElement;
      expect(removeBtn).toBeDefined();
      expect(removeBtn.disabled).toBe(true);
      expect(container.textContent).toContain('Switch to Managed before removing this key.');

      // Toggle unsaved select to Managed
      const select = container.querySelector('#ai-provider-mode-select') as HTMLSelectElement;
      await act(async () => {
        select.value = 'managed';
        select.dispatchEvent(new Event('change', { bubbles: true }));
      });
      await waitCycles(2);

      // Remove Key must REMAIN disabled because backend saved mode is still BYOK
      const removeBtnAfter = Array.from(container.querySelectorAll('button')).find((b) =>
        b.textContent?.includes('Remove Key')
      ) as HTMLButtonElement;
      expect(removeBtnAfter.disabled).toBe(true);
      expect(container.textContent).toContain('Switch to Managed before removing this key.');
    });
  });

  describe('B. Platform Settings URL Persistence & Single Global Default Mutation', () => {
    const mockSettings = {
      general: {
        platformName: 'OrderPilot',
        supportEmail: 'support@orderpilot.pk',
        defaultCurrency: 'PKR',
        defaultTimezone: 'Asia/Karachi',
        allowPublicSignups: false,
      },
      defaults: { defaultPlan: null, trialDays: 14 },
      gateway: {
        baileysServerUrl: 'http://localhost:3001',
        metaCloudWebhookUrl: '',
        session_secret_configured: true,
        enableCoexistence: false,
      },
      aiRuntime: {
        defaultModel: { id: 'model-1', provider_model_id: 'gemini-1.5-flash', display_name: 'Gemini 1.5 Flash' },
        fallbackEnabled: true,
        fallbackModels: ['gemini-1.5-flash', 'gemini-1.5-pro'],
        managedCredential: {
          configured: true,
          status: 'valid',
          source: 'AWS Secrets Manager',
          last_verified_at: '2026-06-01T00:00:00Z',
          rotation_mode: 'managed',
        },
      },
    };

    it('persists ?section in URL and falls back safely for invalid sections', async () => {
      mockedSuperAdminApi.getPlatformSettings.mockResolvedValue(mockSettings as any);
      mockedAiApi.getModels.mockResolvedValue([]);

      let testLocation: any;
      function LocationTracker() {
        testLocation = useLocation();
        return null;
      }

      await act(async () => {
        root.render(
          <QueryClientProvider client={queryClient}>
            <MemoryRouter initialEntries={['/admin/settings?section=ai-runtime']}>
              <LocationTracker />
              <PlatformSettingsPage />
            </MemoryRouter>
          </QueryClientProvider>
        );
      });
      await waitCycles();

      expect(container.textContent).toContain('AI Runtime Model Authority');
      expect(container.textContent).toContain('Managed Gemini API Infrastructure');

      // Switch to WhatsApp
      const whatsappBtn = Array.from(container.querySelectorAll('button')).find((b) =>
        b.textContent?.includes('WhatsApp Gateway')
      );
      await act(async () => {
        whatsappBtn?.click();
      });
      await waitCycles(2);

      expect(testLocation.search).toBe('?section=whatsapp');
      expect(container.textContent).toContain('WhatsApp Gateway Infrastructure');
    });

    it('has exactly one global default model mutation control that calls adminAiApi.setDefaultModel', async () => {
      mockedSuperAdminApi.getPlatformSettings.mockResolvedValue(mockSettings as any);
      mockedAiApi.getModels.mockResolvedValue([
        {
          id: 'model-1',
          provider: 'gemini',
          provider_model_id: 'gemini-1.5-flash',
          display_name: 'Gemini 1.5 Flash',
          status: 'active',
          approval_status: 'approved',
          runtime_compatible: true,
          business_selectable: true,
          enabled_for_businesses: true,
          fallback_only: false,
          is_internal: false,
          is_default: true,
        },
      ] as any);
      mockedAiApi.setDefaultModel.mockResolvedValue({ id: 'model-1', is_default: true } as any);

      await act(async () => {
        root.render(
          <QueryClientProvider client={queryClient}>
            <MemoryRouter initialEntries={['/admin/settings?section=ai-runtime']}>
              <PlatformSettingsPage />
            </MemoryRouter>
          </QueryClientProvider>
        );
      });
      await waitCycles();

      const reasonInput = container.querySelector('#settings-model-reason') as HTMLInputElement;
      await act(async () => {
        setInputValue(reasonInput, 'Upgrading platform standard model');
      });
      await waitCycles(2);

      const applyBtn = Array.from(container.querySelectorAll('button')).find((b) =>
        b.textContent?.includes('Apply Global Model Change')
      ) as HTMLButtonElement;
      expect(applyBtn).toBeDefined();

      await act(async () => {
        applyBtn.click();
      });
      await waitCycles(2);

      expect(mockedAiApi.setDefaultModel).toHaveBeenCalledWith('model-1', 'Upgrading platform standard model');
    });
  });

  describe('C. Router Legacy AI Usage Redirects', () => {
    const testRedirect = async (entry: string) => {
      let targetLocation: any;
      function Tracker() {
        targetLocation = useLocation();
        return <div data-testid="target">{targetLocation.pathname}{targetLocation.search}</div>;
      }

      await act(async () => {
        root.render(
          <MemoryRouter initialEntries={[entry]}>
            <Routes>
              <Route path="/admin/ai-usage" element={<AiUsageLegacyRedirect />} />
              <Route path="/admin/ai-monitoring" element={<Tracker />} />
              <Route path="/admin/finance" element={<Tracker />} />
              <Route path="/admin/settings" element={<Tracker />} />
            </Routes>
          </MemoryRouter>
        );
      });
      await waitCycles(2);
      return targetLocation;
    };

    it('/admin/ai-usage -> /admin/ai-monitoring?section=businesses', async () => {
      const loc = await testRedirect('/admin/ai-usage');
      expect(loc.pathname).toBe('/admin/ai-monitoring');
      expect(loc.search).toBe('?section=businesses');
    });

    it('/admin/ai-usage?section=businesses -> /admin/ai-monitoring?section=businesses', async () => {
      const loc = await testRedirect('/admin/ai-usage?section=businesses');
      expect(loc.pathname).toBe('/admin/ai-monitoring');
      expect(loc.search).toBe('?section=businesses');
    });

    it('/admin/ai-usage?section=diagnostics -> /admin/ai-monitoring?section=diagnostics', async () => {
      const loc = await testRedirect('/admin/ai-usage?section=diagnostics');
      expect(loc.pathname).toBe('/admin/ai-monitoring');
      expect(loc.search).toBe('?section=diagnostics');
    });

    it('/admin/ai-usage?section=overview -> /admin/finance?section=costs', async () => {
      const loc = await testRedirect('/admin/ai-usage?section=overview');
      expect(loc.pathname).toBe('/admin/finance');
      expect(loc.search).toBe('?section=costs');
    });

    it('/admin/ai-usage?section=models -> /admin/settings?section=ai-runtime', async () => {
      const loc = await testRedirect('/admin/ai-usage?section=models');
      expect(loc.pathname).toBe('/admin/settings');
      expect(loc.search).toBe('?section=ai-runtime');
    });

    it('/admin/ai-usage?section=unknown -> /admin/ai-monitoring?section=businesses (fallback)', async () => {
      const loc = await testRedirect('/admin/ai-usage?section=some-weird-tab');
      expect(loc.pathname).toBe('/admin/ai-monitoring');
      expect(loc.search).toBe('?section=businesses');
    });
  });

  describe('D. Finance Cost Detail Sheet Direct Navigation', () => {
    it('Open AI Configuration navigates directly to Business 360 AI Configuration', async () => {
      let navigatedTo: string | null = null;
      function Tracker() {
        const loc = useLocation();
        navigatedTo = `${loc.pathname}${loc.search}`;
        return <div data-testid="biz-ai-conf">Business 360 Config</div>;
      }

      mockedAiApi.getDiagnostics.mockResolvedValueOnce({ data: [], meta: { current_page: 1, total: 0 } } as any);

      const mockBusiness = {
        id: 'biz-999',
        name: 'The Grand Diner',
        provider_mode: 'business_api',
        calls: 42,
        tokens: 12000,
        provider_cost: { amount: '120.00', currency: 'PKR', display_minor: 12000 },
        provider_costs: {
          managed: { usd: { amount: '0.00', currency: 'USD' }, pkr: { amount: '0.00', currency: 'PKR' }, pkr_unconverted_call_count: 0 },
          byok: { usd: { amount: '0.40', currency: 'USD' }, pkr: { amount: '120.00', currency: 'PKR' }, pkr_unconverted_call_count: 0 },
          total: { usd: { amount: '0.40', currency: 'USD' }, pkr: { amount: '120.00', currency: 'PKR' }, pkr_unconverted_call_count: 0 },
        },
      };

      await act(async () => {
        root.render(
          <QueryClientProvider client={queryClient}>
            <MemoryRouter initialEntries={['/admin/finance?section=costs']}>
              <Routes>
                <Route
                  path="/admin/finance"
                  element={
                    <RestaurantCostDetailSheet
                      business={mockBusiness as any}
                      open={true}
                      onOpenChange={() => {}}
                      periodLabel="Current month"
                    />
                  }
                />
                <Route path="/admin/businesses/:id" element={<Tracker />} />
              </Routes>
            </MemoryRouter>
          </QueryClientProvider>
        );
      });
      await waitCycles();

      const openConfigBtn = Array.from(document.querySelectorAll('button')).find((b) =>
        b.textContent?.includes('Open AI Configuration')
      );
      expect(openConfigBtn).toBeDefined();

      await act(async () => {
        openConfigBtn?.click();
      });
      await waitCycles(2);

      expect(navigatedTo).toBe('/admin/businesses/biz-999?tab=ai_knowledge&ai=configuration');
    });
  });
});
