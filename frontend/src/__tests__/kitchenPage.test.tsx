// @vitest-environment jsdom
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { KitchenPage } from '../features/kitchen/KitchenPage';
import { kitchenApi, type KitchenOrder } from '../api/kitchen.api';
import { useWorkspaceStore } from '../store/workspace.store';

vi.mock('../api/kitchen.api', () => ({
  kitchenApi: {
    list: vi.fn(),
    handoff: vi.fn(),
  },
}));

vi.mock('../api/orders.api', () => ({
  ordersApi: {
    confirm: vi.fn(),
    startPreparing: vi.fn(),
    markReady: vi.fn(),
  },
}));

const mockKitchenApi = vi.mocked(kitchenApi);

const sampleOrders: KitchenOrder[] = [
  {
    id: 'k-1',
    orderNumber: '#OP-101',
    status: 'new',
    fulfillmentType: 'dine_in',
    tableNumber: '4',
    source: 'qr_menu',
    placedAt: new Date().toISOString(),
    createdAt: new Date().toISOString(),
    kitchenHandedOffAt: null,
    orderNote: 'Extra spicy please',
    items: [
      {
        id: 'ki-1',
        name: 'Zinger Burger',
        quantity: 2,
        specialInstructions: 'NO MAYO',
      },
    ],
  },
  {
    id: 'k-2',
    orderNumber: '#OP-102',
    status: 'ready',
    fulfillmentType: 'dine_in',
    tableNumber: '4',
    source: 'qr_menu',
    placedAt: new Date().toISOString(),
    createdAt: new Date().toISOString(),
    kitchenHandedOffAt: null,
    items: [
      {
        id: 'ki-2',
        name: 'Loaded Fries',
        quantity: 1,
      },
    ],
  },
  {
    id: 'k-3',
    orderNumber: '#OP-103',
    status: 'ready',
    fulfillmentType: 'delivery',
    source: 'web',
    placedAt: new Date().toISOString(),
    createdAt: new Date().toISOString(),
    kitchenHandedOffAt: null,
    items: [
      {
        id: 'ki-3',
        name: 'Club Sandwich',
        quantity: 1,
      },
    ],
  },
];

const renderKitchenPage = () => {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={client}>
      <KitchenPage />
    </QueryClientProvider>
  );
};

beforeEach(() => {
  useWorkspaceStore.setState({
    currentWorkspace: {
      id: 'biz-1',
      name: 'Karachi Diner',
      slug: 'karachi-diner',
      vertical: 'restaurant',
      city: 'Karachi',
      area: 'Clifton',
      address: 'Main Blvd',
      phone: '03001234567',
      whatsappPhone: '03001234567',
      whatsappConnected: true,
      currency: 'PKR',
      timezone: 'Asia/Karachi',
    },
    currentUser: {
      id: 'usr-1',
      name: 'Chef Ali',
      email: 'chef@karachidiner.com',
      role: 'operator',
      avatarUrl: '',
      is_superadmin: false,
    },
  });
  mockKitchenApi.list.mockResolvedValue(sampleOrders);
  mockKitchenApi.handoff.mockResolvedValue({
    id: 'k-2',
    orderNumber: '#OP-102',
    status: 'ready',
    fulfillmentType: 'dine_in',
    tableNumber: '4',
    source: 'qr_menu',
    placedAt: new Date().toISOString(),
    createdAt: new Date().toISOString(),
    kitchenHandedOffAt: new Date().toISOString(),
    items: [],
  });
});

afterEach(() => {
  cleanup();
  vi.clearAllMocks();
});

describe('KitchenPage & Kitchen Ticket Drawer', () => {
  it('loads and displays tickets from dedicated kitchen API', async () => {
    renderKitchenPage();

    expect(mockKitchenApi.list).toHaveBeenCalled();
    expect(await screen.findByText('#OP-101')).toBeTruthy();
    expect(screen.getAllByText('Table 4').length).toBeGreaterThanOrEqual(1);
    expect(screen.getByText('Zinger Burger')).toBeTruthy();
  });

  it('displays special instructions prominently on card', async () => {
    renderKitchenPage();

    expect(await screen.findByText('#OP-101')).toBeTruthy();
    expect(screen.getAllByText('SPECIAL INSTRUCTION').length).toBeGreaterThanOrEqual(1);
    expect(screen.getByText('NO MAYO')).toBeTruthy();
    expect(screen.getByText('Extra spicy please')).toBeTruthy();
  });

  it('clicking card opens dedicated KitchenTicketDrawer, not OrderDetailDrawer', async () => {
    renderKitchenPage();

    const card = await screen.findByText('#OP-101');
    fireEvent.click(card);

    // Kitchen drawer displays "Kitchen Ticket #OP-101"
    expect(await screen.findByText(/Kitchen Ticket/i)).toBeTruthy();
    expect(screen.getByText(/Food Items/i)).toBeTruthy();

    // Must NOT have financial/payment/customer PII fields
    expect(screen.queryByText(/Payment Details/i)).toBeNull();
    expect(screen.queryByText(/Customer Phone/i)).toBeNull();
    expect(screen.queryByText(/Total Amount/i)).toBeNull();
    expect(screen.queryByText(/Receipt Proof/i)).toBeNull();
  });

  it('renders correct handoff button label per fulfillment type', async () => {
    renderKitchenPage();

    expect(await screen.findByText('#OP-102')).toBeTruthy();
    expect(screen.getByText('#OP-103')).toBeTruthy();

    // Dine-In ready card shows "Served"
    expect(screen.getByRole('button', { name: 'Served' })).toBeTruthy();

    // Delivery ready card shows "Handed to Rider"
    expect(screen.getByRole('button', { name: 'Handed to Rider' })).toBeTruthy();
  });

  it('clicking handoff triggers kitchenApi.handoff without completing order', async () => {
    renderKitchenPage();

    const servedBtn = await screen.findByRole('button', { name: 'Served' });
    fireEvent.click(servedBtn);

    await waitFor(() => {
      expect(mockKitchenApi.handoff).toHaveBeenCalledWith('k-2');
    });
  });
});
