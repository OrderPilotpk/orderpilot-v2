// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, renderHook, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { toast } from 'sonner';

import { kitchenStationsApi, type KitchenStation } from '../api/kitchenStations.api';
import { workspaceApi } from '../api/workspace.api';
import { ordersApi } from '../api/orders.api';
import { KitchenDisplaysSection } from '../features/settings/KitchenDisplaysSection';
import { SettingsPage } from '../features/settings/SettingsPage';
import { SignupPage } from '../features/auth/SignupPage';
import { Dialog, DialogContent, DialogTitle, DialogDescription } from '../components/ui/dialog';
import { alertPhrase } from '../features/alerts/alertState';
import { OrderAlertCenter } from '../features/alerts/OrderAlertCenter';
import { soundAlertService } from '../services/soundAlert.service';
import { useOrders } from '../hooks/useOrders';
import { useWorkspaceStore } from '../store/workspace.store';
import type { Order } from '../types';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../api/auth.api', () => ({ authApi: { signup: vi.fn(), resendVerification: vi.fn() } }));
vi.mock('../api/kitchenStations.api', () => ({ kitchenStationsApi: { list: vi.fn(), create: vi.fn(), pair: vi.fn(), revoke: vi.fn() } }));
vi.mock('../api/orders.api', () => ({ ordersApi: { getOrders: vi.fn() } }));
vi.mock('../api/workspace.api', () => ({
  workspaceApi: { getWorkspace: vi.fn(), updateWorkspace: vi.fn(), getTableOrderingSettings: vi.fn(), getStorefrontDomain: vi.fn() },
}));
vi.mock('../hooks/useWhatsAppConnection', () => ({
  useWhatsAppConnection: () => ({
    connection: { status: 'disconnected', transport: 'meta_cloud', features: { baileys_gateway: false, meta_cloud_api: true } },
    connect: vi.fn(), reconnect: vi.fn(), disconnect: vi.fn(), isConnecting: false, isReconnecting: false, isDisconnecting: false, errorMessage: null,
  }),
}));
vi.mock('../hooks/useMetaEmbeddedSignup', () => ({
  useMetaEmbeddedSignup: () => ({ isConnecting: false, error: null, launchSignup: vi.fn(), cancelSignup: vi.fn(), switchToBaileys: vi.fn() }),
}));

// The alert popup reads these hooks; the tests choose what they return and see how they were called.
const alertData = vi.hoisted(() => ({ orders: [] as any[], conversations: [] as any[], ordersOptions: [] as any[], inboxOptions: [] as any[] }));
vi.mock('../hooks/useInbox', () => ({
  useInbox: (options: any) => { alertData.inboxOptions.push(options); return { conversations: alertData.conversations }; },
}));
vi.mock('../hooks/useOrders', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../hooks/useOrders')>();
  return {
    ...actual,
    // Only the popup's call (it has a limit) is faked; the real hook is tested below.
    useOrders: (options: any = {}) => {
      if (options.limit === 100) {
        alertData.ordersOptions.push(options);
        return { orders: alertData.orders, confirmOrderAsync: vi.fn(), cancelOrderAsync: vi.fn(), verifyPaymentAsync: vi.fn(), rejectPaymentAsync: vi.fn() };
      }
      return actual.useOrders(options);
    },
  };
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.clearAllMocks();
  vi.restoreAllMocks();
});

const newClient = () => new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });

// ---------------------------------------------------------------- 1. Terms and Privacy links
describe('signup page: Terms and Privacy links', () => {
  it('links to the real Terms of Service and Privacy Policy pages, opening in a new tab', () => {
    render(<MemoryRouter><SignupPage /></MemoryRouter>);

    // The agreement is on the last step of the sign-up (not shown yet, but in the page).
    const terms = screen.getByRole('link', { name: 'Terms of Service', hidden: true }) as HTMLAnchorElement;
    const privacy = screen.getByRole('link', { name: 'Privacy Policy', hidden: true }) as HTMLAnchorElement;
    expect(terms.href).toBe('https://www.orderpilot.pk/terms');
    expect(privacy.href).toBe('https://www.orderpilot.pk/privacy');
    for (const link of [terms, privacy]) {
      expect(link.target).toBe('_blank');
      expect(link.rel).toContain('noopener');
    }
  });

  it('clicking a link does not tick the agreement box', () => {
    const { container } = render(<MemoryRouter><SignupPage /></MemoryRouter>);
    const box = container.querySelector('#terms') as HTMLInputElement;

    fireEvent.click(screen.getByRole('link', { name: 'Privacy Policy', hidden: true }));

    expect(box.checked).toBe(false);
  });
});

