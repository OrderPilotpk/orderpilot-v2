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

describe('INB-08: Mark As Unread State Fix', () => {
  let queryClient: QueryClient;
  let mockConversations: any[];

  beforeEach(() => {
    vi.clearAllMocks();
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_inb08_test', vertical: 'restaurant' });

    queryClient = new QueryClient({
      defaultOptions: {
        queries: { retry: false },
        mutations: { retry: false },
      },
    });

    window.HTMLElement.prototype.scrollIntoView = vi.fn();

    mockConversations = [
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
        isManuallyUnread: false,
        messages: [],
        lastMessage: 'Hello from A',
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
        unreadCount: 3,
        isManuallyUnread: false,
        messages: [],
        lastMessage: 'Hello from B',
      },
    ];

    vi.spyOn(conversationsApi, 'getPaginatedConversations').mockImplementation(async () => ({
      data: mockConversations as any,
      meta: { current_page: 1, per_page: 20, total: 2, last_page: 1 },
    }));
    vi.spyOn(conversationsApi, 'getConversations').mockImplementation(async () => mockConversations as any);
    vi.spyOn(conversationsApi, 'getConversationById').mockImplementation(async (id: string) => {
      return mockConversations.find((c) => c.id === id) as any;
    });
    vi.spyOn(conversationsApi, 'getConversationMessages').mockResolvedValue([]);
    vi.spyOn(conversationsApi, 'getActiveOrder').mockResolvedValue({ has_active_order: false, order: null } as any);
    vi.spyOn(conversationsApi, 'getPresence').mockResolvedValue({ presence: 'offline' } as any);
    vi.spyOn(conversationsApi, 'getProfilePicture').mockResolvedValue({ profile_picture_url: null } as any);
    vi.spyOn(conversationsApi, 'markAsRead').mockImplementation(async (id: string) => {
      const conv = mockConversations.find((c) => c.id === id);
      if (conv) {
        conv.unreadCount = 0;
        conv.isManuallyUnread = false;
      }
      return { success: true } as any;
    });
    vi.spyOn(conversationsApi, 'markAsUnread').mockImplementation(async (id: string) => {
      const conv = mockConversations.find((c) => c.id === id);
      if (conv) {
        conv.isManuallyUnread = true;
      }
      return { success: true } as any;
    });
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

  it('1. Mark active conversation unread -> indicator persists without immediate reversal', async () => {
    renderInbox('conv_a');

    await screen.findAllByText('Customer A');

    // Initially Customer A is read, no unread dot
    expect(screen.queryByTitle('Unread')).toBeNull();

    const markAsReadSpy = vi.spyOn(conversationsApi, 'markAsRead');
    const markAsUnreadSpy = vi.spyOn(conversationsApi, 'markAsUnread');
    markAsReadSpy.mockClear();

    // Open header options menu
    const headerMenuBtn = screen.getByTitle('Conversation options');
    fireEvent.click(headerMenuBtn);

    // Click "Mark as Unread"
    const markUnreadOption = await screen.findByText('Mark as unread');
    fireEvent.click(markUnreadOption);

    // markAsUnread called for conv_a
    await waitFor(() => {
      expect(markAsUnreadSpy).toHaveBeenCalledWith('conv_a');
    });

    // Unread indicator dot should appear and persist
    await waitFor(() => {
      expect(screen.getByTitle('Unread')).toBeTruthy();
    });

    // markAsRead must NOT have been called to reverse it
    expect(markAsReadSpy).not.toHaveBeenCalled();
  });

  it('2. Polling and query refetch -> indicator still persists while viewing', async () => {
    renderInbox('conv_a');

    await screen.findAllByText('Customer A');

    const markAsReadSpy = vi.spyOn(conversationsApi, 'markAsRead');
    markAsReadSpy.mockClear();

    // Mark active conversation unread via header options
    fireEvent.click(screen.getByTitle('Conversation options'));
    fireEvent.click(await screen.findByText('Mark as unread'));

    await waitFor(() => {
      expect(screen.getByTitle('Unread')).toBeTruthy();
    });

    // Simulate polling / background refetch
    await queryClient.refetchQueries();

    // Indicator must still persist and markAsRead was never called
    expect(screen.getByTitle('Unread')).toBeTruthy();
    expect(markAsReadSpy).not.toHaveBeenCalled();
  });

  it('3. Switch away and reopen -> conversation is automatically marked read', async () => {
    renderInbox('conv_a');

    await screen.findAllByText('Customer A');

    const markAsReadSpy = vi.spyOn(conversationsApi, 'markAsRead');
    markAsReadSpy.mockClear();

    // Mark Customer A unread
    fireEvent.click(screen.getByTitle('Conversation options'));
    fireEvent.click(await screen.findByText('Mark as unread'));

    await waitFor(() => {
      expect(screen.getByTitle('Unread')).toBeTruthy();
    });

    // Operator switches to Customer B
    const custBElements = await screen.findAllByText('Customer B');
    fireEvent.click(custBElements[0]);

    // Customer B is now active and its unread count is marked as read
    await waitFor(() => {
      expect(markAsReadSpy).toHaveBeenCalledWith('conv_b');
    });

    markAsReadSpy.mockClear();

    // Customer A is still shown as unread in sidebar while viewing B
    expect(screen.getByTitle('Unread')).toBeTruthy();

    // Operator clicks back on Customer A to reopen it
    const custAElements = await screen.findAllByText('Customer A');
    fireEvent.click(custAElements[0]);

    // Reopening Customer A triggers automatic mark-as-read
    await waitFor(() => {
      expect(markAsReadSpy).toHaveBeenCalledWith('conv_a');
    });

    // Unread indicator disappears
    await waitFor(() => {
      expect(screen.queryByTitle('Unread')).toBeNull();
    });
  });

  it('4. Explicit Mark as Read -> indicator disappears immediately', async () => {
    renderInbox('conv_a');

    await screen.findAllByText('Customer A');

    const markAsReadSpy = vi.spyOn(conversationsApi, 'markAsRead');

    // Mark as unread
    fireEvent.click(screen.getByTitle('Conversation options'));
    fireEvent.click(await screen.findByText('Mark as unread'));

    await waitFor(() => {
      expect(screen.getByTitle('Unread')).toBeTruthy();
    });

    markAsReadSpy.mockClear();

    // Now open header options again: option toggled to "Mark as Read"
    fireEvent.click(screen.getByTitle('Conversation options'));
    const markReadOption = await screen.findByText('Mark as read');
    fireEvent.click(markReadOption);

    // Explicit markAsRead called for conv_a
    await waitFor(() => {
      expect(markAsReadSpy).toHaveBeenCalledWith('conv_a');
    });

    // Unread dot disappears
    await waitFor(() => {
      expect(screen.queryByTitle('Unread')).toBeNull();
    });
  });

  it('5. Newly opened unread conversation -> existing auto-read behavior works', async () => {
    // Configure Customer A to be unread initially
    mockConversations[0].unreadCount = 2;

    const markAsReadSpy = vi.spyOn(conversationsApi, 'markAsRead');

    renderInbox('conv_a');

    await screen.findAllByText('Customer A');

    // Auto mark-as-read triggered upon initial open
    await waitFor(() => {
      expect(markAsReadSpy).toHaveBeenCalledWith('conv_a');
    });
  });

  it('6. Other conversations unread states remain unchanged', async () => {
    renderInbox('conv_a');

    await screen.findAllByText('Customer A');

    // Customer B has 3 unread messages in the sidebar
    expect(screen.getByText('3')).toBeTruthy();

    // Mark Customer A unread
    fireEvent.click(screen.getByTitle('Conversation options'));
    fireEvent.click(await screen.findByText('Mark as unread'));

    await waitFor(() => {
      expect(screen.getByTitle('Unread')).toBeTruthy();
    });

    // Customer B's unread badge '3' is still completely intact
    expect(screen.getByText('3')).toBeTruthy();
  });
});
