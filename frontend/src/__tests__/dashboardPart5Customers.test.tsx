// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { CustomersPage } from '../features/customers/CustomersPage';
import { CustomerDetailDrawer } from '../features/customers/CustomerDetailDrawer';
import { customersApi } from '../api/customers.api';
import { useWorkspaceStore, defaultWorkspace } from '../store/workspace.store';
import { useUIStore } from '../store/ui.store';
import type { Customer } from '../types';
import { formatPKR } from '../lib/utils';

const farhan: Customer = {
  id: 'c1', name: 'Farhan Ali', phone: '+923001112233', area: 'Latifabad Unit 7', address: 'House 12, Street 4',
  totalOrders: 6, totalSpent: 9450, lastOrderDate: '2 days ago', isVip: true, tags: [], hasConversation: true, conversationId: 'conv-1',
  recentOrders: [
    { id: 'o1', orderNumber: 'OP-1042', status: 'delivered', total: 1850, items: [{ id: 'i1', name: 'Zinger Burger', quantity: 2, lineTotal: 1500 }, { id: 'i2', name: 'Fries', quantity: 1, lineTotal: 350 }] },
  ],
};
const sana: Customer = {
  id: 'c2', name: 'Sana Iqbal', phone: '+923214445566', area: null, totalOrders: 1, totalSpent: 1200, lastOrderDate: 'Today', isVip: false, tags: [], hasConversation: false,
};

const renderWith = (ui: React.ReactElement) => {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><MemoryRouter>{ui}</MemoryRouter></QueryClientProvider>);
};

beforeEach(() => {
  vi.restoreAllMocks();
  useWorkspaceStore.setState({ currentWorkspace: { ...defaultWorkspace, id: 'biz_p5', vertical: 'restaurant' } });
  useUIStore.setState({ customerDetailOpen: false, selectedCustomerId: null });
});
afterEach(() => cleanup());

describe('Customers list', () => {
  it('shows a ruled list with orders, total spent and last order, and named row actions', async () => {
    vi.spyOn(customersApi, 'getCustomers').mockResolvedValue({ data: [farhan, sana], meta: { total: 2, current_page: 1, last_page: 1, per_page: 20 } });
    renderWith(<CustomersPage />);
    const list = await screen.findByTestId('customers-list');
    expect(screen.getByTestId('customers-summary').textContent).toContain('2 customers');
    const rows = within(list).getAllByRole('listitem');
    expect(rows).toHaveLength(2);
    expect(rows[0].textContent).toContain(formatPKR(9450));
    expect(rows[0].textContent).toContain('2 days ago');
    expect(within(rows[0]).getByRole('button', { name: 'Open Farhan Ali' })).toBeTruthy();
    expect(within(rows[0]).getByRole('button', { name: 'Open WhatsApp chat with Farhan Ali' })).toBeTruthy();
    // a customer without a chat has no fake chat button
    expect(within(rows[1]).queryByRole('button', { name: /whatsapp chat/i })).toBeNull();
    // the area column says "Not given" rather than leaving a blank
    expect(rows[1].textContent).toContain('Not given');
  });

  it('uses sentence-case filters without emoji and sends the filter to the API', async () => {
    const spy = vi.spyOn(customersApi, 'getCustomers').mockResolvedValue({ data: [], meta: { total: 0, current_page: 1, last_page: 1, per_page: 20 } });
    renderWith(<CustomersPage />);
    const group = screen.getByRole('group', { name: 'Show customers' });
    const names = within(group).getAllByRole('button').map((b) => b.textContent);
    expect(names).toEqual(['All', 'VIP', 'Repeat (2+ orders)']);
    expect(group.textContent).not.toMatch(/\p{Extended_Pictographic}/u);
    fireEvent.click(within(group).getByRole('button', { name: 'VIP' }));
    await waitFor(() => expect(spy).toHaveBeenLastCalledWith(expect.objectContaining({ filter: 'vip' })));
    expect(within(group).getByRole('button', { name: 'VIP' }).getAttribute('aria-pressed')).toBe('true');
    expect((await screen.findByTestId('customers-empty')).textContent).toContain('No customers in this group yet.');
  });

  it('offers a retry when loading fails', async () => {
    vi.spyOn(customersApi, 'getCustomers').mockRejectedValue(new Error('Network down'));
    renderWith(<CustomersPage />);
    const alert = await screen.findByRole('alert');
    expect(alert.textContent).toContain('The customer list could not be loaded');
    expect(within(alert).getByRole('button', { name: 'Try again' })).toBeTruthy();
  });
});

describe('Customer detail sheet', () => {
  it('offers call and copy as named 44px actions and shows recent orders as chits', async () => {
    vi.spyOn(customersApi, 'getCustomerById').mockResolvedValue(farhan);
    const writeText = vi.fn().mockResolvedValue(undefined);
    Object.assign(navigator, { clipboard: { writeText } });
    useUIStore.setState({ customerDetailOpen: true, selectedCustomerId: 'c1' });
    renderWith(<CustomerDetailDrawer />);
    const call = await screen.findByRole('link', { name: 'Call Farhan Ali' });
    expect(call.getAttribute('href')).toBe('tel:+923001112233');
    expect(call.className).toContain('h-11');
    const copy = screen.getByRole('button', { name: 'Copy number for Farhan Ali' });
    expect(copy.className).toContain('h-11');
    fireEvent.click(copy);
    await waitFor(() => expect(writeText).toHaveBeenCalledWith('+923001112233'));
    expect(await screen.findByRole('button', { name: 'Copied number for Farhan Ali' })).toBeTruthy();
    const chits = within(screen.getByTestId('customer-recent-orders')).getAllByRole('button');
    expect(chits).toHaveLength(1);
    expect(chits[0].getAttribute('aria-label')).toBe('Open order OP-1042');
    expect(chits[0].textContent).toContain('2× Zinger Burger, 1× Fries');
  });

  it('labels every edit field and has no uppercase tracked labels', async () => {
    vi.spyOn(customersApi, 'getCustomerById').mockResolvedValue(farhan);
    useUIStore.setState({ customerDetailOpen: true, selectedCustomerId: 'c1' });
    renderWith(<CustomerDetailDrawer />);
    fireEvent.click(await screen.findByRole('button', { name: 'Edit details' }));
    for (const label of ['Name (required)', 'Phone', 'Email', 'Area', 'Delivery address']) {
      expect(screen.getByLabelText(label)).toBeTruthy();
    }
    expect(screen.getByRole('textbox', { name: 'Staff notes' })).toBeTruthy();
    expect(document.body.querySelector('.uppercase, .tracking-wider, .tracking-wide')).toBeNull();
  });
});