// ---------------------------------------------------------------- 4. dialogs scroll
describe('dialogs scroll when taller than the screen', () => {
  it('every dialog is limited to the screen height and scrolls inside', () => {
    render(
      <Dialog open>
        <DialogContent data-testid="dlg">
          <DialogTitle>I Have Paid</DialogTitle>
          <DialogDescription>Tall content</DialogDescription>
        </DialogContent>
      </Dialog>,
    );

    const className = screen.getByTestId('dlg').className;
    expect(className).toContain('max-h-[calc(100dvh-2rem)]');
    expect(className).toContain('overflow-y-auto');
  });
});

// ---------------------------------------------------------------- 2. kitchen displays update by themselves
describe('kitchen displays follow what happens on the kitchen device', () => {
  const waiting: KitchenStation = { id: 's1', name: 'test', pairingExpiresAt: '2026-11-07T12:10:00.000Z' };
  const paired: KitchenStation = { id: 's1', name: 'test', pairedAt: '2026-11-07T12:02:00.000Z', lastSeenAt: '2026-11-07T12:02:00.000Z' };
  const api = vi.mocked(kitchenStationsApi);

  beforeEach(() => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    vi.setSystemTime(new Date('2026-11-07T12:00:00.000Z'));
  });

  it('shows "Paired" in an open tab without a reload once the display has used its code', async () => {
    api.list.mockResolvedValueOnce([waiting]).mockResolvedValue([paired]);
    render(<QueryClientProvider client={newClient()}><KitchenDisplaysSection /></QueryClientProvider>);

    expect(await screen.findByText(/Pairing code active/)).toBeTruthy();

    await act(async () => { await vi.advanceTimersByTimeAsync(3100); });

    await waitFor(() => expect(screen.getByText(/^Paired/)).toBeTruthy());
    expect(screen.queryByText(/Pairing code active/)).toBeNull();
    expect(screen.getByRole('button', { name: 'Generate New Code' })).toBeTruthy();
  });

  it('closes the code window and says so when the display uses the code', async () => {
    const unpaired: KitchenStation = { id: 's1', name: 'test' };
    api.list
      .mockResolvedValueOnce([unpaired])
      .mockResolvedValueOnce([waiting])
      .mockResolvedValue([paired]);
    api.pair.mockResolvedValue({ station: waiting, pairingCode: 'AB7K9M2Q' });
    render(<QueryClientProvider client={newClient()}><KitchenDisplaysSection /></QueryClientProvider>);

    fireEvent.click(await screen.findByRole('button', { name: 'Pair Display' }));
    expect(await screen.findByText('AB7K9M2Q')).toBeTruthy();

    await act(async () => { await vi.advanceTimersByTimeAsync(3100); });

    await waitFor(() => expect(screen.queryByText('AB7K9M2Q')).toBeNull());
    expect(toast.success).toHaveBeenCalledWith('"test" is now paired');
  });

  it('keeps the code window open when the list has not yet shown the new code (an older answer must not close it)', async () => {
    const pairedBefore: KitchenStation = { id: 's1', name: 'test', pairedAt: '2026-11-01T12:00:00.000Z' };
    // "Generate New Code" on an already paired display: the list still looks like "paired, no code" for a moment.
    api.list.mockResolvedValue([pairedBefore]);
    api.pair.mockResolvedValue({ station: { ...waiting, pairedAt: pairedBefore.pairedAt }, pairingCode: 'NEWCODE1' });
    render(<QueryClientProvider client={newClient()}><KitchenDisplaysSection /></QueryClientProvider>);

    fireEvent.click(await screen.findByRole('button', { name: 'Generate New Code' }));
    expect(await screen.findByText('NEWCODE1')).toBeTruthy();
    await act(async () => { await vi.advanceTimersByTimeAsync(4000); });

    expect(screen.getByText('NEWCODE1')).toBeTruthy();
  });
});

