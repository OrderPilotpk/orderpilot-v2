// @vitest-environment jsdom
import { describe, it, expect, beforeEach, vi, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Routes, Route } from 'react-router-dom';
import { workspaceApi } from '../api/workspace.api';
import { SettingsPage } from '../features/settings/SettingsPage';
import { useWorkspaceStore } from '../store/workspace.store';
import { readWebOnlinePayments, webMenuSummary } from '../features/settings/webPayments';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../api/workspace.api', () => ({
  workspaceApi: { getWorkspace: vi.fn(), updateWorkspace: vi.fn(), getTableOrderingSettings: vi.fn(), getStorefrontDomain: vi.fn() },
}));
vi.mock('../hooks/useWhatsAppConnection', () => ({
  useWhatsAppConnection: () => ({
    connection: { features: { baileys_gateway: true, meta_cloud_api: true } },
    connect: vi.fn(), reconnect: vi.fn(), disconnect: vi.fn(), isConnecting: false, isReconnecting: false, isDisconnecting: false, errorMessage: null,
  }),
}));
vi.mock('../hooks/useMetaEmbeddedSignup', () => ({
  useMetaEmbeddedSignup: () => ({ isConnecting: false, error: null, launchSignup: vi.fn(), switchToBaileys: vi.fn(), revokeMetaSession: vi.fn() }),
}));

const base = {
  id: 'biz_123', name: 'Test Store', slug: 'test-store', vertical: 'restaurant', phone: '+923001234567', whatsappPhone: '+923001234567',
  email: 't@example.com', address: 'Main', city: 'Hyderabad', area: 'Latifabad', description: 'x', fallbackMessage: 'x', deliveryFee: 150, minOrder: null, deliveryZones: [],
};
const cashOnly = {
  cod_enabled: true,
  jazzcash: { enabled: false, account_title: '', account_number: '' },
  easypaisa: { enabled: false, account_title: '', account_number: '' },
  bank_transfer: { enabled: false, bank_name: '', account_title: '', account_number: '', iban: '' },
  instructions: '', default_payment_method: 'cod',
};
const withJazz = (extra: object = {}) => ({
  ...base,
  paymentSettings: { ...cashOnly, jazzcash: { enabled: true, account_title: 'Ali', account_number: '03001234567' }, ...extra },
});

function setup(ws: any) {
  useWorkspaceStore.setState({
    currentWorkspace: ws,
    currentUser: { id: 'u', name: 'A', email: 'a@x.com', role: 'owner' } as any,
    setWorkspace: (u: any) => useWorkspaceStore.setState((s) => ({ currentWorkspace: { ...s.currentWorkspace, ...u } })),
    setUser: vi.fn(),
  });
  let server = ws;
  (workspaceApi.getWorkspace as any).mockImplementation(async () => server);
  (workspaceApi.updateWorkspace as any).mockImplementation(async (u: any) => { server = { ...server, ...u }; return server; });
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/?tab=payments']}><Routes><Route path="/" element={<SettingsPage />} /></Routes></MemoryRouter>
    </QueryClientProvider>,
  );
}

const SWITCH = /Offer these on my web menu/i;

describe('Settings > Payments: offer online payments on the web menu', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    (workspaceApi.getTableOrderingSettings as any).mockResolvedValue({ enabled: false, tables: [] });
    (workspaceApi.getStorefrontDomain as any).mockResolvedValue({ domain: null });
  });
  afterEach(() => cleanup());

  it('is hidden when no online method is enabled, and the summary says cash only', async () => {
    setup({ ...base, paymentSettings: cashOnly });
    await waitFor(() => expect(screen.getByText('Cash on delivery (COD)')).toBeDefined());
    expect(screen.queryByRole('switch', { name: SWITCH })).toBeNull();
    expect(screen.getByTestId('web-menu-summary').textContent).toBe('Web menu: cash only');
  });

  it('is hidden when a method is on but has no account details yet', async () => {
    setup({ ...base, paymentSettings: { ...cashOnly, jazzcash: { enabled: true, account_title: '', account_number: '' } } });
    await waitFor(() => expect(screen.getByText('Cash on delivery (COD)')).toBeDefined());
    expect(screen.queryByRole('switch', { name: SWITCH })).toBeNull();
  });

  it('shows and defaults ON when the setting is absent, with the help text and summary', async () => {
    setup(withJazz());
    const sw = await screen.findByRole('switch', { name: SWITCH });
    expect(sw.getAttribute('aria-checked')).toBe('true');
    expect(screen.getByText(/When off, your web menu offers cash only\. WhatsApp orders are not affected\./)).toBeDefined();
    expect(screen.getByTestId('web-menu-summary').textContent).toBe('Web menu: cash, JazzCash');
  });

  it('saves OFF with the right payload, then ON again', async () => {
    setup(withJazz());
    const sw = await screen.findByRole('switch', { name: SWITCH });
    fireEvent.click(sw);
    expect(screen.getByTestId('web-menu-summary').textContent).toBe('Web menu: cash only');
    fireEvent.click(screen.getByRole('button', { name: /Save Payment Settings/i }));
    await waitFor(() => expect(workspaceApi.updateWorkspace).toHaveBeenCalledTimes(1));
    expect((workspaceApi.updateWorkspace as any).mock.calls[0][0].paymentSettings.web_online_payments_enabled).toBe(false);

    fireEvent.click(screen.getByRole('switch', { name: SWITCH }));
    fireEvent.click(screen.getByRole('button', { name: /Save Payment Settings/i }));
    await waitFor(() => expect(workspaceApi.updateWorkspace).toHaveBeenCalledTimes(2));
    expect((workspaceApi.updateWorkspace as any).mock.calls[1][0].paymentSettings.web_online_payments_enabled).toBe(true);
  });

  it('loads a saved OFF value', async () => {
    setup(withJazz({ web_online_payments_enabled: false }));
    const sw = await screen.findByRole('switch', { name: SWITCH });
    expect(sw.getAttribute('aria-checked')).toBe('false');
    expect(screen.getByTestId('web-menu-summary').textContent).toBe('Web menu: cash only');
  });

  it('helpers: absent means on, and the summary lists the ready methods', () => {
    expect(readWebOnlinePayments(undefined)).toBe(true);
    expect(readWebOnlinePayments({ web_online_payments_enabled: false } as any)).toBe(false);
    expect(webMenuSummary(true, { jazzcash: true, easypaisa: true, bank: false })).toBe('Web menu: cash, JazzCash, EasyPaisa');
    expect(webMenuSummary(false, { jazzcash: true, easypaisa: true, bank: true })).toBe('Web menu: cash only');
  });
});
