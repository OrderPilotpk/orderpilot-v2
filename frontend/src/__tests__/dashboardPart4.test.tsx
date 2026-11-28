// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { URL as NodeURL } from 'node:url';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';

import {
  assistantSentence,
  assistantShare,
  averageOrder,
  comparisonNote,
  smallSampleNote,
} from '../features/analytics/analyticsModel';
import { RestaurantAnalytics } from '../features/analytics/RestaurantAnalytics';
import * as analyticsHook from '../hooks/useAnalytics';
import { DealsManagementSection } from '../features/catalog/DealsManagementSection';
import * as dealsHook from '../hooks/useDeals';
import * as catalogHook from '../hooks/useCatalog';
import { workspaceApi } from '../api/workspace.api';
import { SettingsPage } from '../features/settings/SettingsPage';
import { useWorkspaceStore } from '../store/workspace.store';

vi.mock('recharts', () => ({
  ResponsiveContainer: ({ children }: any) => <div data-testid="chart">{children}</div>,
  BarChart: ({ children }: any) => <div>{children}</div>,
  Bar: () => null, XAxis: () => null, YAxis: () => null, Tooltip: () => null, CartesianGrid: () => null,
}));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../api/workspace.api', () => ({
  workspaceApi: {
    getWorkspace: vi.fn(),
    updateWorkspace: vi.fn(),
    getTableOrderingSettings: vi.fn(),
    getStorefrontDomain: vi.fn(),
  },
}));
const wa = vi.hoisted(() => ({ status: 'disconnected', disconnect: vi.fn() }));
vi.mock('../hooks/useWhatsAppConnection', () => ({
  useWhatsAppConnection: () => ({
    connection: { status: wa.status, transport: 'meta_cloud', features: { baileys_gateway: false, meta_cloud_api: true } },
    connect: vi.fn(), reconnect: vi.fn(), disconnect: wa.disconnect,
    isConnecting: false, isReconnecting: false, isDisconnecting: false, errorMessage: null,
  }),
}));
vi.mock('../hooks/useMetaEmbeddedSignup', () => ({
  useMetaEmbeddedSignup: () => ({ isConnecting: false, error: null, launchSignup: vi.fn(), cancelSignup: vi.fn(), switchToBaileys: vi.fn() }),
}));

class ResizeObserverStub { observe() {} unobserve() {} disconnect() {} }
vi.stubGlobal('ResizeObserver', ResizeObserverStub);

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

/* ----------------------------------------------------------------------------------------------------------------- */
describe('analytics figures are never invented', () => {
  it('shows the assistant share only with a real base, and never a contradictory pair', () => {
    expect(assistantShare(null, null)).toBeNull();
    expect(assistantShare(100, null)).toBeNull();
    expect(assistantShare(100, 20)).toBeNull(); // does not add up: not shown
    expect(assistantShare(100, 0)).toEqual({ assistant: 100, staff: 0 });
    expect(assistantShare(73, 27)).toEqual({ assistant: 73, staff: 27 });
  });

  it('says "no reply yet" instead of a rate when nothing was answered', () => {
    expect(assistantSentence(null, 2, 'today')).toBe('2 WhatsApp chats had messages today, but no reply was sent yet.');
    expect(assistantSentence(null, 0, '7days')).toBe('No WhatsApp chats the last 7 days.');
    expect(assistantSentence({ assistant: 100, staff: 0 }, 2, 'today')).toMatch(/every chat that got a reply.*Based on 2 chats/);
    expect(smallSampleNote(2)).toMatch(/few chats/);
    expect(smallSampleNote(40)).toBeNull();
  });

  it('compares only when the server sent a real change and the period has a previous one', () => {
    expect(comparisonNote(12, 'positive', '7days')).toBe('12% more than the previous 7 days');
    expect(comparisonNote(-8, 'negative', 'today', { up: 'higher', down: 'lower' })).toBe('8% lower than yesterday');
    expect(comparisonNote(0, 'neutral', 'today')).toBeNull();
    expect(comparisonNote(null, undefined, 'today')).toBeNull();
    expect(comparisonNote(40, 'new_activity', 'today')).toBeNull();
    expect(comparisonNote(15, 'positive', 'all')).toBeNull();
  });

  it('averages only over settled orders', () => {
    expect(averageOrder(5000, 0)).toBeNull();
    expect(averageOrder(5000, 4)).toBe(1250);
  });
});

