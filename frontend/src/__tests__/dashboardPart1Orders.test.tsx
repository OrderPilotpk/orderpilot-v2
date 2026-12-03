// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { Order } from '../types';

const mocks = vi.hoisted(() => ({
  order: null as any,
  closeOrderDetail: vi.fn(),
  toastSuccess: vi.fn(),
  toastError: vi.fn(),
}));

vi.mock('sonner', () => ({ toast: { success: mocks.toastSuccess, error: mocks.toastError } }));
vi.mock('../store/ui.store', () => ({ useUIStore: () => ({ orderDetailOpen: true, selectedOrderId: 'o1', closeOrderDetail: mocks.closeOrderDetail }) }));
vi.mock('../store/workspace.store', () => ({ useWorkspaceStore: (selector: (s: unknown) => unknown) => selector({ currentUser: { role: 'owner' } }) }));
vi.mock('../hooks/useOrders', () => ({
  useOrders: () => ({
    orders: [mocks.order], confirmOrderAsync: vi.fn(), unconfirmOrderAsync: vi.fn(), startPreparingAsync: vi.fn(), markReadyAsync: vi.fn(),
    completeOrderAsync: vi.fn(), cancelOrderAsync: vi.fn(), verifyPaymentAsync: vi.fn(), isVerifyingPayment: false, settleCashPayment: vi.fn(),
    isSettlingCash: false, rejectPaymentAsync: vi.fn(), isRejectingPayment: false,
  }),
}));
vi.mock('../api/orders.api', () => ({ ordersApi: { getOrderById: vi.fn(async () => mocks.order), getReceiptBlob: vi.fn() } }));

import { OrderBoardCard } from '../features/orders/OrderBoardCard';
import { OrderDetailDrawer } from '../features/orders/OrderDetailDrawer';
import { OrderProgress, StatusHistory } from '../features/orders/OrderSheetParts';
import { ORDER_STAGES, StatusLabel, orderStatusLabel, orderStatusTone } from '../features/orders/orderStatusUi';

function makeOrder(over: Partial<Order> = {}): Order {
  return {
    id: 'o1', orderNumber: 'OP-1001', customerId: 'c1', customerName: 'Ali Raza', customerPhone: '+923001234567', deliveryAddress: 'House 34, Qasimabad', area: 'Qasimabad',
    status: 'new', paymentStatus: 'pending', paymentMethod: 'cod', fulfillmentType: 'delivery', source: 'whatsapp',
    items: [{ id: 'i1', menuItemId: 'm1', name: 'Zinger Burger', price: 550, quantity: 2 }, { id: 'i2', menuItemId: 'm2', name: 'Fries', price: 150, quantity: 1 }, { id: 'i3', menuItemId: 'm3', name: 'Cola', price: 100, quantity: 1 }],
    subtotal: 1350, deliveryFee: 150, discount: 0, total: 1500, hasConversation: true,
    createdAt: new Date().toISOString(), updatedAt: new Date().toISOString(), ...over,
  } as Order;
}

describe('the order as a kitchen chit', () => {
  afterEach(() => cleanup());

  it('shows the first three item lines and counts the rest instead of hiding them', () => {
    const four = makeOrder().items.concat([{ id: 'i4', menuItemId: 'm4', name: 'Brownie', price: 300, quantity: 1 }] as Order['items']);
    render(<OrderBoardCard order={makeOrder({ items: four })} />);
    const lines = screen.getByTestId('order-card-lines-o1');

    expect(within(lines).getAllByRole('listitem')).toHaveLength(4); // three lines and "+1 more"
    expect(lines.textContent).toMatch(/2×\s*Zinger Burger/);
    expect(lines.textContent).toContain('Cola');
    expect(lines.textContent).toContain('+1 more');
    expect(lines.textContent).not.toContain('Brownie');
  });

  it('shows all of a three-line order without a "more" line', () => {
    render(<OrderBoardCard order={makeOrder()} />);
    const lines = screen.getByTestId('order-card-lines-o1');

    expect(within(lines).getAllByRole('listitem')).toHaveLength(3);
    expect(lines.textContent).not.toContain('more');
  });

  it('says so when an order has no items, and shows every line once the slip is opened', () => {
    const { rerender } = render(<OrderBoardCard order={makeOrder({ items: [] })} />);
    expect(screen.getByTestId('order-card-lines-o1').textContent).toContain('No items');

    rerender(<OrderBoardCard order={makeOrder()} expanded />);
    expect(screen.queryByTestId('order-card-lines-o1')).toBeNull();
    expect(screen.getByTestId('order-card-details-o1').textContent).toContain('Cola');
  });

  it('has ONE forward action for an order that can move on, none for a finished one', () => {
    const { rerender } = render(<OrderBoardCard order={makeOrder()} actions={{ onAdvance: vi.fn(), onCancel: vi.fn() }} onToggleExpand={vi.fn()} />);
    const buttons = within(screen.getByTestId('order-card-o1')).getAllByRole('button');
    const primaries = buttons.filter((b) => b.className.includes('bg-accent'));

    expect(primaries).toHaveLength(1);
    expect(primaries[0].textContent).toContain('Confirm');
    // the other controls are quiet, bordered icon buttons with names
    buttons.filter((b) => b !== primaries[0]).forEach((b) => expect(b.getAttribute('aria-label')).toBeTruthy());

    rerender(<OrderBoardCard order={makeOrder({ status: 'completed' })} actions={{ onAdvance: vi.fn() }} />);
    expect(within(screen.getByTestId('order-card-o1')).queryAllByRole('button').filter((b) => b.className.includes('bg-accent'))).toHaveLength(0);
  });

  it('writes the stage as a dot and a plain word, with colour only where it means something', () => {
    expect(orderStatusLabel('preparing')).toBe('In the kitchen');
    expect(orderStatusLabel('completed', 'delivery')).toBe('Delivered');
    expect(orderStatusLabel('completed', 'pickup')).toBe('Collected');
    expect(orderStatusTone('new')).toBe('warning');
    expect(orderStatusTone('ready')).toBe('accent');
    expect(orderStatusTone('cancelled')).toBe('danger');
    expect(orderStatusTone('confirmed')).toBe('neutral');

    render(<StatusLabel status="new" />);
    expect(screen.getByText('New').closest('span')?.className).not.toMatch(/rounded-full border|bg-.*-50/);
  });
});

