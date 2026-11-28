// @vitest-environment jsdom
import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, cleanup, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { WhatsAppInbox } from '../features/inbox/WhatsAppInbox';
import { conversationsApi } from '../api/conversations.api';
import { customersApi } from '../api/customers.api';
import { useWorkspaceStore } from '../store/workspace.store';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));

/** Seen in the Part 1b screenshots: the customer details panel repeated the phone number and the order in progress. */
const CONV = {
  id: 'conv_a', customerId: 'cust_a', customerName: 'Sara Khan', customerPhone: '+923001112233', area: 'Latifabad', handlingMode: 'ai',
  isTakeoverActive: false, isTest: false, isBlocked: false, unreadCount: 0, isManuallyUnread: false, recentOrderNumber: 'OP-1002',
  messages: [], lastMessage: 'Can I change the address?', lastMessageTime: '6 minutes ago',
};
const ACTIVE = {
  has_active_order: true,
  order: {
    id: 'o2', orderNumber: 'OP-1002', status: 'new', fulfillmentType: 'delivery', deliveryAddress: 'House 34, Latifabad', area: 'Latifabad',
    subtotal: 2100, deliveryFee: 150, discount: 0, total: 2250, paymentMethod: 'jazzcash', paymentStatus: 'verification_pending', placedAt: '2026-11-23T10:00:00Z',
    items: [{ id: 'i1', name: 'Family Feast', quantity: 1, unitPrice: 2100, lineTotal: 2100 }], activeOrdersCount: 1,
  },
};

function setup(activeOrder: unknown, presence: Record<string, unknown> = { presence: 'unsupported', source: 'unknown' }) {
  vi.spyOn(conversationsApi, 'getPaginatedConversations').mockResolvedValue({ data: [CONV] as any, meta: { current_page: 1, per_page: 20, total: 1, last_page: 1 } });
  vi.spyOn(conversationsApi, 'getConversations').mockResolvedValue([CONV] as any);
  vi.spyOn(conversationsApi, 'getConversationById').mockResolvedValue(CONV as any);
  vi.spyOn(conversationsApi, 'getConversationMessages').mockResolvedValue([]);
  vi.spyOn(conversationsApi, 'getActiveOrder').mockResolvedValue(activeOrder as any);
  vi.spyOn(conversationsApi, 'getPresence').mockResolvedValue(presence as any);
  vi.spyOn(conversationsApi, 'getProfilePicture').mockResolvedValue({ profile_picture_url: null, source: 'none' } as any);
  vi.spyOn(conversationsApi, 'markAsRead').mockResolvedValue({ success: true } as any);
  vi.spyOn(customersApi, 'getCustomerById').mockResolvedValue({
    id: 'cust_a', name: 'Sara Khan', phone: '+923001112233', area: 'Latifabad', address: 'House 34, Block B, Latifabad',
    totalOrders: 7, totalSpent: 11850, lastOrderDate: '2026-11-23T10:00:00Z', isVip: false, tags: [],
  } as any);
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(
    <MemoryRouter initialEntries={['/inbox?conversation=conv_a']}>
      <QueryClientProvider client={queryClient}>
        <WhatsAppInbox />
      </QueryClientProvider>
    </MemoryRouter>,
  );
}

async function openDetails() {
  const button = (await screen.findAllByRole('button', { name: 'Customer details' }))[0];
  fireEvent.click(button);
  return (await screen.findByTestId('inbox-customer-panel')) as HTMLElement;
}

beforeEach(() => {
  vi.clearAllMocks();
  useWorkspaceStore.getState().setWorkspace({ id: 'biz_part1b', vertical: 'restaurant' });
  window.HTMLElement.prototype.scrollIntoView = vi.fn();
});
afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe('customer details in the inbox', () => {
  it('shows the phone number once when there is no real presence state', async () => {
    setup({ has_active_order: false, order: null });
    const panel = await openDetails();
    await screen.findByTestId('inbox-customer-location');
    const occurrences = (panel.textContent ?? '').split('+923001112233').length - 1;
    expect(occurrences).toBe(1);
  });

  it('still shows a real presence state such as online', async () => {
    setup({ has_active_order: false, order: null }, { presence: 'available', source: 'meta' });
    await openDetails();
    expect(await screen.findByText('Online now')).toBeTruthy();
  });

  it('does not repeat the order in progress below its own card', async () => {
    setup(ACTIVE);
    await openDetails();
    await screen.findByTestId('inbox-customer-location');
    expect(screen.queryByTestId('inbox-recent-order')).toBeNull();
  });

  it('links to the most recent order when no order is in progress', async () => {
    setup({ has_active_order: false, order: null });
    await openDetails();
    const recent = await screen.findByTestId('inbox-recent-order');
    expect(recent.textContent).toContain('Order OP-1002');
    expect(within(recent).getByRole('button', { name: 'Open order' })).toBeTruthy();
  });

  it('draws the restaurant customer context with tokens and sentence case', () => {
    const source = readFileSync(resolve(process.cwd(), 'src/verticals/adapters/customerContextAdapter.tsx'), 'utf8');
    const restaurant = source.slice(source.indexOf('export const restaurantCustomerAdapter'), source.indexOf('// 2. Salon Adapter'));
    expect(restaurant).not.toMatch(/uppercase|text-\[10px\]|brand-|#[0-9a-fA-F]{3,6}\b/);
    expect(restaurant).toContain('Saved delivery location');
  });
});