function mockAnalytics(data: any, preset = 'today') {
  vi.spyOn(analyticsHook, 'useAnalytics').mockReturnValue({ data, isLoading: false, error: null, refetch: vi.fn(), filter: { preset } } as any);
}
const quietDay = {
  revenueToday: 0, revenueYesterday: 0, revenueChangePct: null, revenueState: 'zero_activity',
  ordersToday: 0, activeOrders: 0, deliveredToday: 0, settledOrdersCount: 0, totalConversations: 2,
  avgFulfillmentMinutes: null, aiHandledPercentage: null, humanTakeoverPercentage: null,
  ordersOverTime: [{ time: '12 PM', orders: 0, revenue: 0 }], topItems: [], channelSplit: [],
};

describe('the analytics screen', () => {
  it('explains empty charts and shows no rate or average without data', () => {
    mockAnalytics(quietDay);
    render(<RestaurantAnalytics />);
    expect(screen.getByTestId('analytics-orders-empty').textContent).toMatch(/No orders today\..*Try a longer period/);
    expect(screen.getByTestId('analytics-channels-empty').textContent).toMatch(/nothing to split by channel/);
    expect(screen.getByTestId('analytics-top-items-empty').textContent).toMatch(/No dishes sold today/);
    expect(screen.getByTestId('analytics-average').textContent).toBe('—');
    expect(screen.getByTestId('analytics-assistant-sentence').textContent).toMatch(/no reply was sent yet/);
    expect(screen.queryByTestId('analytics-assistant-bar')).toBeNull();
    expect(screen.queryByText(/%/)).toBeNull();
    expect(screen.queryByTestId('chart')).toBeNull();
  });

  it('shows one chart and plain figures with their period when there is data', () => {
    mockAnalytics({
      ...quietDay,
      revenueToday: 18400, revenueChangePct: 12, revenueState: 'positive', ordersToday: 9, deliveredToday: 7, activeOrders: 2, settledOrdersCount: 8,
      aiHandledPercentage: 80, humanTakeoverPercentage: 20, totalConversations: 25, avgFulfillmentMinutes: 24,
      ordersOverTime: [{ time: '12 PM', orders: 3, revenue: 6100 }, { time: '1 PM', orders: 6, revenue: 12300 }],
      channelSplit: [{ channel: 'WhatsApp', count: 6, percentage: 67, color: '#000' }, { channel: 'Web menu', count: 3, percentage: 33, color: '#000' }],
      topItems: [{ name: 'Zinger Burger', count: 11, revenue: 7150 }],
    }, '7days');
    render(<RestaurantAnalytics />);
    expect(screen.getAllByTestId('chart')).toHaveLength(1);
    expect(screen.getByTestId('analytics-sales-note').textContent).toBe('12% higher than the previous 7 days. Settled orders only.');
    expect(screen.getByTestId('analytics-orders-note').textContent).toBe('7 completed · 2 in progress now');
    expect(screen.getByTestId('analytics-average').textContent).toBe('PKR 2,300');
    expect(screen.getByTestId('analytics-assistant-sentence').textContent).toMatch(/80% of chats on its own\. Staff replied in 20%/);
    expect(screen.queryByTestId('analytics-small-sample')).toBeNull();
    const channels = within(screen.getByTestId('analytics-channels'));
    expect(channels.getByText('WhatsApp')).toBeTruthy();
  });
});

/* ----------------------------------------------------------------------------------------------------------------- */
function mockDeals(deals: any[]) {
  const createDealAsync = vi.fn().mockResolvedValue({ id: 'new' });
  vi.spyOn(dealsHook, 'useDeals').mockReturnValue({
    deals, groups: ['Special Deals'], isLoading: false, isError: false, error: null, refetch: vi.fn(),
    createDealAsync, isCreating: false, updateDealAsync: vi.fn(), isUpdating: false, deleteDealAsync: vi.fn(),
    bulkDeleteDeals: vi.fn(), toggleAvailability: vi.fn(), createGroupAsync: vi.fn(), renameGroupAsync: vi.fn(), deleteGroupAsync: vi.fn(),
  } as any);
  vi.spyOn(catalogHook, 'useCatalog').mockReturnValue({ categories: [], items: [{ id: 'i1', name: 'Zinger Burger', price: 550, isAvailable: true }] } as any);
  return createDealAsync;
}
const renderDeals = () => render(<QueryClientProvider client={new QueryClient()}><DealsManagementSection onBackToMenu={vi.fn()} /></QueryClientProvider>);

