// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { OrdersPage } from '../features/orders/OrdersPage';
import { useOrders } from '../hooks/useOrders';
import type { Order } from '../types';

const orders: Order[] = [
  { id: 'active-receipt', orderNumber: '#ACTIVE', customerId: 'c1', customerName: 'Active', customerPhone: '', deliveryAddress: '', area: '', status: 'new', paymentStatus: 'awaiting_receipt', paymentMethod: 'easypaisa', fulfillmentType: 'delivery', source: 'web', items: [], subtotal: 0, deliveryFee: 0, discount: 0, total: 0, createdAt: new Date().toISOString(), updatedAt: new Date().toISOString() },
  { id: 'cancelled-receipt', orderNumber: '#CANCELLED', customerId: 'c2', customerName: 'Cancelled', customerPhone: '', deliveryAddress: '', area: '', status: 'cancelled', paymentStatus: 'awaiting_receipt', paymentMethod: 'easypaisa', fulfillmentType: 'delivery', source: 'web', items: [], subtotal: 0, deliveryFee: 0, discount: 0, total: 0, createdAt: new Date().toISOString(), updatedAt: new Date().toISOString() },
];

vi.mock('../hooks/useOrders', () => ({ useOrders: vi.fn() }));
vi.mock('../store/ui.store', () => ({ useUIStore: () => ({ setQuickOrderModalOpen: vi.fn() }) }));
vi.mock('../store/workspace.store', () => ({ useWorkspaceStore: () => ({ currentWorkspace: { whatsappConnected: true } }) }));
vi.mock('../store/dateFilter.store', () => ({ useDateFilterStore: () => ({ isDateInFilter: () => true, getFilter: () => ({ startDate: '2026-10-01', endDate: '2026-10-07' }) }) }));
vi.mock('../features/orders/OrdersKanban', () => ({ OrdersKanban: ({ quickView }: { quickView: string }) => <div data-testid="kanban-view">{quickView}</div> }));
vi.mock('../features/orders/OrdersTable', () => ({ OrdersTable: () => <div /> }));
vi.mock('../features/orders/QuickOrderModal', () => ({ QuickOrderModal: () => null }));
vi.mock('../features/orders/TableRequestsPanel', () => ({
  TableRequestsPanel: () => null,
  tableRequestsQuery: () => ({ queryKey: ['table-service-requests'], queryFn: async () => [] }),
  orderChangeRequestsQuery: () => ({ queryKey: ['order-change-requests'], queryFn: async () => [] }),
}));
vi.mock('../features/orders/OpenTablesPanel', () => ({ OpenTablesPanel: () => null, openTablesQuery: () => ({ queryKey: ['open-table-sessions'], queryFn: async () => [] }) }));

// The page reads the table panels' queries (it draws the board after their first answer), so it needs a query client.
const renderPage = () => render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><OrdersPage /></QueryClientProvider>);

describe('Orders quick views', () => {
  const mockUseOrders = vi.mocked(useOrders);

  afterEach(() => cleanup());

  beforeEach(() => {
    vi.clearAllMocks();
    mockUseOrders.mockReturnValue({ orders, isLoading: false, error: null, refetch: vi.fn() } as unknown as ReturnType<typeof useOrders>);
  });

  it('draws the board only after the table panels above it have answered, so they cannot push it down (layout shift)', async () => {
    renderPage();
    expect(screen.queryByTestId('kanban-view')).toBeNull();
    expect(await screen.findByTestId('kanban-view')).toBeTruthy();
  });

  it('has no quick view tabs: payment lanes live on the board, rarer lists sit in one View menu', async () => {
    renderPage();

    expect(screen.queryByText('Quick Views')).toBeNull();
    expect(screen.queryByRole('button', { name: /awaiting receipt/i })).toBeNull();
    expect(screen.queryByRole('button', { name: /verify payment/i })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Show more quick views' })).toBeNull();
    expect((await screen.findByTestId('kanban-view')).textContent).toBe('all');
  });

  it('keeps filters behind one Filters button, lists Cancelled and the payment problems with counts, and says what is active', async () => {
    renderPage();

    // Closed by default: nothing narrows the board and no filter control is on screen.
    expect(screen.queryByRole('group', { name: 'Order filters' })).toBeNull();
    expect(screen.queryByTestId('orders-active-filters')).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: /^Filters/ }));
    const show = screen.getByLabelText('Show') as HTMLSelectElement;
    expect(Array.from(show.options).map((option) => option.textContent)).toEqual(['Active board', 'Cancelled (1)', 'Payment rejected (0)', 'Payment failed (0)']);

    fireEvent.change(show, { target: { value: 'cancelled' } });
    expect((await screen.findByTestId('kanban-view')).textContent).toBe('cancelled');
    // The closed panel must not hide an active filter: it is summarised in words and counted on the button.
    expect(screen.getByTestId('orders-active-filters').textContent).toContain('Cancelled');
    expect(screen.getByRole('button', { name: 'Filters (1)' })).toBeTruthy();

    fireEvent.click(screen.getByRole('button', { name: 'Clear filters' }));
    expect(screen.getByTestId('kanban-view').textContent).toBe('all');
    expect(screen.queryByTestId('orders-active-filters')).toBeNull();
  });

  it('counts source and type filters together and clears them in one press', () => {
    renderPage();

    fireEvent.click(screen.getByRole('button', { name: /^Filters/ }));
    fireEvent.change(screen.getByLabelText('Source'), { target: { value: 'web' } });
    fireEvent.change(screen.getByLabelText('Type'), { target: { value: 'delivery' } });

    expect(screen.getByRole('button', { name: 'Filters (2)' })).toBeTruthy();
    expect(screen.getByTestId('orders-active-filters').textContent).toContain('Web store · Delivery');

    fireEvent.click(screen.getByRole('button', { name: 'Clear filters' }));
    expect((screen.getByLabelText('Source') as HTMLSelectElement).value).toBe('all');
    expect((screen.getByLabelText('Type') as HTMLSelectElement).value).toBe('all');
  });

  it('passes the selected Orders date range to the canonical list query', () => {
    renderPage();

    expect(mockUseOrders).toHaveBeenCalledWith(expect.objectContaining({
      startDate: '2026-10-01',
      endDate: '2026-10-07',
      pollingInterval: 3000,
    }));
  });
});
