// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Routes, Route } from 'react-router-dom';

import { workspaceApi } from '../api/workspace.api';
import { SettingsPage } from '../features/settings/SettingsPage';
import { useWorkspaceStore } from '../store/workspace.store';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../api/workspace.api', () => ({
  workspaceApi: {
    getWorkspace: vi.fn(),
    updateWorkspace: vi.fn(),
    getTableOrderingSettings: vi.fn(),
    getStorefrontDomain: vi.fn(),
  },
}));
vi.mock('../hooks/useWhatsAppConnection', () => ({
  useWhatsAppConnection: () => ({
    connection: { features: { baileys_gateway: true, meta_cloud_api: true } },
    connect: vi.fn(), reconnect: vi.fn(), disconnect: vi.fn(),
    isConnecting: false, isReconnecting: false, isDisconnecting: false, errorMessage: null,
  }),
}));
vi.mock('../hooks/useMetaEmbeddedSignup', () => ({
  useMetaEmbeddedSignup: () => ({ isConnecting: false, error: null, launchSignup: vi.fn(), switchToBaileys: vi.fn(), revokeMetaSession: vi.fn() }),
}));

const baseWorkspace = {
  id: 'biz_dine', name: 'White Meat', slug: 'white-meat', vertical: 'restaurant',
  phone: '+923001234567', whatsappPhone: '+923001234567', email: 'o@example.com',
  address: 'Main', city: 'Hyderabad', area: 'Latifabad', description: 'd',
  openingTime24h: '12:00', closingTime24h: '03:00', hours: [],
  deliveryFee: 250, minOrder: 500, deliveryZones: [],
  paymentSettings: { cod_enabled: true, default_payment_method: 'cod' },
};

function renderSettings() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/']}>
        <Routes><Route path="/" element={<SettingsPage />} /></Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

function setup(dineInEnabled: boolean) {
  const workspace = { ...baseWorkspace, dineInEnabled };
  useWorkspaceStore.setState({
    currentWorkspace: workspace as any,
    currentUser: { id: 'u1', name: 'Owner', email: 'o@example.com', role: 'owner' } as any,
    setWorkspace: (updated: any) => useWorkspaceStore.setState((s) => ({ currentWorkspace: { ...s.currentWorkspace, ...updated } })),
    setUser: vi.fn(),
  });
  (workspaceApi.getWorkspace as any).mockResolvedValue(workspace);
  (workspaceApi.updateWorkspace as any).mockImplementation(async () => {
    const updated = { ...workspace, dineInEnabled: true };
    (workspaceApi.getWorkspace as any).mockResolvedValue(updated);
    return updated;
  });
  (workspaceApi.getTableOrderingSettings as any).mockResolvedValue({ enabled: true, tables: [] });
  (workspaceApi.getStorefrontDomain as any).mockResolvedValue({ domain: null });
}

async function openTableTab() {
  renderSettings();
  const tab = await screen.findByRole('tab', { name: 'Table QR Ordering' });
  fireEvent.mouseDown(tab);
  fireEvent.click(tab);
  await screen.findByText('Enable Table QR Ordering System');
}

describe('Table QR tab warns when Dine-In is off', () => {
  beforeEach(() => vi.clearAllMocks());
  afterEach(() => cleanup());

  it('shows the warning, and one click turns Dine-In on', async () => {
    setup(false);
    await openTableTab();
    expect(screen.getByTestId('dine-in-off-warning')).toBeTruthy();

    fireEvent.click(screen.getByRole('button', { name: 'Turn on Dine-In' }));
    await waitFor(() => expect(workspaceApi.updateWorkspace).toHaveBeenCalledWith({ dineInEnabled: true }));
    await waitFor(() => expect(screen.queryByTestId('dine-in-off-warning')).toBeNull());
  });

  it('shows nothing when Dine-In is already on', async () => {
    setup(true);
    await openTableTab();
    expect(screen.queryByTestId('dine-in-off-warning')).toBeNull();
  });
});