describe('deals: the list is the page, the editor is a sheet', () => {
  it('shows the list first and opens the editor only from New deal', () => {
    mockDeals([{ id: 'd1', name: 'Family Feast', price: 1950, original_price: 2190, savings: 240, is_available: true, group_name: 'Special Deals', items: [{ id: 'x', menu_item_id: 'i1', name: 'Zinger Burger', quantity: 2, price: 550 }] }]);
    renderDeals();
    expect(screen.getAllByTestId('deal-row')).toHaveLength(1);
    expect(screen.queryByTestId('deal-editor-sheet')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'New deal' }));
    expect(screen.getByTestId('deal-editor-sheet')).toBeTruthy();
  });

  it('pins Save outside the scrolling form and names every missing field', async () => {
    const create = mockDeals([]);
    renderDeals();
    fireEvent.click(screen.getByRole('button', { name: 'New deal' }));
    const form = document.getElementById('deal-form')!;
    const actions = screen.getByTestId('deal-editor-actions');
    expect(form.contains(actions)).toBe(false);
    expect(within(actions).getByTestId('deal-save').getAttribute('form')).toBe('deal-form');

    fireEvent.click(screen.getByTestId('deal-save'));
    await waitFor(() => expect(screen.getByTestId('deal-problems')).toBeTruthy());
    expect(screen.getByTestId('deal-problems').textContent).toMatch(/Add a name.*at least one dish.*deal price/);
    expect(document.getElementById('deal-name-error')?.textContent).toBe('Add a name for the deal.');
    expect(document.getElementById('deal-price-error')?.textContent).toBe('Add a deal price above zero.');
    expect(document.getElementById('deal-items-error')?.textContent).toBe('Add at least one dish to the deal.');
    expect(screen.getByLabelText('Name').getAttribute('aria-invalid')).toBe('true');
    expect(create).not.toHaveBeenCalled();
  });

  it('an empty menu of deals invites the first one', () => {
    mockDeals([]);
    renderDeals();
    expect(screen.getByTestId('deals-empty').textContent).toMatch(/No deals yet/);
    fireEvent.click(screen.getByRole('button', { name: 'Create your first deal' }));
    expect(screen.getByTestId('deal-editor-sheet')).toBeTruthy();
  });
});

/* ----------------------------------------------------------------------------------------------------------------- */
const workspace = {
  id: 'biz_1', name: 'Burger Barn', slug: 'burger-barn', vertical: 'restaurant', logoUrl: 'https://x/logo.png',
  phone: '+923001234567', whatsappPhone: '+923001234567', email: 'o@example.com', address: 'Main', city: 'Hyderabad',
  area: 'Latifabad', description: 'Best burgers', openingTime24h: '12:00', closingTime24h: '23:00', hours: [],
  deliveryFee: 150, minOrder: 500, deliveryZones: [], dineInEnabled: true,
  paymentSettings: { cod_enabled: true, default_payment_method: 'cod' },
};

