// @vitest-environment jsdom
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { render, screen, fireEvent, cleanup, waitFor, within } from '@testing-library/react';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const createOrder = vi.fn();
const getDeliveryQuote = vi.fn();

vi.mock('../hooks/useOrders', () => ({ useOrders: () => ({ createOrder, isCreatingOrder: false }) }));
vi.mock('../hooks/useCatalog', () => ({
  useCatalog: () => ({
    items: [
      { id: 'm1', name: 'Zinger Burger', price: 550 },
      { id: 'm2', name: 'Fries', price: 150 },
    ],
  }),
}));
vi.mock('../api/orders.api', () => ({ ordersApi: { getDeliveryQuote: (...args: unknown[]) => getDeliveryQuote(...args) } }));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

import { QuickOrderModal } from '../features/orders/QuickOrderModal';
import { useUIStore } from '../store/ui.store';
import { useWorkspaceStore } from '../store/workspace.store';

const originalWorkspace = useWorkspaceStore.getState().currentWorkspace;

beforeEach(() => {
  createOrder.mockReset().mockResolvedValue({});
  getDeliveryQuote.mockReset().mockResolvedValue({ status: 'configured', fee: 150, min_order: null, matched_zone_id: 'z1', matched_zone_name: 'Latifabad' });
  useUIStore.setState({ isQuickOrderModalOpen: true } as any);
  useWorkspaceStore.setState({
    currentWorkspace: { ...originalWorkspace, city: 'Hyderabad', paymentSettings: { cod_enabled: true } } as any,
  });
});

afterEach(() => {
  cleanup();
  useUIStore.setState({ isQuickOrderModalOpen: false } as any);
  useWorkspaceStore.setState({ currentWorkspace: originalWorkspace });
});

describe('the New order sheet', () => {
  it('opens as a sheet with the bill and the Place order button pinned outside the scrolling form', () => {
    render(<QuickOrderModal />);
    const sheet = screen.getByTestId('new-order-sheet');
    const actions = within(sheet).getByTestId('new-order-actions');
    const form = sheet.querySelector('form')!;
    expect(form.contains(actions)).toBe(false);
    expect(within(actions).getByRole('button', { name: 'Place order' })).toBeTruthy();
    expect(screen.getByRole('heading', { name: 'New order' })).toBeTruthy();
  });

  it('says exactly what is missing, next to each field and at the button, instead of a silently disabled button', async () => {
    render(<QuickOrderModal />);
    const submit = screen.getByTestId('new-order-submit') as HTMLButtonElement;
    // Disabled only while the server's delivery quote loads, then pressable even with fields empty.
    await waitFor(() => expect(submit.disabled).toBe(false));
    fireEvent.click(submit);
    expect(createOrder).not.toHaveBeenCalled();
    const name = screen.getByLabelText('Name');
    expect(name.getAttribute('aria-invalid')).toBe('true');
    expect(document.getElementById(name.getAttribute('aria-describedby')!)!.textContent).toBe('Add the customer name.');
    const problems = screen.getByTestId('new-order-problems');
    expect(problems.textContent).toContain('Add the customer name.');
    expect(problems.textContent).toContain('Add a phone number.');
    expect(problems.textContent).toContain('Add at least one item.');
    expect(document.activeElement).toBe(name);
  });

  it('adds items, shows the server delivery fee and places the order with the same payload as before', async () => {
    render(<QuickOrderModal />);
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Asad Ali' } });
    fireEvent.change(screen.getByLabelText('Phone number'), { target: { value: '0300 1234567' } });
    fireEvent.change(screen.getByLabelText('Area'), { target: { value: 'Latifabad' } });
    fireEvent.click(screen.getByRole('button', { name: /^Add Zinger Burger/ }));
    fireEvent.click(screen.getByRole('button', { name: /^Add Zinger Burger/ }));
    fireEvent.click(screen.getByRole('button', { name: /^Add Fries/ }));

    const basket = screen.getByTestId('new-order-basket');
    expect(basket.textContent).toContain('2×');
    await waitFor(() => expect(screen.getByTestId('new-order-total').textContent).toContain('1,400'));

    fireEvent.click(screen.getByTestId('new-order-submit'));
    await waitFor(() => expect(createOrder).toHaveBeenCalledTimes(1));
    const payload = createOrder.mock.calls[0][0];
    expect(payload).toMatchObject({
      customerName: 'Asad Ali', customerPhone: '+923001234567', area: 'Latifabad', deliveryAddress: 'Latifabad, Hyderabad',
      fulfillmentType: 'delivery', subtotal: 1250, deliveryFee: 150, discount: 0, total: 1400, paymentMethod: 'cod',
    });
    expect(payload.items).toHaveLength(2);
    expect(payload.idempotencyKey).toMatch(/^order_/);
  });

  it('has pick-up without address fields and without a delivery fee', () => {
    render(<QuickOrderModal />);
    fireEvent.click(screen.getByRole('radio', { name: 'Pick-up' }));
    expect(screen.queryByLabelText('Area')).toBeNull();
    expect(screen.getByTestId('new-order-actions').textContent).toContain('No fee');
  });

  it('shows no total before any item is added (the delivery fee alone is not a bill)', async () => {
    render(<QuickOrderModal />);
    await waitFor(() => expect(screen.getByTestId('new-order-actions').textContent).toContain('PKR 150'));
    expect(screen.getByTestId('new-order-total').textContent).toBe('Add items');
  });

  it('removes an item with a named 44px button', () => {
    render(<QuickOrderModal />);
    fireEvent.click(screen.getByRole('button', { name: /^Add Fries/ }));
    const remove = screen.getByRole('button', { name: 'Remove Fries' });
    expect(remove.className).toContain('h-11');
    fireEvent.click(remove);
    expect(screen.queryByTestId('new-order-basket')).toBeNull();
  });

  it('explains why it cannot be placed when no payment method is set up', () => {
    useWorkspaceStore.setState({ currentWorkspace: { ...originalWorkspace, paymentSettings: {} } as any });
    render(<QuickOrderModal />);
    expect((screen.getByTestId('new-order-submit') as HTMLButtonElement).disabled).toBe(true);
    expect(screen.getByTestId('new-order-problems').textContent).toContain('No payment method is set up');
  });

  it('uses design tokens and sentence case only', () => {
    const source = readFileSync(resolve(process.cwd(), 'src/features/orders/QuickOrderModal.tsx'), 'utf8');
    expect(source).not.toMatch(/#[0-9a-fA-F]{3,6}\b/);
    expect(source).not.toMatch(/\b(?:bg|text|border)-(?:emerald|green|slate|rose|amber)-\d{2,3}\b/);
    expect(source).not.toMatch(/uppercase|tracking-wider/);
  });
});
