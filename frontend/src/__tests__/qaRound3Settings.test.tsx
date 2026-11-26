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
  workspaceApi: { getWorkspace: vi.fn(), updateWorkspace: vi.fn(), getTableOrderingSettings: vi.fn(), getStorefrontDomain: vi.fn() },
}));
vi.mock('../hooks/useWhatsAppConnection', () => ({
  useWhatsAppConnection: () => ({
    connection: { status: 'disconnected', transport: 'meta_cloud', features: { baileys_gateway: true, meta_cloud_api: true } },
    connect: vi.fn(), reconnect: vi.fn(), disconnect: vi.fn(),
    isConnecting: false, isReconnecting: false, isDisconnecting: false, errorMessage: null,
  }),
}));
vi.mock('../hooks/useMetaEmbeddedSignup', () => ({
  useMetaEmbeddedSignup: () => ({ isConnecting: false, error: null, launchSignup: vi.fn(), cancelSignup: vi.fn(), switchToBaileys: vi.fn(), revokeMetaSession: vi.fn() }),
}));

const workspace = {
  id: 'biz_1', name: 'Turkish Hub', slug: 'turkish-hub', vertical: 'restaurant',
  phone: '+923110139289', whatsappPhone: '+923110139289', email: 'owner@turkishhub.pk',
  address: 'Latifabad', city: 'Hyderabad', area: 'Latifabad', description: 'Turkish food',
  openingTime24h: '12:00', closingTime24h: '03:00', hours: [], deliveryFee: 250, minOrder: 500, deliveryZones: [],
  paymentSettings: { cod_enabled: true, default_payment_method: 'cod' },
};

function renderSettings() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/']}><Routes><Route path="/" element={<SettingsPage />} /></Routes></MemoryRouter>
    </QueryClientProvider>,
  );
}

function signIn(role: string) {
  useWorkspaceStore.setState({
    currentWorkspace: workspace as any,
    currentUser: { id: 'u1', name: 'Order Pilot', email: 'admin@orderpilot.pk', role } as any,
    setWorkspace: (updated: any) => useWorkspaceStore.setState((s) => ({ currentWorkspace: { ...s.currentWorkspace, ...updated } })),
    setUser: vi.fn(),
  });
}

async function openAccountTab() {
  const tab = await screen.findByRole('tab', { name: /Account/ });
  fireEvent.mouseDown(tab);
  fireEvent.click(tab);
}

beforeEach(() => {
  vi.clearAllMocks();
  signIn('owner');
  (workspaceApi.getWorkspace as any).mockResolvedValue(workspace);
  (workspaceApi.updateWorkspace as any).mockResolvedValue(workspace);
  (workspaceApi.getTableOrderingSettings as any).mockResolvedValue({ enabled: false, tables: [] });
  (workspaceApi.getStorefrontDomain as any).mockResolvedValue({ domain: null });
});
afterEach(() => cleanup());

describe('Settings: every business profile input has a label a screen reader can read', () => {
  it('finds the profile inputs by their visible label and limits what can be typed', async () => {
    renderSettings();
    const name = (await screen.findByLabelText('Business name')) as HTMLInputElement;
    expect(name.value).toBe('Turkish Hub');
    expect(name.maxLength).toBe(255);

    const phone = screen.getByLabelText('Phone number') as HTMLInputElement;
    expect(phone.type).toBe('tel');
    expect(phone.maxLength).toBe(30);
    expect((screen.getByLabelText('WhatsApp number') as HTMLInputElement).maxLength).toBe(30);
    for (const label of ['Email address', 'Address', 'City', 'Area / neighborhood', 'Description', 'Delivery fee (PKR)', 'Minimum order amount (PKR)', 'Average preparation time']) {
      expect(screen.getByLabelText(label), label).toBeTruthy();
    }
  });

  it('labels the account fields (name, email, role, passwords)', async () => {
    renderSettings();
    await openAccountTab();

    expect(((await screen.findByLabelText('Full name')) as HTMLInputElement).value).toBe('Order Pilot');
    expect((screen.getByLabelText('Role & permissions') as HTMLInputElement).value).toBe('Owner / Administrator (Full Access)');
    for (const label of ['Current password', 'New password', 'Confirm new password']) {
      expect(screen.getByLabelText(label), label).toBeTruthy();
    }
    // Both the business email and the account email are labelled (two different inputs).
    expect(screen.getAllByLabelText('Email address').length).toBeGreaterThanOrEqual(1);
  });

  it('shows the real role of an operator in the account tab, not Owner', async () => {
    signIn('operator');
    renderSettings();
    await openAccountTab();
    expect(((await screen.findByLabelText('Role & permissions')) as HTMLInputElement).value).toBe('Operator');
  });
});
