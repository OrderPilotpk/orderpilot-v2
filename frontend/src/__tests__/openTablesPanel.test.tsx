// @vitest-environment jsdom
import { render, screen, fireEvent, waitFor, cleanup, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { OpenTablesPanel } from '../features/orders/OpenTablesPanel';
import { TableBillDialog, blockerCopy } from '../features/orders/TableBillDialog';
import { tableBillsApi, type OpenTableSession } from '../api/tableRequests.api';
import { ApiError } from '../api/http';
import { toast } from 'sonner';

vi.mock('../api/tableRequests.api', () => ({
  tableBillsApi: { listOpen: vi.fn(), get: vi.fn(), settleAndClose: vi.fn() },
}));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const api = vi.mocked(tableBillsApi);

const renderWithQuery = (ui: React.ReactElement) => {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}>{ui}</QueryClientProvider>);
};

const session = (over: Partial<OpenTableSession>): OpenTableSession => ({
  id: 's1',
  tableNumber: '4',
  status: 'active',
  openedAt: new Date().toISOString(),
  lastActivityAt: new Date(Date.now() - 12 * 60000).toISOString(),
  orderCount: 2,
  tableTotal: 3000,
  amountPaid: 500,
  amountDue: 2500,
  canSettleAndClose: true,
  blockers: [],
  pendingRequests: { callWaiter: false, requestBill: false },
  ...over,
});

afterEach(() => {
  cleanup();
  vi.clearAllMocks();
});

