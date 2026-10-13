// @vitest-environment jsdom
import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { WhatsAppInbox } from '../features/inbox/WhatsAppInbox';
import { conversationsApi } from '../api/conversations.api';
import { useWorkspaceStore } from '../store/workspace.store';
import { toast } from 'sonner';

vi.mock('sonner', () => ({
  toast: {
    success: vi.fn(),
    error: vi.fn(),
    info: vi.fn(),
  },
}));

describe('INB-05: Historical Message Search Isolation', () => {
  let queryClient: QueryClient;

  const mockConversations = [
    {
      id: 'conv_a',
      customerId: 'cust_a',
      customerName: 'Customer A',
      customerPhone: '+923001111111',
      handlingMode: 'human',
      isTakeoverActive: true,
      isTest: false,
      isBlocked: false,
      unreadCount: 0,
      messages: [
        { id: 'msg_a_1', content: 'Recent message in A', sender: 'customer', createdAt: '2026-10-10T10:00:00Z', timestamp: '10:00 AM' },
      ],
      lastMessage: 'Recent message in A',
    },
    {
      id: 'conv_b',
      customerId: 'cust_b',
      customerName: 'Customer B',
      customerPhone: '+923002222222',
      handlingMode: 'human',
      isTakeoverActive: true,
      isTest: false,
      isBlocked: false,
      unreadCount: 0,
      messages: [
        { id: 'msg_b_1', content: 'Recent message in B', sender: 'customer', createdAt: '2026-10-10T10:05:00Z', timestamp: '10:05 AM' },
      ],
      lastMessage: 'Recent message in B',
    },
  ];

  beforeEach(() => {
    vi.clearAllMocks();
    useWorkspaceStore.getState().setBusinesses([{ id: 'biz_inb05_test', role: 'owner' }]);
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_inb05_test', vertical: 'restaurant' });
    useWorkspaceStore.getState().setUser({ id: 'user_inb05', role: 'owner' });

    queryClient = new QueryClient({
      defaultOptions: {
        queries: { retry: false },
        mutations: { retry: false },
      },
    });

    window.HTMLElement.prototype.scrollIntoView = vi.fn();

    vi.spyOn(conversationsApi, 'getPaginatedConversations').mockResolvedValue({
      data: mockConversations as any,
      meta: { current_page: 1, per_page: 20, total: 2, last_page: 1 },
    });
    vi.spyOn(conversationsApi, 'getConversations').mockResolvedValue(mockConversations as any);
    vi.spyOn(conversationsApi, 'getConversationById').mockImplementation(async (id: string) => {
      return mockConversations.find((c) => c.id === id) as any;
    });
    vi.spyOn(conversationsApi, 'getConversationMessages').mockImplementation(async (id: string | null) => {
      const conv = mockConversations.find((c) => c.id === id);
      return (conv ? conv.messages : []) as any;
    });
    vi.spyOn(conversationsApi, 'getActiveOrder').mockResolvedValue({ has_active_order: false, order: null } as any);
    vi.spyOn(conversationsApi, 'getPresence').mockResolvedValue({ presence: 'offline' } as any);
    vi.spyOn(conversationsApi, 'getProfilePicture').mockResolvedValue({ profile_picture_url: null } as any);
    vi.spyOn(conversationsApi, 'markAsRead').mockResolvedValue({ success: true } as any);
    vi.spyOn(conversationsApi, 'clearChat').mockResolvedValue({ success: true } as any);
  });

  afterEach(() => {
    cleanup();
  });

  function renderInbox(initialConv = 'conv_a') {
    return render(
      <MemoryRouter initialEntries={[`/inbox?conversation=${initialConv}`]}>
        <QueryClientProvider client={queryClient}>
          <WhatsAppInbox />
        </QueryClientProvider>
      </MemoryRouter>
    );
  }

  it('1. Customer A context request starts, switch to B, A resolves late: Customer B remains untouched', async () => {
    let resolveContextA!: (val: any) => void;
    const contextPromiseA = new Promise((resolve) => {
      resolveContextA = resolve;
    });

    vi.spyOn(conversationsApi, 'searchMessages').mockImplementation(async (convId, query) => {
      if (convId === 'conv_a' && query === 'secret') {
        return [
          { id: 'msg_secret_a', content: 'Secret invoice Rs 50,000 for A', sender: 'customer', timestamp: '9:00 AM' },
        ] as any;
      }
      return [];
    });

    vi.spyOn(conversationsApi, 'getMessageContext').mockImplementation((convId: string) => {
      if (convId === 'conv_a') {
        return contextPromiseA as any;
      }
      return Promise.resolve({ target_id: '', messages: [], has_more_before: false, has_more_after: false }) as any;
    });

    renderInbox('conv_a');

    // Customer A is active
    const elementsA = await screen.findAllByText('Customer A');
    expect(elementsA.length).toBeGreaterThan(0);
    const input = await screen.findByPlaceholderText('Type your message...');
    expect(input).toBeTruthy();

    // Open message search in Customer A
    const searchButton = screen.getByTitle('Search inside this conversation');
    fireEvent.click(searchButton);

    const searchInput = await screen.findByPlaceholderText('Search in this chat...');
    fireEvent.change(searchInput, { target: { value: 'secret' } });

    // Wait for search result dropdown to appear
    const searchResultItem = await screen.findByText('Secret invoice Rs 50,000 for A');
    expect(searchResultItem).toBeTruthy();

    // Click "Load & Jump" for message in A (triggers getMessageContext for conv_a)
    const loadAndJumpBtn = await screen.findByText('Load & Jump');
    fireEvent.click(loadAndJumpBtn);

    // Operator immediately switches to Customer B before context resolves
    const customerBElements = await screen.findAllByText('Customer B');
    fireEvent.click(customerBElements[0]);

    // Verify Customer B is now active
    await waitFor(() => {
      const bHeaders = screen.getAllByText('Customer B');
      expect(bHeaders.length).toBeGreaterThan(0);
    });

    // Now resolve Customer A's late message context response
    resolveContextA({
      target_id: 'msg_secret_a',
      messages: [
        { id: 'msg_secret_a_before', conversationId: 'conv_a', content: 'Context before secret A', sender: 'customer', createdAt: '2026-10-09T08:50:00Z', timestamp: '8:50 AM' },
        { id: 'msg_secret_a', conversationId: 'conv_a', content: 'Secret invoice Rs 50,000 for A', sender: 'customer', createdAt: '2026-10-09T09:00:00Z', timestamp: '9:00 AM' },
        { id: 'msg_secret_a_after', conversationId: 'conv_a', content: 'Context after secret A', sender: 'ai', createdAt: '2026-10-09T09:05:00Z', timestamp: '9:05 AM' },
      ],
      has_more_before: false,
      has_more_after: false,
    });

    // Wait for microtasks and timers
    await new Promise((r) => setTimeout(r, 200));

    // CRITICAL: Customer B's thread MUST NOT contain any of Customer A's messages!
    expect(screen.queryByText('Secret invoice Rs 50,000 for A')).toBeNull();
    expect(screen.queryByText('Context before secret A')).toBeNull();
    expect(screen.queryByText('Context after secret A')).toBeNull();
    expect(screen.getAllByText('Recent message in B').length).toBeGreaterThan(0);
  });

  it('2. Customer B valid historical search still works correctly', async () => {
    vi.spyOn(conversationsApi, 'searchMessages').mockImplementation(async (convId, query) => {
      if (convId === 'conv_b' && query === 'order') {
        return [
          { id: 'msg_hist_b', content: 'Historical burger order for B', sender: 'customer', timestamp: '昨天 8:00 PM' },
        ] as any;
      }
      return [];
    });

    vi.spyOn(conversationsApi, 'getMessageContext').mockImplementation(async (convId: string, msgId: string) => {
      if (convId === 'conv_b' && msgId === 'msg_hist_b') {
        return {
          target_id: 'msg_hist_b',
          messages: [
            { id: 'msg_hist_b_prev', conversationId: 'conv_b', content: 'B menu inquiry', sender: 'customer', createdAt: '2026-10-08T19:55:00Z', timestamp: '7:55 PM', status: 'delivered' },
            { id: 'msg_hist_b', conversationId: 'conv_b', content: 'Historical burger order for B', sender: 'customer', createdAt: '2026-10-08T20:00:00Z', timestamp: '8:00 PM', status: 'delivered' },
          ],
          has_more_before: false,
          has_more_after: false,
        } as any;
      }
      return { target_id: '', messages: [], has_more_before: false, has_more_after: false } as any;
    });

    renderInbox('conv_b');

    const elementsB = await screen.findAllByText('Customer B');
    expect(elementsB.length).toBeGreaterThan(0);

    // Open search in Customer B
    const searchButton = screen.getByTitle('Search inside this conversation');
    fireEvent.click(searchButton);

    const searchInput = await screen.findByPlaceholderText('Search in this chat...');
    fireEvent.change(searchInput, { target: { value: 'order' } });

    // Click "Load & Jump"
    const loadAndJumpBtn = await screen.findByText('Load & Jump');
    fireEvent.click(loadAndJumpBtn);

    // Message is loaded into Customer B's thread
    await waitFor(() => {
      expect(screen.getAllByText('Historical burger order for B').length).toBeGreaterThan(0);
      expect(screen.getByText('B menu inquiry')).toBeTruthy();
    });
  });

  it('3. Multiple overlapping requests in A: superseded responses cannot overwrite newer context', async () => {
    let resolveFirstReq!: (val: any) => void;
    let resolveSecondReq!: (val: any) => void;

    const firstPromise = new Promise((resolve) => {
      resolveFirstReq = resolve;
    });
    const secondPromise = new Promise((resolve) => {
      resolveSecondReq = resolve;
    });

    vi.spyOn(conversationsApi, 'searchMessages').mockImplementation(async (convId, query) => {
      if (convId === 'conv_a') {
        return [
          { id: 'msg_first', content: 'First older search result', sender: 'customer', timestamp: '8:00 AM' },
          { id: 'msg_second', content: 'Second newer search result', sender: 'customer', timestamp: '9:00 AM' },
        ] as any;
      }
      return [];
    });

    let reqCount = 0;
    vi.spyOn(conversationsApi, 'getMessageContext').mockImplementation((convId: string, msgId: string) => {
      reqCount++;
      if (msgId === 'msg_first') {
        return firstPromise as any;
      }
      if (msgId === 'msg_second') {
        return secondPromise as any;
      }
      return Promise.resolve({ target_id: '', messages: [] }) as any;
    });

    renderInbox('conv_a');

    await screen.findAllByText('Customer A');

    // Open search in Customer A
    const searchButton = screen.getByTitle('Search inside this conversation');
    fireEvent.click(searchButton);

    const searchInput = await screen.findByPlaceholderText('Search in this chat...');
    fireEvent.change(searchInput, { target: { value: 'search' } });

    // Search results dropdown shows both items
    const firstResult = await screen.findByText('First older search result');
    expect(firstResult).toBeTruthy();

    // Trigger Request 1
    fireEvent.click(firstResult);

    // Quickly trigger Request 2 before Request 1 resolves
    const secondResult = await screen.findByText('Second newer search result');
    fireEvent.click(secondResult);

    // Now resolve the SECOND (newer) request first
    resolveSecondReq({
      target_id: 'msg_second',
      messages: [
        { id: 'msg_second', conversationId: 'conv_a', content: 'Authoritative second context', sender: 'customer', createdAt: '2026-10-10T09:00:00Z', timestamp: '9:00 AM' },
      ],
      has_more_before: false,
      has_more_after: false,
    });

    await waitFor(() => {
      expect(screen.getByText('Authoritative second context')).toBeTruthy();
    });

    // Now late FIRST request resolves: it was superseded and MUST NOT overwrite or highlight
    resolveFirstReq({
      target_id: 'msg_first',
      messages: [
        { id: 'msg_first', conversationId: 'conv_a', content: 'Stale first context', sender: 'customer', createdAt: '2026-10-10T08:00:00Z', timestamp: '8:00 AM' },
      ],
      has_more_before: false,
      has_more_after: false,
    });

    await new Promise((r) => setTimeout(r, 200));

    // Stale superseded request was safely discarded
    expect(screen.queryByText('Stale first context')).toBeNull();
    expect(screen.getByText('Authoritative second context')).toBeTruthy();
  });

  it('4. Clear Chat while context request is pending: old history cannot reappear', async () => {
    let resolveContextA!: (val: any) => void;
    const contextPromise = new Promise((resolve) => {
      resolveContextA = resolve;
    });

    vi.spyOn(conversationsApi, 'searchMessages').mockResolvedValue([
      { id: 'msg_pending', content: 'Message pending clear', sender: 'customer', timestamp: '8:30 AM' },
    ] as any);

    vi.spyOn(conversationsApi, 'clearChat').mockImplementation(async (convId: string) => {
      const conv = mockConversations.find((c) => c.id === convId);
      if (conv) {
        conv.messages = [];
        (conv as any).clearedAt = new Date().toISOString();
      }
      return { success: true } as any;
    });

    vi.spyOn(conversationsApi, 'getMessageContext').mockImplementation(() => contextPromise as any);

    renderInbox('conv_a');

    await screen.findAllByText('Customer A');

    // Start search and click Load & Jump
    const searchButton = screen.getByTitle('Search inside this conversation');
    fireEvent.click(searchButton);

    const searchInput = await screen.findByPlaceholderText('Search in this chat...');
    fireEvent.change(searchInput, { target: { value: 'pending' } });

    const searchItem = await screen.findByText('Message pending clear');
    fireEvent.click(searchItem);

    // Operator clears chat history while request is still pending
    // Open conversation menu
    const moreMenuBtn = screen.getByTitle('Conversation options');
    fireEvent.click(moreMenuBtn);

    const clearChatBtn = await screen.findByText('Clear Chat History');
    fireEvent.click(clearChatBtn);

    // Confirm Clear Chat Modal
    const confirmClearBtn = await screen.findByRole('button', { name: /Clear History/i });
    fireEvent.click(confirmClearBtn);

    // Chat history cleared
    await waitFor(() => {
      expect(screen.getByText(/Chat history was cleared/i)).toBeTruthy();
    });

    // Now late context request resolves
    resolveContextA({
      target_id: 'msg_pending',
      messages: [
        { id: 'msg_pending', conversationId: 'conv_a', content: 'Ghost message after clear', sender: 'customer', createdAt: '2026-10-10T08:30:00Z', timestamp: '8:30 AM' },
      ],
      has_more_before: false,
      has_more_after: false,
    });

    await new Promise((r) => setTimeout(r, 200));

    // Ghost historical messages must NEVER reappear in cleared thread!
    expect(screen.queryByText('Ghost message after clear')).toBeNull();
    expect(screen.getByText(/Chat history was cleared/i)).toBeTruthy();
  });

  it('5. Search results remain associated with the correct conversation', async () => {
    const searchSpy = vi.spyOn(conversationsApi, 'searchMessages').mockImplementation(async (convId, query) => {
      if (convId === 'conv_a') {
        return [{ id: 'res_a', content: 'Query match for Customer A', sender: 'customer', timestamp: '9:00 AM' }] as any;
      }
      if (convId === 'conv_b') {
        return [{ id: 'res_b', content: 'Query match for Customer B', sender: 'customer', timestamp: '9:15 AM' }] as any;
      }
      return [];
    });

    renderInbox('conv_a');

    await screen.findAllByText('Customer A');

    // Search in Customer A
    const searchBtn = screen.getByTitle('Search inside this conversation');
    fireEvent.click(searchBtn);

    const searchInput = await screen.findByPlaceholderText('Search in this chat...');
    fireEvent.change(searchInput, { target: { value: 'match' } });

    await waitFor(() => {
      expect(searchSpy).toHaveBeenCalledWith('conv_a', 'match');
      expect(screen.getByText('Query match for Customer A')).toBeTruthy();
    });

    // Switch to Customer B
    const customerBElements = await screen.findAllByText('Customer B');
    fireEvent.click(customerBElements[0]);

    // Search in Customer B
    await waitFor(() => {
      expect(screen.getAllByText('Customer B').length).toBeGreaterThan(0);
    });

    // In Customer B, previous Customer A's search results are NOT shown
    expect(screen.queryByText('Query match for Customer A')).toBeNull();

    // Open search in Customer B
    const searchBtnB = screen.getByTitle('Search inside this conversation');
    fireEvent.click(searchBtnB);

    const searchInputB = await screen.findByPlaceholderText('Search in this chat...');
    fireEvent.change(searchInputB, { target: { value: 'match' } });

    await waitFor(() => {
      expect(searchSpy).toHaveBeenCalledWith('conv_b', 'match');
      expect(screen.getByText('Query match for Customer B')).toBeTruthy();
    });
  });
});
