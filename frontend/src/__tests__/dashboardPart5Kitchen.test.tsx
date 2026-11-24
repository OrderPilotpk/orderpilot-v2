// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { KitchenOrderCard } from '../features/kitchen/KitchenOrderCard';
import { KitchenPage } from '../features/kitchen/KitchenPage';
import { KdsPage } from '../features/kds/KdsPage';
import { ticketAgeLabel, ticketAgeMinutes, ticketAgeTone, ticketNextAction } from '../features/kitchen/kitchenTicketUi';
import type { KitchenOrder } from '../api/kitchen.api';
import { useWorkspaceStore } from '../store/workspace.store';

vi.mock('../api/kitchen.api', () => ({ kitchenApi: { list: vi.fn() } }));
vi.mock('../api/orders.api', () => ({ ordersApi: { startPreparing: vi.fn(), markReady: vi.fn() } }));
vi.mock('../api/kds.api', () => ({ kdsApi: { session: vi.fn(), orders: vi.fn(), pair: vi.fn(), startPreparing: vi.fn(), markReady: vi.fn() } }));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

import { kitchenApi } from '../api/kitchen.api';
import { ordersApi } from '../api/orders.api';
import { kdsApi } from '../api/kds.api';

const minutesAgo = (m: number) => new Date(Date.now() - m * 60000).toISOString();
const ticket = (id: string, status: KitchenOrder['status'], placedMinutesAgo = 2): KitchenOrder => ({
  id, orderNumber: `OP-${id}`, status, fulfillmentType: 'delivery', tableNumber: null, source: 'whatsapp',
  placedAt: minutesAgo(placedMinutesAgo), createdAt: minutesAgo(placedMinutesAgo),
  items: [{ id: `i-${id}`, name: 'Zinger Burger', quantity: 2, variant: null, addOns: [], specialInstructions: null }],
  orderNote: null,
});

afterEach(() => { cleanup(); localStorage.clear(); });
beforeEach(() => { vi.clearAllMocks(); });

describe('ticket helpers', () => {
  it('turns age into words and a tone without guessing', () => {
    expect(ticketAgeLabel(0)).toBe('Just in');
    expect(ticketAgeLabel(7)).toBe('7 min');
    expect(ticketAgeLabel(65)).toBe('1 h 05 min');
    expect(ticketAgeTone(5, 'confirmed')).toBe('calm');
    expect(ticketAgeTone(12, 'preparing')).toBe('warning');
    expect(ticketAgeTone(25, 'confirmed')).toBe('danger');
    expect(ticketAgeTone(90, 'ready')).toBe('calm');
    expect(ticketAgeMinutes(null)).toBe(0);
  });

  it('offers exactly one next step per stage and none once ready', () => {
    expect(ticketNextAction('confirmed')?.label).toBe('Start preparing');
    expect(ticketNextAction('preparing')?.label).toBe('Mark ready');
    expect(ticketNextAction('ready')).toBeNull();
  });
});

describe('Kitchen ticket card', () => {
  it('has one named next-step button and no pulsing decoration', () => {
    const onAdvance = vi.fn();
    const { container } = render(<KitchenOrderCard order={ticket('1', 'confirmed')} onAdvance={onAdvance} onClick={vi.fn()} />);
    const buttons = screen.getAllByRole('button');
    // the order number opens the ticket; the only other button is the next step
    expect(buttons.map((b) => b.getAttribute('aria-label'))).toEqual(['Open ticket OP-1', 'Start preparing OP-1']);
    fireEvent.click(screen.getByRole('button', { name: 'Start preparing OP-1' }));
    expect(onAdvance).toHaveBeenCalledTimes(1);
    expect(container.querySelector('.animate-pulse, .animate-ping, .animate-bounce')).toBeNull();
  });

  it('says a ticket is late in words, not by flashing', () => {
    render(<KitchenOrderCard order={ticket('2', 'preparing', 26)} onAdvance={vi.fn()} />);
    const age = screen.getByTestId('ticket-age');
    expect(age.textContent).toContain('26 min');
    expect(age.textContent).toContain('Late');
    expect(age.className).toContain('text-danger');
  });

  it('shows no action on a ready ticket', () => {
    render(<KitchenOrderCard order={ticket('3', 'ready')} onAdvance={vi.fn()} />);
    expect(screen.queryByRole('button', { name: /start preparing|mark ready/i })).toBeNull();
    expect(screen.getByText('Waiting for dispatch')).toBeTruthy();
  });
});