describe('order progress and history', () => {
  afterEach(() => cleanup());

  it('marks the current stage and nothing else as current', () => {
    render(<OrderProgress order={{ status: 'preparing', fulfillmentType: 'delivery' }} />);
    const steps = within(screen.getByTestId('order-progress')).getAllByRole('listitem');

    expect(steps).toHaveLength(ORDER_STAGES.length);
    expect(steps.filter((s) => s.getAttribute('aria-current') === 'step')).toHaveLength(1);
    expect(steps[2].getAttribute('aria-current')).toBe('step');
    expect(steps[2].textContent).toBe('In the kitchen');
  });

  it('shows no progress for a cancelled order', () => {
    const { container } = render(<OrderProgress order={{ status: 'cancelled' }} />);
    expect(container.firstChild).toBeNull();
  });

  it('lists the recorded history newest first, and nothing when none was recorded', () => {
    const { container, rerender } = render(<StatusHistory events={[]} />);
    expect(container.firstChild).toBeNull();

    rerender(
      <StatusHistory events={[
        { id: 'e1', toStatus: 'new', action: 'created', createdAt: '2026-11-22T10:00:00Z' },
        { id: 'e2', toStatus: 'confirmed', action: 'confirm', createdAt: '2026-11-22T10:05:00Z', reason: 'Called the customer' },
      ]} />,
    );
    const rows = within(screen.getByTestId('order-history')).getAllByRole('listitem');
    expect(rows[0].textContent).toContain('Confirmed');
    expect(rows[0].textContent).toContain('Called the customer');
    expect(rows[1].textContent).toContain('New');
  });
});

describe('the order sheet', () => {
  beforeEach(() => {
    mocks.order = makeOrder({
      statusEvents: [{ id: 'e1', toStatus: 'new', action: 'created', createdAt: '2026-11-22T10:00:00Z' }],
    });
  });
  afterEach(() => cleanup());

  function mount() {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    return render(<QueryClientProvider client={client}><MemoryRouter><OrderDetailDrawer /></MemoryRouter></QueryClientProvider>);
  }

  it('pins the primary action outside the scrolling part, so Confirm is always in reach', async () => {
    mount();
    const sheet = await screen.findByTestId('order-sheet');
    const body = within(sheet).getByTestId('order-sheet-body');
    const footer = within(sheet).getByTestId('order-sheet-actions');
    const primary = within(footer).getByTestId('order-primary-action');

    expect(sheet.className).toMatch(/flex-col/);
    expect(sheet.className).toMatch(/overflow-hidden/);
    expect(body.className).toMatch(/overflow-y-auto/);
    expect(body.contains(footer)).toBe(false);
    expect(footer.className).toMatch(/shrink-0/);
    expect((primary as HTMLButtonElement).disabled).toBe(false);
    expect(primary.textContent?.length).toBeGreaterThan(0);
  });

  it('puts call and copy for the phone and copy for the address in 44px buttons', async () => {
    mount();
    const sheet = await screen.findByTestId('order-sheet');
    const contact = within(sheet).getByTestId('order-contact-actions');

    expect(within(contact).getByRole('link', { name: 'Call +923001234567' }).getAttribute('href')).toBe('tel:+923001234567');
    expect(within(contact).getByRole('button', { name: 'Copy phone number' })).toBeTruthy();
    expect(within(contact).getByRole('button', { name: 'Copy address' })).toBeTruthy();
    contact.querySelectorAll('a, button').forEach((el) => expect(el.className).toContain('min-h-11'));
  });

  it('copies the phone number and says so', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined);
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
    mount();

    fireEvent.click(await screen.findByRole('button', { name: 'Copy phone number' }));
    await waitFor(() => expect(writeText).toHaveBeenCalledWith('+923001234567'));
    await waitFor(() => expect(mocks.toastSuccess).toHaveBeenCalledWith('Phone number copied'));
  });

  it('shows where the order is, what it holds and its history, with no uppercase tracked labels', async () => {
    mount();
    const sheet = await screen.findByTestId('order-sheet');

    expect(within(sheet).getByTestId('order-progress')).toBeTruthy();
    expect(within(sheet).getByTestId('order-history')).toBeTruthy();
    expect(sheet.textContent).toMatch(/2×\s*Zinger Burger/);
    expect(sheet.textContent).toContain('PKR 1,500');
    expect(sheet.querySelector('.uppercase, [class*="tracking-wide"], [class*="tracking-wider"]')).toBeNull();
  });
});