describe('OpenTablesPanel', () => {
  it('renders a row per table with money, activity, and request badges', async () => {
    api.listOpen.mockResolvedValue([
      session({ pendingRequests: { callWaiter: true, requestBill: true } }),
    ]);
    renderWithQuery(<OpenTablesPanel />);

    const row = await screen.findByTestId('open-table-row');
    expect(within(row).getByText('Table 4')).toBeTruthy();
    expect(row.textContent).toContain('2 orders');
    expect(row.textContent).toContain('Total Rs. 3,000');
    expect(row.textContent).toContain('Paid Rs. 500');
    expect(row.textContent).toContain('Due Rs. 2,500');
    expect(row.textContent).toContain('12 min ago');
    expect(within(row).getByText('Waiter called')).toBeTruthy();
    expect(within(row).getByText('Bill requested')).toBeTruthy();
    expect(within(row).getByText('Ready to close')).toBeTruthy();
  });

  it('shows the first blocker in plain words and no ready state when blocked', async () => {
    api.listOpen.mockResolvedValue([
      session({
        canSettleAndClose: false,
        blockers: [{ code: 'ORDER_STILL_PREPARING', orderNumber: 'OP-0007' }, { code: 'ACTIVE_ORDER_CHANGE_REQUEST' }],
      }),
    ]);
    renderWithQuery(<OpenTablesPanel />);

    const row = await screen.findByTestId('open-table-row');
    expect(within(row).getByText('OP-0007 is still preparing.')).toBeTruthy();
    expect(within(row).queryByText('Ready to close')).toBeNull();
  });

  it('prompts to close a fully paid table', async () => {
    api.listOpen.mockResolvedValue([session({ amountPaid: 3000, amountDue: 0 })]);
    renderWithQuery(<OpenTablesPanel />);
    expect(await screen.findByText('All paid: close table.')).toBeTruthy();
  });

  it('opens the bill dialog for that session when Bill is pressed', async () => {
    api.listOpen.mockResolvedValue([session({ id: 'sess-9', tableNumber: '9' })]);
    api.get.mockResolvedValue({
      sessionId: 'sess-9', tableNumber: '9', status: 'active', tableTotal: 3000, amountPaid: 500, amountDue: 2500,
      canSettleAndClose: true, blockers: [],
      orders: [{ id: 'o1', orderNumber: 'OP-0001', status: 'ready', total: 3000, paymentStatus: 'pending' }],
    });
    renderWithQuery(<OpenTablesPanel />);

    fireEvent.click(await screen.findByRole('button', { name: 'Bill for Table 9' }));
    await waitFor(() => expect(api.get).toHaveBeenCalledWith('sess-9'));
    expect(await screen.findByText(/Table 9 — Current Bill/)).toBeTruthy();
    expect(await screen.findByText(/Ready · Not paid yet/)).toBeTruthy();
  });

  it('shows the empty state', async () => {
    api.listOpen.mockResolvedValue([]);
    renderWithQuery(<OpenTablesPanel />);
    expect(await screen.findByText('No tables are open right now.')).toBeTruthy();
  });

  it('shows an error state with a retry', async () => {
    api.listOpen.mockRejectedValue(new Error('boom'));
    renderWithQuery(<OpenTablesPanel />);
    expect(await screen.findByText('Could not load open tables.')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Try again' })).toBeTruthy();
  });
});

describe('blocker copy', () => {
  it.each([
    ['ORDER_STILL_NEW', 'OP-1 is new and not confirmed yet.'],
    ['ORDER_STILL_PENDING', 'OP-1 is waiting to be confirmed.'],
    ['ORDER_STILL_CONFIRMED', 'OP-1 is confirmed but not started in the kitchen.'],
    ['ORDER_STILL_PREPARING', 'OP-1 is still preparing.'],
  ])('%s', (code, text) => {
    expect(blockerCopy({ code, orderNumber: 'OP-1' })).toBe(text);
  });

  it.each([
    'ACTIVE_ORDER_CHANGE_REQUEST',
    'UNSUPPORTED_PAYMENT_METHOD',
    'UNSUPPORTED_PAYMENT_STATUS',
    'UNSUPPORTED_ORDER_STATUS',
  ])('%s has specific wording, not the generic fallback', (code) => {
    const text = blockerCopy({ code, orderNumber: 'OP-1' });
    expect(text.length).toBeGreaterThan(20);
    expect(text).not.toBe(blockerCopy({ code: 'SOMETHING_ELSE', orderNumber: 'OP-1' }));
  });

  it('dialog shows the confirmation sentence and the blocker text', async () => {
    api.get.mockResolvedValue({
      sessionId: 's', tableNumber: '5', status: 'active', tableTotal: 1000, amountPaid: 0, amountDue: 1000,
      canSettleAndClose: true, blockers: [{ code: 'UNSUPPORTED_PAYMENT_STATUS', orderNumber: 'OP-3' }],
      orders: [],
    });
    renderWithQuery(<TableBillDialog sessionId="s" open onClose={() => {}} />);
    expect(await screen.findByText(/OP-3 has a payment that needs attention/)).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Collect Payment & Close Table' }));
    expect(await screen.findByText('Collect Rs. 1,000 and close Table 5?')).toBeTruthy();
    expect(screen.getByText(/Unpaid orders will be marked paid and served orders completed/)).toBeTruthy();
  });

  it('a blocked close shows the server plain sentence in the error toast, never JSON or a code', async () => {
    api.get.mockResolvedValue({
      sessionId: 's', tableNumber: '4', status: 'active', tableTotal: 1000, amountPaid: 0, amountDue: 1000,
      canSettleAndClose: true, blockers: [], orders: [],
    });
    api.settleAndClose.mockRejectedValue(new ApiError('Table 4 cannot be closed yet: OP-0007 is still preparing.', 422, 'TABLE_SETTLEMENT_BLOCKED', { blockers: [{ code: 'ORDER_STILL_PREPARING', orderNumber: 'OP-0007' }] }));
    renderWithQuery(<TableBillDialog sessionId="s" open onClose={() => {}} />);
    await waitFor(() => expect((screen.getByRole('button', { name: 'Collect Payment & Close Table' }) as HTMLButtonElement).disabled).toBe(false));
    fireEvent.click(screen.getByRole('button', { name: 'Collect Payment & Close Table' }));
    expect(await screen.findByText('Collect Rs. 1,000 and close Table 4?')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Collect Payment & Close Table' }));
    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Table 4 cannot be closed yet: OP-0007 is still preparing.'));
  });
});

describe('closing a table with nothing to collect', () => {
  const cancelledOnly = {
    sessionId: 's', tableNumber: '14', status: 'active', tableTotal: 0, amountPaid: 0, amountDue: 0,
    canSettleAndClose: true, blockers: [], orders: [],
  } as any;

  it('says nothing to collect, offers Close table and shows a plain toast', async () => {
    api.get.mockResolvedValue(cancelledOnly);
    api.settleAndClose.mockResolvedValue({ tableNumber: '14' } as any);
    renderWithQuery(<TableBillDialog sessionId="s" open onClose={() => {}} />);
    await waitFor(() => expect((screen.getByRole('button', { name: 'Close table' }) as HTMLButtonElement).disabled).toBe(false));
    expect(screen.queryByRole('button', { name: 'Collect Payment & Close Table' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Close table' }));
    expect(await screen.findByText('Nothing to collect. Close Table 14?')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Close table' }));
    await waitFor(() => expect(toast.success).toHaveBeenCalledWith('Table 14 closed.'));
  });

  it('keeps the payment wording when there is an amount, and the panel says nothing to collect for a Rs. 0 table', async () => {
    api.get.mockResolvedValue({ ...cancelledOnly, tableTotal: 500, amountDue: 500 });
    renderWithQuery(<TableBillDialog sessionId="s" open onClose={() => {}} />);
    expect(await screen.findByRole('button', { name: 'Collect Payment & Close Table' })).toBeTruthy();
    cleanup();

    api.listOpen.mockResolvedValue([session({ tableTotal: 0, amountPaid: 0, amountDue: 0 })]);
    renderWithQuery(<OpenTablesPanel />);
    expect(await screen.findByText('Nothing to collect: close table.')).toBeTruthy();
  });
});

describe('OpenTablesPanel: stays compact as tables pile up', () => {
  it('shows how many tables are ready to close in the header, and folds the list away and back', async () => {
    window.localStorage.removeItem('op:open-tables-collapsed');
    api.listOpen.mockResolvedValue([
      session({ id: 'a', tableNumber: '2' }),
      session({ id: 'b', tableNumber: '3' }),
      session({ id: 'c', tableNumber: '4', canSettleAndClose: false, blockers: [{ code: 'ORDER_STILL_NEW', orderNumber: 'OP-0009' }] }),
    ]);
    renderWithQuery(<OpenTablesPanel />);
    await waitFor(() => expect(screen.getAllByTestId('open-table-row')).toHaveLength(3));
    expect(screen.getByText('2 ready to close')).toBeTruthy();

    const toggle = screen.getByRole('button', { name: /Open tables/ });
    expect(toggle.getAttribute('aria-expanded')).toBe('true');
    fireEvent.click(toggle);
    expect(toggle.getAttribute('aria-expanded')).toBe('false');
    expect(document.getElementById('open-tables-body')?.className).toMatch(/\bhidden\b/);
    // the choice is remembered on this device
    expect(window.localStorage.getItem('op:open-tables-collapsed')).toBe('1');
    fireEvent.click(toggle);
    expect(toggle.getAttribute('aria-expanded')).toBe('true');
    window.localStorage.removeItem('op:open-tables-collapsed');
  });

  it('lays the tables out as cards in a scrolling grid, not one tall row each', async () => {
    api.listOpen.mockResolvedValue(Array.from({ length: 12 }, (_, i) => session({ id: `s${i}`, tableNumber: String(i + 1) })));
    renderWithQuery(<OpenTablesPanel />);
    await waitFor(() => expect(screen.getAllByTestId('open-table-row')).toHaveLength(12));
    const list = screen.getAllByTestId('open-table-row')[0].parentElement as HTMLElement;
    expect(list.className).toMatch(/grid/);
    expect(list.className).toMatch(/overflow-y-auto/);
  });
});