describe('Kitchen page', () => {
  beforeEach(() => {
    useWorkspaceStore.setState({
      currentWorkspace: { ...useWorkspaceStore.getState().currentWorkspace, id: 'biz-1' },
      currentUser: { ...useWorkspaceStore.getState().currentUser, role: 'owner' },
    } as never);
    vi.mocked(kitchenApi.list).mockResolvedValue([ticket('1', 'confirmed'), ticket('2', 'preparing')]);
    vi.mocked(ordersApi.startPreparing).mockResolvedValue({} as never);
    vi.mocked(ordersApi.markReady).mockResolvedValue({} as never);
  });

  it('moves a ticket on with its own button, using the same calls as dragging', async () => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(<QueryClientProvider client={client}><KitchenPage /></QueryClientProvider>);
    fireEvent.click(await screen.findByRole('button', { name: 'Start preparing OP-1' }));
    await waitFor(() => expect(ordersApi.startPreparing).toHaveBeenCalledWith('1'));
    fireEvent.click(screen.getByRole('button', { name: 'Mark ready OP-2' }));
    await waitFor(() => expect(ordersApi.markReady).toHaveBeenCalledWith('2'));
  });

  it('names each lane with its count and has no pulsing refresh badge', async () => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const { container } = render(<QueryClientProvider client={client}><KitchenPage /></QueryClientProvider>);
    expect(await screen.findByRole('region', { name: 'To prepare, 1 ticket' })).toBeTruthy();
    expect(screen.getByRole('region', { name: 'Ready, 0 tickets' })).toBeTruthy();
    expect(container.querySelector('.animate-pulse')).toBeNull();
  });
});

describe('Kitchen display', () => {
  const session = { station: { id: 's1', name: 'Main kitchen', active: true }, business: { id: 'b1', name: 'Burger Barn' } };

  it('explains the pairing code to an owner who is logged in on this device', async () => {
    localStorage.setItem('orderpilot_session_active', 'true');
    vi.mocked(kdsApi.session).mockRejectedValue({ status: 401 });
    render(<KdsPage />);
    const note = await screen.findByTestId('kds-owner-note');
    expect(note.textContent).toContain('does not use your login');
    expect(screen.getByLabelText('Pairing code')).toBeTruthy();
  });

  it('does not show that note on a kitchen device without an owner login', async () => {
    vi.mocked(kdsApi.session).mockRejectedValue({ status: 401 });
    render(<KdsPage />);
    await screen.findByText('Connect this kitchen display');
    expect(screen.queryByTestId('kds-owner-note')).toBeNull();
  });

  it('gives every ticket one large next step and never pulses', async () => {
    vi.mocked(kdsApi.session).mockResolvedValue(session);
    vi.mocked(kdsApi.orders).mockResolvedValue([
      { id: 'a', orderNumber: 'OP-7', status: 'confirmed', fulfillmentType: 'dine_in', tableNumber: '4', source: 'qr_menu', createdAt: minutesAgo(3), items: [{ id: 'x', name: 'Karahi', quantity: 1 }] },
    ] as never);
    const { container } = render(<KdsPage />);
    const ticketEl = await screen.findByRole('article', { name: 'Ticket OP-7' });
    expect(within(ticketEl).getAllByRole('button')).toHaveLength(1);
    expect(within(ticketEl).getByRole('button').textContent).toBe('Start preparing');
    expect(container.querySelector('.animate-pulse, .animate-ping')).toBeNull();
    expect(screen.getByRole('button', { name: 'Turn new-ticket sound on' }).className).toContain('h-11');
  });
});
