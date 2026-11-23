// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Routes, Route } from 'react-router-dom';

import { workspaceApi } from '../api/workspace.api';
import { SettingsPage } from '../features/settings/SettingsPage';
import { PasswordInput } from '../components/ui/password-input';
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

// The WhatsApp connection the Settings page sees. Tests change it.
const whatsapp = vi.hoisted(() => ({
  connection: { status: 'disconnected', transport: 'meta_cloud', features: { baileys_gateway: true, meta_cloud_api: true } } as any,
}));
vi.mock('../hooks/useWhatsAppConnection', () => ({
  useWhatsAppConnection: () => ({
    connection: whatsapp.connection,
    connect: vi.fn(), reconnect: vi.fn(), disconnect: vi.fn(),
    isConnecting: false, isReconnecting: false, isDisconnecting: false, errorMessage: null,
  }),
}));
vi.mock('../hooks/useMetaEmbeddedSignup', () => ({
  useMetaEmbeddedSignup: () => ({
    isConnecting: false, error: null, launchSignup: vi.fn(), cancelSignup: vi.fn(), switchToBaileys: vi.fn(), revokeMetaSession: vi.fn(),
  }),
}));

const workspace = {
  id: 'biz_1', name: 'Turkish Hub', slug: 'turkish-hub', vertical: 'restaurant',
  phone: '+923110139289', whatsappPhone: '+923110139289', email: 'owner@turkishhub.pk',
  address: 'Latifabad', city: 'Hyderabad', area: 'Latifabad', description: 'Turkish food',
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

async function openTab(name: string) {
  const tab = await screen.findByRole('tab', { name });
  fireEvent.mouseDown(tab);
  fireEvent.click(tab);
}

beforeEach(() => {
  vi.clearAllMocks();
  whatsapp.connection = { status: 'disconnected', transport: 'meta_cloud', features: { baileys_gateway: true, meta_cloud_api: true } };
  useWorkspaceStore.setState({
    currentWorkspace: workspace as any,
    currentUser: { id: 'u1', name: 'Order Pilot', email: 'admin@orderpilot.pk', role: 'owner' } as any,
    setWorkspace: (updated: any) => useWorkspaceStore.setState((s) => ({ currentWorkspace: { ...s.currentWorkspace, ...updated } })),
    setUser: vi.fn(),
  });
  (workspaceApi.getWorkspace as any).mockResolvedValue(workspace);
  (workspaceApi.updateWorkspace as any).mockResolvedValue(workspace);
  (workspaceApi.getTableOrderingSettings as any).mockResolvedValue({ enabled: false, tables: [] });
  (workspaceApi.getStorefrontDomain as any).mockResolvedValue({ domain: null });
});
afterEach(() => {
  cleanup();
  vi.unstubAllEnvs();
});

describe('Business Profile email', () => {
  it('shows the registered email, read-only', async () => {
    renderSettings();
    const box = (await screen.findByDisplayValue('owner@turkishhub.pk')) as HTMLInputElement;
    expect(box.type).toBe('email');
    expect(box.readOnly).toBe(true);
    expect(box.disabled).toBe(true);
    expect(screen.getByText('Account email cannot be modified after registration.')).toBeTruthy();
  });

  it('is not sent back when the profile is saved, so the shown email is never copied into the business record', async () => {
    renderSettings();
    fireEvent.change(await screen.findByDisplayValue('Turkish food'), { target: { value: 'Turkish and BBQ' } });
    fireEvent.click(screen.getByRole('button', { name: /Save Changes/i }));

    await waitFor(() => expect(workspaceApi.updateWorkspace).toHaveBeenCalled());
    const payload = (workspaceApi.updateWorkspace as any).mock.calls[0][0];
    expect(payload.description).toBe('Turkish and BBQ');
    expect('email' in payload).toBe(false);
  });
});

describe('WhatsApp connection: official Meta only on staging and production', () => {
  it('hides the QR option and the connection count outside local testing', async () => {
    vi.stubEnv('DEV', false);
    renderSettings();
    await openTab('WhatsApp');

    expect(await screen.findByRole('heading', { name: 'Official Meta Business' })).toBeTruthy();
    expect(screen.getByRole('button', { name: /Connect Meta Account/i })).toBeTruthy();
    expect(screen.queryByText('Direct QR scan pairing')).toBeNull();
    expect(screen.queryByText(/Connect via QR Code Scan/i)).toBeNull();
    expect(screen.queryByText(/Connection Methods Available/i)).toBeNull();
    expect(screen.queryByText(/Instant QR Scan/i)).toBeNull();
  });

  it('keeps the QR option for local testing, still without the count', async () => {
    vi.stubEnv('DEV', true);
    renderSettings();
    await openTab('WhatsApp');

    expect(await screen.findByText('Direct QR scan pairing')).toBeTruthy();
    expect(screen.getByRole('button', { name: /Connect Meta Account/i })).toBeTruthy();
    expect(screen.queryByText(/Connection Methods Available/i)).toBeNull();
  });

  it('can be switched on for a test build with VITE_ENABLE_QR_PAIRING', async () => {
    vi.stubEnv('DEV', false);
    vi.stubEnv('VITE_ENABLE_QR_PAIRING', 'true');
    renderSettings();
    await openTab('WhatsApp');

    expect(await screen.findByText('Direct QR scan pairing')).toBeTruthy();
  });

  it('a restaurant already connected through QR still sees it, so it can be managed or disconnected', async () => {
    vi.stubEnv('DEV', false);
    whatsapp.connection = { status: 'connected', transport: 'baileys', phone: '+923001112233', features: { baileys_gateway: true, meta_cloud_api: true } };
    renderSettings();
    await openTab('WhatsApp');

    expect(await screen.findByText('Direct QR scan pairing')).toBeTruthy();
  });

  it('a restaurant whose QR link is idle (disconnected) does not see it', async () => {
    vi.stubEnv('DEV', false);
    whatsapp.connection = { status: 'disconnected', transport: 'baileys', features: { baileys_gateway: true, meta_cloud_api: true } };
    renderSettings();
    await openTab('WhatsApp');

    expect(await screen.findByRole('heading', { name: 'Official Meta Business' })).toBeTruthy();
    expect(screen.queryByText('Direct QR scan pairing')).toBeNull();
  });

  it('the admin can still switch the gateway off, with a clear notice', async () => {
    vi.stubEnv('DEV', false);
    whatsapp.connection = { status: 'disconnected', transport: 'meta_cloud', features: { baileys_gateway: true, meta_cloud_api: false } };
    renderSettings();
    await openTab('WhatsApp');

    expect((await screen.findAllByText('Gateway disabled by admin')).length).toBeGreaterThan(0);
    expect(screen.getByText(/WhatsApp connection has been disabled for this workspace/)).toBeTruthy();
  });
});

describe('password boxes can be shown or hidden', () => {
  it('the component hides by default and toggles with an accessible eye button', () => {
    render(<PasswordInput placeholder="secret" defaultValue="hunter2" />);
    const box = screen.getByPlaceholderText('secret') as HTMLInputElement;
    expect(box.type).toBe('password');

    const show = screen.getByRole('button', { name: 'Show password' });
    expect(show.getAttribute('aria-pressed')).toBe('false');
    fireEvent.click(show);
    expect(box.type).toBe('text');
    expect(box.value).toBe('hunter2');

    const hide = screen.getByRole('button', { name: 'Hide password' });
    expect(hide.getAttribute('aria-pressed')).toBe('true');
    fireEvent.click(hide);
    expect(box.type).toBe('password');
  });

  it('the eye button never submits the surrounding form', () => {
    const onSubmit = vi.fn((e) => e.preventDefault());
    render(<form onSubmit={onSubmit}><PasswordInput placeholder="secret" /></form>);
    fireEvent.click(screen.getByRole('button', { name: 'Show password' }));
    expect(onSubmit).not.toHaveBeenCalled();
  });

  it('all three Change Password boxes in the Account tab have their own eye, independent of each other', async () => {
    renderSettings();
    await openTab('Account');

    const heading = await screen.findByText('Change password');
    const section = heading.closest('div.pt-4') as HTMLElement;
    const boxes = within(section).getAllByPlaceholderText('••••••••') as HTMLInputElement[];
    expect(boxes).toHaveLength(3);
    expect(within(section).getAllByRole('button', { name: 'Show password' })).toHaveLength(3);
    expect(boxes.every((box) => box.type === 'password')).toBe(true);

    fireEvent.change(boxes[1], { target: { value: 'NewPass#123' } });
    fireEvent.click(within(section).getAllByRole('button', { name: 'Show password' })[1]);

    expect(boxes.map((box) => box.type)).toEqual(['password', 'text', 'password']);
    expect(boxes[1].value).toBe('NewPass#123');
    expect(boxes[0].autocomplete).toBe('current-password');
    expect(boxes[1].autocomplete).toBe('new-password');
    expect(boxes[2].autocomplete).toBe('new-password');
  });
});