// ---------------------------------------------------------------- 3. cash on delivery with home delivery
describe('Payments settings: Cash on Delivery is always on while home delivery is on', () => {
  const workspace = (deliveryEnabled: boolean, cod: boolean) => ({
    id: 'biz_1', name: 'Turkish Hub', slug: 'turkish-hub', vertical: 'restaurant', phone: '+923110139289', whatsappPhone: '+923110139289',
    email: 'owner@turkishhub.pk', address: 'Latifabad', city: 'Hyderabad', area: 'Latifabad', description: 'Turkish food',
    openingTime24h: '12:00', closingTime24h: '03:00', hours: [], deliveryFee: 250, minOrder: 500, deliveryZones: [], deliveryEnabled,
    paymentSettings: { cod_enabled: cod, default_payment_method: null },
  });

  function renderSettings(deliveryEnabled: boolean, cod: boolean) {
    const ws = workspace(deliveryEnabled, cod);
    useWorkspaceStore.setState({
      currentWorkspace: ws as any,
      currentUser: { id: 'u1', name: 'Owner', email: 'o@x.com', role: 'owner' } as any,
      setWorkspace: (updated: any) => useWorkspaceStore.setState((s) => ({ currentWorkspace: { ...s.currentWorkspace, ...updated } })),
      setUser: vi.fn(),
    });
    vi.mocked(workspaceApi.getWorkspace).mockResolvedValue(ws as any);
    vi.mocked(workspaceApi.updateWorkspace).mockResolvedValue(ws as any);
    vi.mocked(workspaceApi.getTableOrderingSettings).mockResolvedValue({ enabled: false, tables: [] } as any);
    vi.mocked(workspaceApi.getStorefrontDomain).mockResolvedValue({ domain: null } as any);
    return render(
      <QueryClientProvider client={newClient()}>
        <MemoryRouter initialEntries={['/']}><Routes><Route path="/" element={<SettingsPage />} /></Routes></MemoryRouter>
      </QueryClientProvider>,
    );
  }

  async function openPayments() {
    const tab = await screen.findByRole('tab', { name: 'Payments' });
    fireEvent.mouseDown(tab);
    fireEvent.click(tab);
    return screen.findByRole('switch', { name: 'Cash on Delivery' });
  }

  it('the switch is on and locked while home delivery is on, even if it was saved as off', async () => {
    renderSettings(true, false);
    const cod = await openPayments();

    expect(cod.getAttribute('aria-checked')).toBe('true');
    expect(cod.hasAttribute('disabled')).toBe(true);
    expect(screen.getByTestId('cod-always-on-note').textContent).toContain('Always on while Home Delivery is on');
  });

  it('is free to switch when the restaurant does not deliver', async () => {
    renderSettings(false, false);
    const cod = await openPayments();

    expect(cod.getAttribute('aria-checked')).toBe('false');
    expect(cod.hasAttribute('disabled')).toBe(false);
    expect(screen.queryByTestId('cod-always-on-note')).toBeNull();

    fireEvent.click(cod);
    expect(cod.getAttribute('aria-checked')).toBe('true');
  });

  it('saves cash on delivery as on while home delivery is on', async () => {
    renderSettings(true, false);
    await openPayments();

    fireEvent.change(screen.getByPlaceholderText(/receipt\/screenshot/i) as HTMLElement, { target: { value: 'Pay on arrival' } });
    fireEvent.click(screen.getByRole('button', { name: /Save Payment Settings/i }));

    await waitFor(() => expect(workspaceApi.updateWorkspace).toHaveBeenCalled());
    const payload = vi.mocked(workspaceApi.updateWorkspace).mock.calls[0][0] as any;
    expect(payload.paymentSettings.cod_enabled).toBe(true);
  });
});

