// @vitest-environment jsdom
import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { WhatsAppInbox } from '../features/inbox/WhatsAppInbox';
import { conversationsApi } from '../api/conversations.api';
import { useWorkspaceStore } from '../store/workspace.store';
import { Conversation } from '../types';

vi.mock('sonner', () => ({
  toast: {
    success: vi.fn(),
    error: vi.fn(),
    info: vi.fn(),
  },
}));

describe('INB-09: Conversation Fetch Error Handling', () => {
  let queryClient: QueryClient;

  const mockConversations: Conversation[] = [
    {
      id: 'conv_1',
      customerId: 'cust_1',
      customerName: 'Customer One',
      customerPhone: '+923001111111',
      handlingMode: 'human',
      isTakeoverActive: true,
      isAiHandled: false,
      isTest: false,
      isBlocked: false,
      unreadCount: 0,
      isManuallyUnread: false,
      messages: [],
      lastMessage: 'First message',
      lastMessageTime: '10:00 AM',
      tags: [],
    },
    {
      id: 'conv_2',
      customerId: 'cust_2',
      customerName: 'Customer Two',
      customerPhone: '+923002222222',
      handlingMode: 'human',
      isAiHandled: false,
      isTakeoverActive: true,
      isTest: false,
      isBlocked: false,
      unreadCount: 1,
      isManuallyUnread: false,
      messages: [],
      lastMessage: 'Second message',
      lastMessageTime: '10:05 AM',
      tags: [],
    },
  ];

  beforeEach(() => {
    vi.clearAllMocks();
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_inb09_test', vertical: 'restaurant' });

    queryClient = new QueryClient({
      defaultOptions: {
        queries: { retry: false },
        mutations: { retry: false },
      },
    });

    window.HTMLElement.prototype.scrollIntoView = vi.fn();

    vi.spyOn(conversationsApi, 'getConversationById').mockImplementation(async (id: string) => {
      return mockConversations.find((c) => c.id === id) as any;
    });
    vi.spyOn(conversationsApi, 'getConversationMessages').mockResolvedValue([]);
    vi.spyOn(conversationsApi, 'getActiveOrder').mockResolvedValue({ has_active_order: false, order: null } as any);
    vi.spyOn(conversationsApi, 'getPresence').mockResolvedValue({ presence: 'offline' } as any);
    vi.spyOn(conversationsApi, 'getProfilePicture').mockResolvedValue({ profile_picture_url: null } as any);
    vi.spyOn(conversationsApi, 'markAsRead').mockResolvedValue({ success: true } as any);
  });

  afterEach(() => {
    cleanup();
  });

  function renderInbox() {
    return render(
      <MemoryRouter initialEntries={['/inbox']}>
        <QueryClientProvider client={queryClient}>
          <WhatsAppInbox />
        </QueryClientProvider>
      </MemoryRouter>
    );
  }

  it('1. Initial fetch pending: loading state displayed', async () => {
    let resolveQuery!: (val: any) => void;
    const pendingPromise = new Promise((resolve) => {
      resolveQuery = resolve;
    });

    vi.spyOn(conversationsApi, 'getPaginatedConversations').mockImplementation(() => pendingPromise as any);

    renderInbox();

    // Verify loading indicator is present
    expect(screen.getByText('Loading conversations...')).toBeTruthy();

    // Verify empty state is NOT displayed while loading
    expect(screen.queryByText('Chats appear here when a customer messages your WhatsApp number.')).toBeNull();
    expect(screen.queryByText('Unable to load conversations.')).toBeNull();

    // Clean up pending promise
    resolveQuery({
      data: mockConversations,
      meta: { current_page: 1, per_page: 20, total: 2, last_page: 1 },
    });
  });

  it('2. Initial fetch fails: error state displayed, not empty state', async () => {
    vi.spyOn(conversationsApi, 'getPaginatedConversations').mockRejectedValue(new Error('500 Internal Server Error'));

    renderInbox();

    // Error state appears
    await waitFor(() => {
      expect(screen.getByText('Unable to load conversations.')).toBeTruthy();
    });

    // Retry button is displayed
    expect(screen.getByRole('button', { name: /retry/i })).toBeTruthy();

    // "No conversations found" is NOT displayed
    expect(screen.queryByText('Chats appear here when a customer messages your WhatsApp number.')).toBeNull();
  });

  it('3. Retry succeeds: conversations appear', async () => {
    let callCount = 0;
    vi.spyOn(conversationsApi, 'getPaginatedConversations').mockImplementation(async () => {
      callCount++;
      if (callCount === 1) {
        throw new Error('503 Service Unavailable');
      }
      return {
        data: mockConversations,
        meta: { current_page: 1, per_page: 20, total: 2, last_page: 1 },
      };
    });

    renderInbox();

    // Initial failure shows error state
    await waitFor(() => {
      expect(screen.getByText('Unable to load conversations.')).toBeTruthy();
    });

    const retryButton = screen.getByRole('button', { name: /retry/i });
    fireEvent.click(retryButton);

    // After retry succeeds, conversations appear
    await waitFor(() => {
      expect(screen.getAllByText('Customer One').length).toBeGreaterThan(0);
      expect(screen.getAllByText('Customer Two').length).toBeGreaterThan(0);
    });

    // Error state is gone
    expect(screen.queryByText('Unable to load conversations.')).toBeNull();
  });

  it('4. Successful empty response: correct empty message displayed', async () => {
    vi.spyOn(conversationsApi, 'getPaginatedConversations').mockResolvedValue({
      data: [],
      meta: { current_page: 1, per_page: 20, total: 0, last_page: 1 },
    });

    renderInbox();

    await waitFor(() => {
      expect(screen.getByText('Chats appear here when a customer messages your WhatsApp number.')).toBeTruthy();
    });

    // Error state is NOT shown
    expect(screen.queryByText('Unable to load conversations.')).toBeNull();
  });

  it('5. Background polling fails: previously loaded conversations remain visible', async () => {
    let callCount = 0;
    vi.spyOn(conversationsApi, 'getPaginatedConversations').mockImplementation(async () => {
      callCount++;
      if (callCount > 1) {
        throw new Error('Network timeout during background polling');
      }
      return {
        data: mockConversations,
        meta: { current_page: 1, per_page: 20, total: 2, last_page: 1 },
      };
    });

    renderInbox();

    // Initial load succeeds
    await waitFor(() => {
      expect(screen.getAllByText('Customer One').length).toBeGreaterThan(0);
    });

    // Trigger refetch (simulating polling failure)
    try {
      await queryClient.refetchQueries({ queryKey: ['conversations'] });
    } catch {
      // expected error
    }

    // Conversations MUST still be visible!
    expect(screen.getAllByText('Customer One').length).toBeGreaterThan(0);
    expect(screen.getAllByText('Customer Two').length).toBeGreaterThan(0);

    // Not replaced with full empty or error state
    expect(screen.queryByText('Chats appear here when a customer messages your WhatsApp number.')).toBeNull();

    // Restrained sync issue banner is visible
    await waitFor(() => {
      expect(screen.getByText(/Sync issue: Unable to refresh conversations/i)).toBeTruthy();
    });
  });

  it('6. Search/filter fetch failure: retry targets current query parameters', async () => {
    const fetchSpy = vi.spyOn(conversationsApi, 'getPaginatedConversations').mockResolvedValue({
      data: mockConversations,
      meta: { current_page: 1, per_page: 20, total: 2, last_page: 1 },
    });

    renderInbox();

    await waitFor(() => {
      expect(screen.getAllByText('Customer One').length).toBeGreaterThan(0);
    });

    // Switch filter to 'unread'
    fetchSpy.mockRejectedValueOnce(new Error('Filter fetch failed'));
    const unreadTab = screen.getByRole('button', { name: /^unread$/i });
    fireEvent.click(unreadTab);

    // Filter query fails
    await waitFor(() => {
      expect(screen.getByText(/Unable to load conversations\./i)).toBeTruthy();
    });

    // Click retry
    fetchSpy.mockResolvedValueOnce({
      data: [mockConversations[1]],
      meta: { current_page: 1, per_page: 20, total: 1, last_page: 1 },
    });
    const retryBtn = screen.getByRole('button', { name: /retry/i });
    fireEvent.click(retryBtn);

    // Verify refetch was targeted at filter: 'unread'
    await waitFor(() => {
      expect(fetchSpy).toHaveBeenLastCalledWith(
        expect.objectContaining({
          filter: 'unread',
        })
      );
    });
  });

  it('7. Existing pagination and conversation selection still work', async () => {
    const fetchSpy = vi.spyOn(conversationsApi, 'getPaginatedConversations').mockResolvedValue({
      data: mockConversations,
      meta: { current_page: 1, per_page: 2, total: 4, last_page: 2 },
    });

    renderInbox();

    await waitFor(() => {
      expect(screen.getAllByText('Customer One').length).toBeGreaterThan(0);
    });

    // Pagination controls visible
    expect(screen.getByText('Page 1 of 2')).toBeTruthy();

    // Click Next page
    const nextBtn = screen.getByRole('button', { name: /next/i });
    fireEvent.click(nextBtn);

    await waitFor(() => {
      expect(fetchSpy).toHaveBeenCalledWith(
        expect.objectContaining({
          page: 2,
        })
      );
    });

    // Clicking conversation selects it
    await waitFor(() => {
      expect(screen.getAllByText('Customer Two').length).toBeGreaterThan(0);
    });

    const custTwoBtns = screen.getAllByText('Customer Two');
    fireEvent.click(custTwoBtns[0]);

    await waitFor(() => {
      expect(screen.getAllByText('Customer Two').length).toBeGreaterThan(0);
    });
  });
});
