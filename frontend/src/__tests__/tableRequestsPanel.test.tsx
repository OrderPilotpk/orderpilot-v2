// @vitest-environment jsdom
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { TableRequestsPanel } from '../features/orders/TableRequestsPanel';
import {
  tableRequestsApi,
  orderChangeRequestsApi,
  type TableServiceRequest,
  type OrderChangeRequest,
} from '../api/tableRequests.api';
import { useUIStore } from '../store/ui.store';

vi.mock('../api/tableRequests.api', () => ({
  tableRequestsApi: {
    list: vi.fn(),
    acknowledge: vi.fn(),
    resolve: vi.fn(),
  },
  orderChangeRequestsApi: {
    list: vi.fn(),
    acknowledge: vi.fn(),
    reject: vi.fn(),
    resolve: vi.fn(),
  },
}));

const mockTableApi = vi.mocked(tableRequestsApi);
const mockOrderApi = vi.mocked(orderChangeRequestsApi);

const renderWithQuery = (ui: React.ReactElement) => {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(<QueryClientProvider client={client}>{ui}</QueryClientProvider>);
};

afterEach(() => {
  cleanup();
  vi.clearAllMocks();
});

describe('TableRequestsPanel', () => {
  it('renders both Table Requests and Order Requests with table, order number, and status', async () => {
    const tableService: TableServiceRequest = {
      id: 'table-req-1',
      type: 'call_waiter',
      status: 'requested',
      reason: 'water_cutlery',
      tableNumber: '07',
      requestedAt: new Date().toISOString(),
    };

    const changeRequest: OrderChangeRequest = {
      id: 'order-req-1',
      orderId: 'order-101',
      orderNumber: 'OP-1042',
      tableNumber: '07',
      type: 'change_order',
      status: 'requested',
      customerNote: 'Please remove the Coke if possible.',
      orderStatus: 'preparing',
      requestedAt: new Date().toISOString(),
    };

    const cancelRequest: OrderChangeRequest = {
      id: 'order-req-2',
      orderId: 'order-102',
      orderNumber: 'OP-1048',
      tableNumber: '07',
      type: 'cancel_order',
      status: 'acknowledged',
      reasonCode: 'ordered_by_mistake',
      orderStatus: 'new',
      requestedAt: new Date().toISOString(),
    };

    mockTableApi.list.mockResolvedValue([tableService]);
    mockOrderApi.list.mockResolvedValue([changeRequest, cancelRequest]);

    renderWithQuery(<TableRequestsPanel />);

    // Heading and badge
    await waitFor(() => {
      expect(screen.getByText('Table and order requests')).toBeTruthy();
    });
    expect(screen.getByText('3')).toBeTruthy();

    // Table service item
    expect(screen.getAllByText('Table 07').length).toBe(3);
    expect(screen.getByText('Waiter requested')).toBeTruthy();
    expect(screen.getByText('water cutlery')).toBeTruthy();

    // Change request item
    const rows = screen.getAllByTestId('order-request-row');
    expect(rows[0].textContent).toContain('Table 07 · OP-1042');
    expect(screen.getByText('Customer change request')).toBeTruthy();
    expect(screen.getByText('“Please remove the Coke if possible.”')).toBeTruthy();
    expect(screen.getByText('Preparing')).toBeTruthy();

    // Cancel request item
    expect(rows[1].textContent).toContain('Table 07 · OP-1048');
    expect(screen.getByText('Cancellation requested')).toBeTruthy();
    expect(screen.getByText('Ordered by mistake')).toBeTruthy();
    expect(screen.getByText('New')).toBeTruthy();
  });

  it('handles acknowledge, reject with required reason, resolve, and openOrderDetail', async () => {
    const openOrderDetailSpy = vi.spyOn(useUIStore.getState(), 'openOrderDetail');

    const changeRequest: OrderChangeRequest = {
      id: 'order-req-1',
      orderId: 'order-101',
      orderNumber: 'OP-1042',
      tableNumber: '07',
      type: 'change_order',
      status: 'requested',
      customerNote: 'No onions',
      orderStatus: 'preparing',
      requestedAt: new Date().toISOString(),
    };

    const cancelRequest: OrderChangeRequest = {
      id: 'order-req-2',
      orderId: 'order-102',
      orderNumber: 'OP-1048',
      tableNumber: '07',
      type: 'cancel_order',
      status: 'acknowledged',
      reasonCode: 'ordered_by_mistake',
      orderStatus: 'new',
      requestedAt: new Date().toISOString(),
    };

    mockTableApi.list.mockResolvedValue([]);
    mockOrderApi.list.mockResolvedValue([changeRequest, cancelRequest]);
    mockOrderApi.acknowledge.mockResolvedValue({ ...changeRequest, status: 'acknowledged' });
    mockOrderApi.reject.mockResolvedValue({ ...cancelRequest, status: 'rejected' });
    mockOrderApi.resolve.mockResolvedValue({ ...cancelRequest, status: 'resolved' });

    renderWithQuery(<TableRequestsPanel />);

    await waitFor(() => {
      expect(screen.getByText(/OP-1042/)).toBeTruthy();
    });

    // 1. Acknowledge on requested item
    const ackBtn = screen.getByRole('button', { name: 'Acknowledge' });
    fireEvent.click(ackBtn);
    await waitFor(() => {
      expect(mockOrderApi.acknowledge).toHaveBeenCalledWith('order-req-1');
    });

    // 2. Open Order invokes canonical openOrderDetail
    const openOrderBtns = screen.getAllByRole('button', { name: /Open Order/i });
    fireEvent.click(openOrderBtns[0]);
    expect(openOrderDetailSpy).toHaveBeenCalledWith('order-101');

    // 3. Reject on acknowledged cancel request opens reject modal
    const rejectBtn = screen.getByRole('button', { name: 'Reject' });
    fireEvent.click(rejectBtn);

    // Check modal appeared
    expect(screen.getByRole('heading', { name: 'Reject customer request' })).toBeTruthy();

    // Submit without reason -> validation blocked
    const modalRejectBtn = screen.getByRole('button', { name: 'Reject request' });
    fireEvent.click(modalRejectBtn);
    expect(mockOrderApi.reject).not.toHaveBeenCalled();
    expect(screen.getByText(/Please provide a rejection reason/i)).toBeTruthy();

    // Enter valid rejection reason and submit
    const textarea = screen.getByPlaceholderText(/Order is already being prepared/i);
    fireEvent.change(textarea, { target: { value: 'Order is already in preparation.' } });
    fireEvent.click(screen.getByRole('button', { name: 'Reject request' }));

    await waitFor(() => {
      expect(mockOrderApi.reject).toHaveBeenCalledWith(
        'order-req-2',
        'Order is already in preparation.'
      );
    });

    // 4. Resolve on acknowledged request
    const resolveBtn = screen.getByRole('button', { name: 'Resolve' });
    fireEvent.click(resolveBtn);
    await waitFor(() => {
      expect(mockOrderApi.resolve).toHaveBeenCalledWith('order-req-2');
    });
  });
});
