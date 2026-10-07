// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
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

  beforeEach(() => {
    vi.clearAllMocks();
    mockUseOrders.mockReturnValue({ orders, isLoading: false, error: null, refetch: vi.fn() } as unknown as ReturnType<typeof useOrders>);
  });

  it('keeps payment counts aligned, expands hidden views, and retains an active Cancelled view', () => {
    render(<OrdersPage />);

    expect(screen.getByText('Awaiting Receipt').parentElement?.textContent).toContain('1');
    expect(screen.queryByRole('button', { name: /payment rejected/i })).toBeNull();
    expect(screen.queryByRole('button', { name: /^cancelled/i })).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Show more quick views' }));
    const cancelled = screen.getByRole('button', { name: /^cancelled/i });
    expect(screen.getByRole('button', { name: /payment rejected/i })).toBeTruthy();
    expect(cancelled.textContent).toContain('1');

    fireEvent.click(cancelled);
    expect(screen.getByTestId('kanban-view').textContent).toBe('cancelled');
    expect(screen.getByRole('button', { name: /^cancelled/i })).toBeTruthy();

    fireEvent.click(screen.getByRole('button', { name: 'Hide extra quick views' }));
    expect(screen.getByRole('button', { name: /^cancelled/i })).toBeTruthy();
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
