// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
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

const workspace = {
  id: 'biz_search', name: 'White Meat', slug: 'white-meat', vertical: 'restaurant',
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

describe('Settings search', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    useWorkspaceStore.setState({
      currentWorkspace: workspace as any,
      currentUser: { id: 'u1', name: 'Owner', email: 'o@example.com', role: 'owner' } as any,
      setWorkspace: vi.fn(),
      setUser: vi.fn(),
    });
    (workspaceApi.getWorkspace as any).mockResolvedValue(workspace);
    (workspaceApi.getTableOrderingSettings as any).mockResolvedValue({ enabled: false, tables: [] });
    (workspaceApi.getStorefrontDomain as any).mockResolvedValue({ domain: null });
  });
  afterEach(() => cleanup());

  it('narrows the list to the section that has the word', async () => {
    renderSettings();
    await screen.findByRole('tab', { name: 'Business profile' });
    expect(screen.getAllByRole('tab').length).toBeGreaterThan(3);

    fireEvent.change(screen.getByRole('searchbox', { name: 'Search settings' }), { target: { value: 'password' } });

    const tabs = screen.getAllByRole('tab');
    expect(tabs.map((t) => t.getAttribute('aria-label'))).toEqual(['Account']);
  });

  it('says so, plainly, when nothing matches, and shows the full list again when cleared', async () => {
    renderSettings();
    const box = await screen.findByRole('searchbox', { name: 'Search settings' });

    fireEvent.change(box, { target: { value: 'zzzz' } });
    expect(screen.getByTestId('settings-search-empty').textContent).toContain('zzzz');
    expect(screen.queryAllByRole('tab')).toHaveLength(0);

    fireEvent.change(box, { target: { value: '' } });
    expect(screen.queryByTestId('settings-search-empty')).toBeNull();
    expect(screen.getAllByRole('tab').length).toBeGreaterThan(3);
  });

  it('opens the Business profile detail panel when tapped on mobile even when profile is already the default tab', async () => {
    renderSettings();
    const profileTab = await screen.findByRole('tab', { name: 'Business profile' });
    expect(screen.getByTestId('settings-detail').className).toContain('max-lg:hidden');

    fireEvent.click(profileTab);
    expect(screen.getByTestId('settings-detail').className).not.toContain('max-lg:hidden');
  });
});
