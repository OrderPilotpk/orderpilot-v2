// @vitest-environment jsdom
import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { WhatsAppInbox, messageAuthor, messageDayLabel } from '../features/inbox/WhatsAppInbox';
import { ActiveOrderReceiptCard } from '../features/inbox/ActiveOrderReceiptCard';
import { conversationsApi } from '../api/conversations.api';
import { useWorkspaceStore } from '../store/workspace.store';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));

/**
 * Part 2 of the dashboard redesign: the WhatsApp inbox. A counter where staff answer customers quickly: a two-screen flow on phones,
 * one plain line about who is answering with the one action that changes it, labelled message sides and a composer pinned at the bottom.
 */
const MESSAGES = [
  { id: 'm1', conversationId: 'conv_a', content: 'Do you deliver to Latifabad?', sender: 'customer', createdAt: '2026-11-23T10:00:00Z', timestamp: '10:00 AM', status: 'read' },
  { id: 'm2', conversationId: 'conv_a', content: 'Yes, delivery is Rs 150.', sender: 'ai', createdAt: '2026-11-23T10:00:30Z', timestamp: '10:00 AM', status: 'read' },
  { id: 'm3', conversationId: 'conv_a', content: 'I will call you in a minute.', sender: 'operator', senderName: 'Sana', createdAt: '2026-11-23T10:02:00Z', timestamp: '10:02 AM', status: 'delivered' },
];

let conversations: any[];

function makeConversations(mode: 'ai' | 'ai_paused' | 'human') {
  return [
    {
      id: 'conv_a', customerId: 'cust_a', customerName: 'Customer A', customerPhone: '+923001111111', handlingMode: mode,
      isTakeoverActive: mode === 'human', isAiPaused: mode === 'ai_paused', isTest: false, isBlocked: false, unreadCount: 0, isManuallyUnread: false,
      messages: MESSAGES, lastMessage: 'I will call you in a minute.', lastMessageTime: '10:02 AM',
    },
    {
      id: 'conv_b', customerId: 'cust_b', customerName: 'Customer B', customerPhone: '+923002222222', handlingMode: 'ai',
      isTakeoverActive: false, isTest: false, isBlocked: false, unreadCount: 2, isManuallyUnread: false, aiStatus: 'needs_attention',
      messages: [], lastMessage: 'Hello?', lastMessageTime: '9:40 AM',
    },
  ];
}

function mockApis(mode: 'ai' | 'ai_paused' | 'human') {
  conversations = makeConversations(mode);
  vi.spyOn(conversationsApi, 'getPaginatedConversations').mockImplementation(async () => ({
    data: conversations as any,
    meta: { current_page: 1, per_page: 20, total: conversations.length, last_page: 1 },
  }));
  vi.spyOn(conversationsApi, 'getConversations').mockImplementation(async () => conversations as any);
  vi.spyOn(conversationsApi, 'getConversationById').mockImplementation(async (id: string) => conversations.find((c) => c.id === id) as any);
  vi.spyOn(conversationsApi, 'getConversationMessages').mockImplementation(async (id: string | null) => (id === 'conv_a' ? (MESSAGES as any) : []));
  vi.spyOn(conversationsApi, 'getActiveOrder').mockResolvedValue({ has_active_order: false, order: null } as any);
  vi.spyOn(conversationsApi, 'getPresence').mockResolvedValue({ presence: 'unsupported', source: 'unknown' } as any);
  vi.spyOn(conversationsApi, 'getProfilePicture').mockResolvedValue({ profile_picture_url: null, source: 'none' } as any);
  vi.spyOn(conversationsApi, 'markAsRead').mockResolvedValue({ success: true } as any);
  vi.spyOn(conversationsApi, 'takeover').mockImplementation(async (id: string) => conversations.find((c) => c.id === id));
  vi.spyOn(conversationsApi, 'returnToAi').mockImplementation(async (id: string) => conversations.find((c) => c.id === id));
  vi.spyOn(conversationsApi, 'pauseAi').mockImplementation(async (id: string) => conversations.find((c) => c.id === id));
  vi.spyOn(conversationsApi, 'resumeAi').mockImplementation(async (id: string) => conversations.find((c) => c.id === id));
}

function renderInbox(entry = '/inbox?conversation=conv_a') {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(
    <MemoryRouter initialEntries={[entry]}>
      <QueryClientProvider client={queryClient}>
        <WhatsAppInbox />
      </QueryClientProvider>
    </MemoryRouter>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  useWorkspaceStore.getState().setWorkspace({ id: 'biz_part2', vertical: 'restaurant' });
  window.HTMLElement.prototype.scrollIntoView = vi.fn();
});
afterEach(() => cleanup());