function Where() {
  const location = useLocation();
  return <span data-testid="where">{location.search}</span>;
}
function renderSettings(entry = '/') {
  useWorkspaceStore.setState({
    currentWorkspace: workspace as any,
    currentUser: { id: 'u1', name: 'Owner', email: 'o@example.com', role: 'owner' } as any,
    setWorkspace: (updated: any) => useWorkspaceStore.setState((s) => ({ currentWorkspace: { ...s.currentWorkspace, ...updated } })),
    setUser: vi.fn(),
  });
  (workspaceApi.getWorkspace as any).mockResolvedValue(workspace);
  (workspaceApi.getTableOrderingSettings as any).mockResolvedValue({ enabled: true, tables: [] });
  (workspaceApi.getStorefrontDomain as any).mockResolvedValue({ domain: null });
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[entry]}>
        <Routes><Route path="/" element={<><SettingsPage /><Where /></>} /></Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('settings: one level of sections', () => {
  beforeEach(() => {
    wa.status = 'disconnected';
    wa.disconnect.mockReset();
    (workspaceApi.updateWorkspace as any).mockReset();
  });

  it('on phones shows the section list first, then one section with a way back', () => {
    renderSettings('/');
    const list = screen.getByTestId('settings-sections');
    const detail = screen.getByTestId('settings-detail');
    // No section chosen: phones see only the list.
    expect(list.className).not.toContain('max-lg:hidden');
    expect(detail.className).toContain('max-lg:hidden');
    expect(within(list).getAllByRole('tab').map((t) => t.getAttribute('aria-label'))).toEqual(
      ['Business profile', 'Table QR ordering', 'Kitchen displays', 'WhatsApp', 'Payments', 'AI preferences', 'Account'],
    );

    fireEvent.mouseDown(screen.getByRole('tab', { name: 'Payments' }));
    expect(screen.getByTestId('where').textContent).toBe('?tab=payments');
    expect(screen.getByTestId('settings-sections').className).toContain('max-lg:hidden');
    expect(screen.getByTestId('settings-detail').className).not.toContain('max-lg:hidden');

    fireEvent.click(screen.getByTestId('settings-back'));
    expect(screen.getByTestId('where').textContent).toBe('');
    expect(screen.getByTestId('settings-detail').className).toContain('max-lg:hidden');
  });

  it('says Saved, or why not, next to the section Save button', async () => {
    (workspaceApi.updateWorkspace as any).mockResolvedValueOnce(workspace);
    renderSettings('/?tab=payments');
    const save = await screen.findByRole('button', { name: /Save payment settings/i });
    const bar = save.closest('[data-testid="settings-save-bar"]') as HTMLElement;
    fireEvent.click(save);
    await waitFor(() => expect(within(bar).getByTestId('settings-saved').textContent).toMatch(/Saved/));

    (workspaceApi.updateWorkspace as any).mockRejectedValueOnce(new Error('The server is busy. Try again.'));
    fireEvent.click(save);
    await waitFor(() => expect(within(bar).getByTestId('settings-save-error').textContent).toBe('The server is busy. Try again.'));
    expect(within(bar).queryByTestId('settings-saved')).toBeNull();
  });

  it('asks before removing the logo', async () => {
    (workspaceApi.updateWorkspace as any).mockResolvedValue({ ...workspace, logoUrl: null });
    renderSettings('/?tab=profile');
    fireEvent.click(await screen.findByRole('button', { name: 'Remove logo' }));
    expect(workspaceApi.updateWorkspace).not.toHaveBeenCalled();
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByText('Remove your logo?')).toBeTruthy();
    fireEvent.click(within(dialog).getByRole('button', { name: 'Remove logo' }));
    await waitFor(() => expect(workspaceApi.updateWorkspace).toHaveBeenCalledWith({ logoUrl: null }));
  });

  it('asks before disconnecting WhatsApp', async () => {
    wa.status = 'connected';
    renderSettings('/?tab=whatsapp');
    fireEvent.click(await screen.findByRole('button', { name: 'Disconnect WhatsApp' }));
    expect(wa.disconnect).not.toHaveBeenCalled();
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByText('Disconnect WhatsApp?')).toBeTruthy();
    fireEvent.click(within(dialog).getByRole('button', { name: 'Disconnect WhatsApp' }));
    await waitFor(() => expect(wa.disconnect).toHaveBeenCalledTimes(1));
  });
});

/* ----------------------------------------------------------------------------------------------------------------- */
describe('part 4 files use the design tokens', () => {
  const files = [
    'features/analytics/RestaurantAnalytics.tsx',
    'features/analytics/analyticsModel.ts',
    'features/catalog/DealsManagementSection.tsx',
    'features/settings/SettingsPage.tsx',
    'features/settings/KitchenDisplaysSection.tsx',
    'features/settings/StorefrontCustomDomainSection.tsx',
    'features/settings/components/DeliveryZonesManager.tsx',
  ];
  const read = (file: string) => readFileSync(new NodeURL(`../${file}`, import.meta.url), 'utf8');

  for (const file of files) it(`${file} has no uppercase labels, direct green classes or transition-all`, () => {
    const source = read(file);
    expect(source).not.toMatch(/\buppercase\b/);
    expect(source).not.toMatch(/\btracking-wide(r|st)?\b/);
    expect(source).not.toMatch(/\b(text|bg|border|ring)-(green|emerald)-\d/);
    expect(source).not.toMatch(/\btransition-all\b/);
  });

  for (const file of files) it(`${file} has no raw hex colours outside the printed QR standee sheet`, () => {
    let source = read(file);
    // The printed standee sheet is a separate print window that does not load the app's stylesheet: its colours stay literal.
    source = source.replace(/<style>[\s\S]*?<\/style>/g, '');
    expect(source.match(/#[0-9a-fA-F]{6}\b/g) ?? []).toEqual([]);
  });
});
