// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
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
vi.mock('../features/orders/TableRequestsPanel', () => ({ TableRequestsPanel: () => null }));

describe('Orders quick views', () => {
  const mockUseOrders = vi.mocked(useOrders);

  afterEach(() => cleanup());

  beforeEach(() => {
    vi.clearAllMocks();
    mockUseOrders.mockReturnValue({ orders, isLoading: false, error: null, refetch: vi.fn() } as unknown as ReturnType<typeof useOrders>);
  });

  it('has no quick view tabs: payment lanes live on the board, rarer lists sit in one View menu', () => {
    render(<OrdersPage />);

    expect(screen.queryByText('Quick Views')).toBeNull();
    expect(screen.queryByRole('button', { name: /awaiting receipt/i })).toBeNull();
    expect(screen.queryByRole('button', { name: /verify payment/i })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Show more quick views' })).toBeNull();
    expect(screen.getByTestId('kanban-view').textContent).toBe('all');
  });

  it('lists Cancelled and the payment problems in the View menu, with counts, and selects them', () => {
    render(<OrdersPage />);

    fireEvent.click(screen.getByRole('button', { name: /View: All/i }));
    expect(screen.getByRole('option', { name: 'Cancelled (1)' })).toBeTruthy();
    expect(screen.getByRole('option', { name: 'Payment rejected (0)' })).toBeTruthy();
    expect(screen.getByRole('option', { name: 'Payment failed (0)' })).toBeTruthy();

    fireEvent.click(screen.getByRole('option', { name: 'Cancelled (1)' }));
    expect(screen.getByTestId('kanban-view').textContent).toBe('cancelled');

    fireEvent.click(screen.getByRole('button', { name: 'Clear Filters' }));
    expect(screen.getByTestId('kanban-view').textContent).toBe('all');
  });

  it('passes the selected Orders date range to the canonical list query', () => {
    render(<OrdersPage />);

    expect(mockUseOrders).toHaveBeenCalledWith(expect.objectContaining({
      startDate: '2026-10-01',
      endDate: '2026-10-07',
      pollingInterval: 3000,
    }));
  });
});