describe('phone flow: chat list, then the conversation, then back', () => {
  it('shows one screen at a time and the back button returns to the list', async () => {
    mockApis('human');
    renderInbox('/inbox');
    const list = await screen.findByTestId('inbox-list');
    const thread = screen.getByTestId('inbox-thread');
    // The list is the phone screen first; the thread is hidden on phones until a chat is opened.
    expect(list.className).not.toMatch(/(^|\s)hidden(\s|$)/);
    expect(thread.className).toMatch(/(^|\s)hidden(\s|$)/);

    const rowButton = (await within(list).findByText('Customer B')).closest('button')!;
    fireEvent.click(rowButton);

    await waitFor(() => expect(list.className).toMatch(/(^|\s)hidden(\s|$)/));
    expect(thread.className).not.toMatch(/(^|\s)hidden(\s|$)/);
    expect(rowButton.getAttribute('aria-current')).toBe('true');

    fireEvent.click(screen.getByRole('button', { name: 'Back to chats' }));
    await waitFor(() => expect(list.className).not.toMatch(/(^|\s)hidden(\s|$)/));
    expect(thread.className).toMatch(/(^|\s)hidden(\s|$)/);
  });

  it('writes a state on a row only when it changes what staff should do', async () => {
    mockApis('human');
    renderInbox();
    const rows = await screen.findAllByTestId('inbox-row');
    const rowA = rows.find((r) => r.textContent?.includes('Customer A'))!;
    const rowB = rows.find((r) => r.textContent?.includes('Customer B'))!;
    expect(rowA.textContent).toContain('You are replying');
    expect(rowB.textContent).toContain('Needs a person');
    // the default ("the assistant is handling it") is not written on every row
    expect(screen.queryByText('AI Handled')).toBeNull();
    // unread count is shown with a name for assistive technology
    expect(within(rowB).getByTitle('Unread messages').textContent).toBe('2');
  });
});

