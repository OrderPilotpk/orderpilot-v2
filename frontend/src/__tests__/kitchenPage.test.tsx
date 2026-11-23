// @vitest-environment jsdom
import { render, screen, fireEvent, cleanup } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { KitchenPage } from '../features/kitchen/KitchenPage';
import { kitchenApi, type KitchenOrder } from '../api/kitchen.api';
import { ordersApi } from '../api/orders.api';
import { useWorkspaceStore } from '../store/workspace.store';

vi.mock('../api/kitchen.api', () => ({ kitchenApi: { list: vi.fn() } }));
vi.mock('../api/orders.api', () => ({ ordersApi: { startPreparing: vi.fn(), markReady: vi.fn() } }));

const mockKitchenApi = vi.mocked(kitchenApi);
const mockOrdersApi = vi.mocked(ordersApi);
const now = new Date().toISOString();
const ticket = (id: string, status: KitchenOrder['status'], fulfillmentType: KitchenOrder['fulfillmentType']): KitchenOrder => ({
  id, orderNumber: `#OP-${id}`, status, fulfillmentType, tableNumber: fulfillmentType === 'dine_in' ? '4' : null,
  source: 'qr_menu', placedAt: now, createdAt: now,
  items: [{ id: `item-${id}`, name: 'Zinger Burger', quantity: 2, variant: 'Large', addOns: ['Cheese'], specialInstructions: 'NO MAYO' }],
  orderNote: 'Extra spicy please',
});

const sampleOrders = [
  ticket('confirmed', 'confirmed', 'dine_in'),
  ticket('preparing', 'preparing', 'pickup'),
  ticket('ready', 'ready', 'delivery'),
  ticket('new', 'new', 'dine_in'),
  ticket('pending', 'pending', 'dine_in'),
];

function renderKitchenPage() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><KitchenPage /></QueryClientProvider>);
}

beforeEach(() => {
  useWorkspaceStore.setState({
    currentWorkspace: { id: 'biz-1', name: 'Karachi Diner', slug: 'karachi-diner', vertical: 'restaurant', city: 'Karachi', area: 'Clifton', address: 'Main Blvd', phone: '03001234567', whatsappPhone: '03001234567', whatsappConnected: true, currency: 'PKR', timezone: 'Asia/Karachi' },
    currentUser: { id: 'usr-1', name: 'Chef Ali', email: 'chef@karachidiner.com', role: 'operator', avatarUrl: '', is_superadmin: false },
  });
  mockKitchenApi.list.mockResolvedValue(sampleOrders);
  mockOrdersApi.startPreparing.mockResolvedValue({ ...sampleOrders[0], status: 'preparing' } as any);
  mockOrdersApi.markReady.mockResolvedValue({ ...sampleOrders[1], status: 'ready' } as any);
});

afterEach(() => { cleanup(); vi.clearAllMocks(); });

describe('KitchenPage preparation workspace', () => {
  it('renders exactly the three preparation lanes and excludes New and pending tickets', async () => {
    renderKitchenPage();
    expect(await screen.findByText('#OP-confirmed')).toBeTruthy();
    expect(screen.getByText('To prepare')).toBeTruthy();
    expect(screen.getByText('Preparing')).toBeTruthy();
    expect(screen.getByText('Ready')).toBeTruthy();
    expect(screen.queryByText('#OP-new')).toBeNull();
    expect(screen.queryByText('#OP-pending')).toBeNull();
    expect(screen.queryByText('New Ticket')).toBeNull();
  });

  it('keeps the dedicated dashboard kitchen API and auto-refresh wording', async () => {
    renderKitchenPage();
    await screen.findByText('#OP-confirmed');
    expect(mockKitchenApi.list).toHaveBeenCalled();
    expect(screen.getByTestId('kitchen-summary').textContent).toContain('updates every 3 seconds');
  });

  it('preserves kitchen-safe ticket content and opens the kitchen ticket drawer', async () => {
    renderKitchenPage();
    fireEvent.click(await screen.findByText('#OP-confirmed'));
    expect(await screen.findByText(/Kitchen Ticket #OP-confirmed/i)).toBeTruthy();
    expect(screen.getAllByText('Variant: Large').length).toBeGreaterThanOrEqual(1);
    expect(screen.getByText('Add-ons:')).toBeTruthy();
    expect(screen.getAllByText('Special instruction').length).toBeGreaterThanOrEqual(1);
    expect(screen.queryByText(/Payment Details|Customer Phone|Total Amount|Receipt Proof/i)).toBeNull();
  });

  it('offers only Start Preparing and Mark Ready for active preparation tickets', async () => {
    renderKitchenPage();
    fireEvent.click(await screen.findByText('#OP-confirmed'));
    expect(await screen.findByRole('button', { name: 'Start preparing' })).toBeTruthy();
    expect(screen.queryByRole('button', { name: /confirm|cancel|complete|serve|picked up|rider|dispatch/i })).toBeNull();
    fireEvent.click(screen.getByText('#OP-preparing'));
    expect(await screen.findByRole('button', { name: 'Mark ready' })).toBeTruthy();
  });

  it('keeps Ready passive with fulfillment-aware wording', async () => {
    renderKitchenPage();
    expect((await screen.findAllByText('Waiting for dispatch')).length).toBeGreaterThanOrEqual(1);
    fireEvent.click(screen.getByText('#OP-ready'));
    expect((await screen.findAllByText('Waiting for dispatch')).length).toBeGreaterThanOrEqual(2);
    expect(screen.queryByText(/Served|Picked Up|Handed to Rider|Complete Order/i)).toBeNull();
  });
});