// ---------------------------------------------------------------- 5. order alerts
describe('alerts say which table a dine-in order is for', () => {
  const order = (over: Partial<Order> = {}): Order => ({
    id: 'o1', orderNumber: '#OP-0002', customerId: 'c', customerName: 'Guest', customerPhone: '', deliveryAddress: '', area: '', status: 'new',
    items: [{ id: 'i', menuItemId: 'm', name: 'Zinger', price: 550, quantity: 1 }], subtotal: 550, deliveryFee: 0, discount: 0, total: 550,
    paymentMethod: 'cod', paymentStatus: 'pending', createdAt: new Date().toISOString(), updatedAt: new Date().toISOString(),
    source: 'qr_menu', fulfillmentType: 'dine_in', tableNumber: '5', ...over,
  } as Order);

  it('a single new dine-in order is announced with its table', () => {
    expect(alertPhrase([{ key: 'order:o1', kind: 'order', order: order() }])).toBe('New dine-in order for table 5!');
    expect(alertPhrase([{ key: 'order:o1', kind: 'order', order: order({ tableNumber: '05' }) }])).toBe('New dine-in order for table 5!');
    expect(alertPhrase([{ key: 'order:o1', kind: 'order', order: order({ tableNumber: undefined }) }])).toBe('New dine-in order!');
  });

  it('every other alert keeps its standard phrase', () => {
    expect(alertPhrase([{ key: 'order:o1', kind: 'order', order: order({ fulfillmentType: 'delivery', tableNumber: undefined }) }])).toBeUndefined();
    expect(alertPhrase([{ key: 'payment:o1', kind: 'payment', order: order() }])).toBeUndefined();
    expect(alertPhrase([
      { key: 'order:o1', kind: 'order', order: order() },
      { key: 'order:o2', kind: 'order', order: order({ id: 'o2', tableNumber: '6' }) },
    ])).toBeUndefined();
    expect(alertPhrase([])).toBeUndefined();
  });

  describe('the popup', () => {
    let play: ReturnType<typeof vi.spyOn>;
    beforeEach(() => {
      vi.useFakeTimers();
      alertData.orders = [];
      alertData.conversations = [];
      alertData.ordersOptions = [];
      alertData.inboxOptions = [];
      sessionStorage.clear();
      document.title = 'OrderPilot';
      play = vi.spyOn(soundAlertService, 'playAlert').mockResolvedValue('played');
      vi.spyOn(soundAlertService, 'isEnabled').mockReturnValue(true);
    });
    afterEach(() => {
      Object.defineProperty(document, 'hidden', { configurable: true, value: false });
    });

    const mount = () => render(<MemoryRouter><OrderAlertCenter /></MemoryRouter>);

    it('a new table order rings and says the table', async () => {
      alertData.orders = [order()];
      mount();
      await act(async () => { await vi.advanceTimersByTimeAsync(0); });

      expect(play).toHaveBeenCalledWith('order', { speak: true, phrase: 'New dine-in order for table 5!' });
    });

    it('a delivery order rings exactly as before (standard phrase)', async () => {
      alertData.orders = [order({ fulfillmentType: 'delivery', tableNumber: undefined, source: 'whatsapp' })];
      mount();
      await act(async () => { await vi.advanceTimersByTimeAsync(0); });

      expect(play).toHaveBeenLastCalledWith('order', { speak: true });
    });

    it('keeps asking the server for new orders and chats while its tab is in the background', async () => {
      mount();
      await act(async () => { await vi.advanceTimersByTimeAsync(0); });

      // The one owner of the shared orders poll: every 3 s on screen, every 5 s in a background tab (no slower than before).
      expect(alertData.ordersOptions.at(-1)).toMatchObject({ limit: 100, pollingInterval: 3000, backgroundPollingInterval: 5000, pollInBackground: true });
      expect(alertData.inboxOptions.at(-1)).toMatchObject({ polling: true, pollInBackground: true });
    });

    it('shows how many things are waiting in the tab title while the tab is in the background', async () => {
      Object.defineProperty(document, 'hidden', { configurable: true, value: true });
      alertData.orders = [order(), order({ id: 'o2', tableNumber: '6' })];
      mount();
      await act(async () => { await vi.advanceTimersByTimeAsync(0); });

      expect(document.title).toBe('(2) OrderPilot');

      Object.defineProperty(document, 'hidden', { configurable: true, value: false });
      await act(async () => { document.dispatchEvent(new Event('visibilitychange')); });
      expect(document.title).toBe('OrderPilot');
    });
  });
});

describe('useOrders can keep polling in a background tab', () => {
  const api = vi.mocked(ordersApi);

  function setHidden(hidden: boolean) {
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: hidden ? 'hidden' : 'visible' });
    Object.defineProperty(document, 'hidden', { configurable: true, value: hidden });
    document.dispatchEvent(new Event('visibilitychange'));
  }

  beforeEach(() => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    useWorkspaceStore.setState({ currentWorkspace: { id: 'biz_1' } as any });
    api.getOrders.mockResolvedValue([] as any);
  });
  afterEach(() => setHidden(false));

  const wrapper = ({ children }: { children: React.ReactNode }) => <QueryClientProvider client={newClient()}>{children}</QueryClientProvider>;

  it('a normal list stops asking while the tab is hidden', async () => {
    renderHook(() => useOrders({ pollingInterval: 1000, limit: 7 }), { wrapper });
    await act(async () => { await vi.advanceTimersByTimeAsync(50); });
    setHidden(true);
    const before = api.getOrders.mock.calls.length;

    await act(async () => { await vi.advanceTimersByTimeAsync(5000); });

    expect(api.getOrders.mock.calls.length).toBe(before);
  });

  it('with pollInBackground it keeps asking while the tab is hidden', async () => {
    renderHook(() => useOrders({ pollingInterval: 1000, limit: 7, pollInBackground: true }), { wrapper });
    await act(async () => { await vi.advanceTimersByTimeAsync(50); });
    setHidden(true);
    const before = api.getOrders.mock.calls.length;

    await act(async () => { await vi.advanceTimersByTimeAsync(5000); });

    expect(api.getOrders.mock.calls.length).toBeGreaterThanOrEqual(before + 4);
  });
});