describe('who is answering: one line, one action that matches the state', () => {
  const cases = [
    { mode: 'ai' as const, label: 'Take over', api: 'takeover' as const, text: 'The assistant is answering this customer.' },
    { mode: 'human' as const, label: 'Hand back to assistant', api: 'returnToAi' as const, text: 'You are replying.' },
    { mode: 'ai_paused' as const, label: 'Resume assistant', api: 'resumeAi' as const, text: 'The assistant is paused.' },
  ];

  it.each(cases)('$mode shows "$label" and nothing else that changes the hand-off', async ({ mode, label, api, text }) => {
    mockApis(mode);
    renderInbox();
    const line = await screen.findByTestId('inbox-handling-line');
    await waitFor(() => expect(line.textContent).toContain(text));
    const actions = within(line).getAllByRole('button');
    expect(actions).toHaveLength(1);
    expect(actions[0].textContent).toBe(label);

    // the conversation header no longer repeats a take-over or hand-back button
    const header = screen.getByTestId('inbox-thread').querySelector('header')!;
    expect(within(header).queryByRole('button', { name: /take over|hand back|resume|return to ai/i })).toBeNull();

    fireEvent.click(actions[0]);
    await waitFor(() => expect(conversationsApi[api]).toHaveBeenCalledWith('conv_a'));
  });

  it('keeps pausing the assistant available in the conversation options', async () => {
    mockApis('ai');
    renderInbox();
    await screen.findByTestId('inbox-handling-line');
    fireEvent.click(screen.getByRole('button', { name: 'Conversation options' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Pause assistant' }));
    await waitFor(() => expect(conversationsApi.pauseAi).toHaveBeenCalledWith('conv_a'));
  });

  it('on phones moves search into the options menu so the name fits, and it still opens message search (Part 3)', async () => {
    mockApis('ai');
    renderInbox();
    await screen.findByTestId('inbox-handling-line');
    // The header button is hidden on phones (CSS); the same action is in the menu.
    expect(screen.getByRole('button', { name: 'Search inside this conversation' }).className).toMatch(/hidden sm:inline-flex/);
    fireEvent.click(screen.getByRole('button', { name: 'Conversation options' }));
    const phoneTools = await screen.findByTestId('inbox-thread-menu-phone-tools');
    expect(phoneTools.className).toMatch(/\bsm:hidden\b/);
    fireEvent.click(within(phoneTools).getByRole('button', { name: 'Search messages' }));
    expect(screen.getByRole('button', { name: 'Search inside this conversation' }).getAttribute('aria-pressed')).toBe('true');
    expect(screen.queryByTestId('inbox-thread-menu')).toBeNull();
  });
});

describe('the composer', () => {
  it('has a labelled field and a named send button, pinned below the scrolling thread', async () => {
    mockApis('human');
    renderInbox();
    const composer = await screen.findByTestId('inbox-composer');
    const field = within(composer).getByLabelText('Reply to Customer A');
    expect(field.getAttribute('placeholder')).toBe('Type a reply');
    const send = within(composer).getByRole('button', { name: 'Send' });
    expect(send.className).toMatch(/\bh-11\b/);

    const thread = screen.getByTestId('inbox-thread');
    const log = within(thread).getByRole('log', { name: 'Messages' });
    expect(log.className).toMatch(/\bflex-1\b/);
    expect(log.className).toMatch(/\boverflow-y-auto\b/);
    expect(composer.className).toMatch(/\bshrink-0\b/);
    // the composer comes after the message log, so it stays at the bottom of the column
    expect(log.compareDocumentPosition(composer) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });
});

describe('message sides are labelled for screen readers', () => {
  it('reads out who wrote each bubble', async () => {
    mockApis('human');
    renderInbox();
    await screen.findByText('Do you deliver to Latifabad?');
    const bubbles = screen.getAllByTestId('inbox-message');
    const bySide = Object.fromEntries(bubbles.map((b) => [b.getAttribute('data-side'), b]));
    expect(bySide.customer.querySelector('.sr-only')?.textContent).toBe('Customer: ');
    expect(bySide.assistant.querySelector('.sr-only')?.textContent).toBe('Assistant: ');
    expect(bySide.staff.querySelector('.sr-only')?.textContent).toBe('Sana (staff): ');
    // customer messages sit on the left, the restaurant's on the right
    expect(bySide.customer.className).toContain('justify-start');
    expect(bySide.assistant.className).toContain('justify-end');
    expect(bySide.staff.className).toContain('justify-end');
  });

  it('names the author in plain words', () => {
    expect(messageAuthor({ sender: 'customer' })).toEqual({ visible: '', spoken: 'Customer' });
    expect(messageAuthor({ sender: 'ai', senderName: 'OrderPilot AI' })).toEqual({ visible: 'Assistant', spoken: 'Assistant' });
    expect(messageAuthor({ sender: 'operator', senderName: 'Sana' })).toEqual({ visible: 'Sana', spoken: 'Sana (staff)' });
    expect(messageAuthor({ sender: 'operator' })).toEqual({ visible: 'Staff', spoken: 'Staff (staff)' });
  });

  it('groups the thread by day', () => {
    const now = new Date(2026, 10, 23, 15, 0);
    expect(messageDayLabel(new Date(2026, 10, 23, 9, 0).toISOString(), now)).toBe('Today');
    expect(messageDayLabel(new Date(2026, 10, 22, 21, 0).toISOString(), now)).toBe('Yesterday');
    expect(messageDayLabel(undefined, now)).toBeNull();
    expect(messageDayLabel('not a date', now)).toBeNull();
  });
});

describe('the order in progress beside the chat', () => {
  it('is drawn as a chit with item lines, the total and one action', () => {
    const onViewOrder = vi.fn();
    render(
      <ActiveOrderReceiptCard
        onViewOrder={onViewOrder}
        order={{
          id: 'o1', orderNumber: 'OP-1001', status: 'new', fulfillmentType: 'delivery', deliveryAddress: 'House 34, Latifabad', subtotal: 1550,
          deliveryFee: 150, discount: 0, total: 1700, paymentMethod: 'cod', paymentStatus: 'pending', placedAt: '2026-11-23T10:00:00Z', activeOrdersCount: 1,
          items: [{ id: 'i1', name: 'Zinger Burger', quantity: 2, unitPrice: 550, lineTotal: 1100 } as any],
        }}
      />,
    );
    const chit = screen.getByTestId('inbox-active-order');
    expect(chit.className).toContain('chit');
    expect(chit.textContent).toContain('Zinger Burger');
    expect(chit.textContent).toContain('Cash on delivery');
    expect(chit.textContent).toContain('Not paid yet');
    const buttons = within(chit).getAllByRole('button');
    expect(buttons).toHaveLength(1);
    fireEvent.click(buttons[0]);
    expect(onViewOrder).toHaveBeenCalledWith('o1');
  });

  it('says plainly when there is no order', () => {
    render(<ActiveOrderReceiptCard order={null} onViewOrder={vi.fn()} />);
    expect(screen.getByText('No order in progress for this customer.')).toBeTruthy();
  });
});
