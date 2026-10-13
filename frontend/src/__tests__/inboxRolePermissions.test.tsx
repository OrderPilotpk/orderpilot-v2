// @vitest-environment jsdom
import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { WhatsAppInbox } from '../features/inbox/WhatsAppInbox';
import { conversationsApi } from '../api/conversations.api';
import { useWorkspaceStore } from '../store/workspace.store';
import { Conversation, ChatMessage } from '../types';

vi.mock('sonner', () => ({
  toast: {
    success: vi.fn(),
    error: vi.fn(),
    info: vi.fn(),
  },
}));

describe('INB-10: Inbox Role-Based UI Permissions', () => {
  let queryClient: QueryClient;

  const mockConversations: Conversation[] = [
    {
      id: 'conv_1',
      customerId: 'cust_1',
      customerName: 'Customer Alpha',
      customerPhone: '+923001111111',
      handlingMode: 'human',
      isTakeoverActive: true,
      isAiHandled: false,
      isTest: false,
      isBlocked: false,
      unreadCount: 0,
      isManuallyUnread: false,
      messages: [],
      lastMessage: 'Hello alpha',
      lastMessageTime: '10:00 AM',
      tags: [],
    },
    {
      id: 'conv_2_blocked',
      customerId: 'cust_2',
      customerName: 'Customer Blocked',
      customerPhone: '+923002222222',
      handlingMode: 'human',
      isTakeoverActive: true,
      isAiHandled: false,
      isTest: false,
      isBlocked: true,
      unreadCount: 0,
      isManuallyUnread: false,
      messages: [],
      lastMessage: 'Blocked convo',
      lastMessageTime: '10:05 AM',
      tags: [],
    },
  ];

  const mockMessages: ChatMessage[] = [
    {
      id: 'msg_1',
      conversationId: 'conv_1',
      sender: 'customer',
      content: 'Can I order?',
      timestamp: '10:00 AM',
      status: 'read',
    },
    {
      id: 'msg_2',
      conversationId: 'conv_1',
      sender: 'operator',
      content: 'Yes sure!',
      timestamp: '10:01 AM',
      status: 'delivered',
    },
  ];

  beforeEach(() => {
    vi.clearAllMocks();

    queryClient = new QueryClient({
      defaultOptions: {
        queries: { retry: false },
        mutations: { retry: false },
      },
    });

    window.HTMLElement.prototype.scrollIntoView = vi.fn();

    vi.spyOn(conversationsApi, 'getPaginatedConversations').mockResolvedValue({
      data: mockConversations,
      meta: { current_page: 1, per_page: 20, total: 2, last_page: 1 },
    });

    vi.spyOn(conversationsApi, 'getConversationById').mockImplementation(async (id: string) => {
      return mockConversations.find((c) => c.id === id) as any;
    });

    vi.spyOn(conversationsApi, 'getConversationMessages').mockResolvedValue(mockMessages);
    vi.spyOn(conversationsApi, 'getActiveOrder').mockResolvedValue({ has_active_order: false, order: null } as any);
    vi.spyOn(conversationsApi, 'getPresence').mockResolvedValue({ presence: 'offline' } as any);
    vi.spyOn(conversationsApi, 'getProfilePicture').mockResolvedValue({ profile_picture_url: null } as any);
    vi.spyOn(conversationsApi, 'markAsRead').mockResolvedValue({ success: true } as any);
    vi.spyOn(conversationsApi, 'markAsUnread').mockResolvedValue({ success: true } as any);
    vi.spyOn(conversationsApi, 'pinConversation').mockResolvedValue({ success: true } as any);
    vi.spyOn(conversationsApi, 'archiveConversation').mockResolvedValue({ success: true } as any);
    vi.spyOn(conversationsApi, 'sendMessage').mockResolvedValue({
      id: 'msg_3',
      conversation_id: 'conv_1',
      sender_type: 'operator',
      body: 'Operator reply',
      status: 'sent',
      created_at: new Date().toISOString(),
    } as any);
    vi.spyOn(conversationsApi, 'createTestConversation').mockResolvedValue({
      id: 'conv_test_new',
      customer_id: 'cust_new',
      status: 'open',
    } as any);
    vi.spyOn(conversationsApi, 'blockConversation').mockResolvedValue({ success: true } as any);
    vi.spyOn(conversationsApi, 'unblockConversation').mockResolvedValue({ success: true } as any);
    vi.spyOn(conversationsApi, 'clearChat').mockResolvedValue({ success: true } as any);
    vi.spyOn(conversationsApi, 'bulkDeleteMessages').mockResolvedValue({ success: true, deleted_count: 1 } as any);
  });

  afterEach(() => {
    cleanup();
  });

  function renderInbox(initialEntry = '/inbox?conversation=conv_1') {
    return render(
      <MemoryRouter initialEntries={[initialEntry]}>
        <QueryClientProvider client={queryClient}>
          <WhatsAppInbox />
        </QueryClientProvider>
      </MemoryRouter>
    );
  }

  it('1. Owner with matching membership: authorized', async () => {
    useWorkspaceStore.getState().setBusinesses([{ id: 'biz_owner_test', role: 'owner' }]);
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_owner_test', vertical: 'restaurant' });
    useWorkspaceStore.getState().setUser({ id: 'user_owner', role: 'owner' });

    renderInbox();

    // Owner sees "New Test Conv" and header actions
    await waitFor(() => {
      expect(screen.getByText('New Test Conv')).toBeTruthy();
      expect(screen.getByTitle('Select messages to delete')).toBeTruthy();
    });

    const multiSelectBtn = screen.getByTitle('Select messages to delete');
    expect(multiSelectBtn).toBeTruthy();

    // Open header conversation options menu
    const optionsBtn = screen.getByTitle('Conversation options');
    fireEvent.click(optionsBtn);

    // Destructive options are visible
    expect(screen.getByText('Clear Chat History')).toBeTruthy();
    expect(screen.getByText('Block Contact')).toBeTruthy();

    // Owner can click Clear Chat History and confirm
    fireEvent.click(screen.getByText('Clear Chat History'));
    expect(screen.getByText('Clear Chat History?')).toBeTruthy();
    const confirmClearBtn = screen.getByRole('button', { name: /clear history/i });
    fireEvent.click(confirmClearBtn);
    await waitFor(() => {
      expect(conversationsApi.clearChat).toHaveBeenCalledWith('conv_1');
    });

    // Owner can invoke "New Test Conv"
    const newTestBtn = screen.getByText('New Test Conv');
    fireEvent.click(newTestBtn);
    await waitFor(() => {
      expect(conversationsApi.createTestConversation).toHaveBeenCalled();
    });
  });

  it('2. Manager with matching membership: authorized', async () => {
    useWorkspaceStore.getState().setBusinesses([{ id: 'biz_mgr_test', role: 'manager' }]);
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_mgr_test', vertical: 'restaurant' });
    useWorkspaceStore.getState().setUser({ id: 'user_mgr', role: 'manager' });

    renderInbox();

    await waitFor(() => {
      expect(screen.getByText('New Test Conv')).toBeTruthy();
      expect(screen.getByTitle('Select messages to delete')).toBeTruthy();
    });

    // Open header options
    const optionsBtn = screen.getByTitle('Conversation options');
    fireEvent.click(optionsBtn);

    expect(screen.getByText('Clear Chat History')).toBeTruthy();
    expect(screen.getByText('Block Contact')).toBeTruthy();

    // Manager can block contact
    fireEvent.click(screen.getByText('Block Contact'));
    expect(screen.getByText(/Block Customer Alpha\?/i)).toBeTruthy();
    const confirmBlockBtn = screen.getByRole('button', { name: /block contact/i });
    fireEvent.click(confirmBlockBtn);
    await waitFor(() => {
      expect(conversationsApi.blockConversation).toHaveBeenCalledWith('conv_1');
    });
  });

  it('3. Operator with matching membership: restricted', async () => {
    useWorkspaceStore.getState().setBusinesses([{ id: 'biz_op_test', role: 'operator' }]);
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_op_test', vertical: 'restaurant' });
    useWorkspaceStore.getState().setUser({ id: 'user_op', role: 'operator' });

    renderInbox();

    await waitFor(() => {
      expect(screen.getAllByText('Customer Alpha').length).toBeGreaterThan(0);
    });

    // "New Test Conv" is hidden
    expect(screen.queryByText('New Test Conv')).toBeNull();

    // Multi-select toggle is hidden
    expect(screen.queryByTitle('Select messages to delete')).toBeNull();

    // Header options menu has no Clear Chat or Block Contact
    const optionsBtn = screen.getByTitle('Conversation options');
    fireEvent.click(optionsBtn);
    expect(screen.queryByText('Clear Chat History')).toBeNull();
    expect(screen.queryByText('Block Contact')).toBeNull();
    expect(screen.queryByText('Unblock Contact')).toBeNull();

    // Sidebar 3-dot options menu also has no Clear Chat or Block Contact
    const sidebarMoreBtns = screen.getAllByTitle('More options');
    fireEvent.click(sidebarMoreBtns[0]);
    expect(screen.queryByText('Clear Chat History')).toBeNull();
    expect(screen.queryByText('Block Contact')).toBeNull();

    // Switch to blocked conversation
    const blockedConvItem = screen.getAllByText('Customer Blocked')[0];
    fireEvent.click(blockedConvItem);

    // Operator sees blocked status notice, but NOT the Unblock button
    await waitFor(() => {
      expect(screen.getByText(/CONVERSATION BLOCKED:/i)).toBeTruthy();
    });
    expect(screen.queryByRole('button', { name: /unblock contact/i })).toBeNull();
  });

  it('4. Operator retains Send, Read/Unread, Pin and Archive functionality', async () => {
    useWorkspaceStore.getState().setBusinesses([{ id: 'biz_op_test', role: 'operator' }]);
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_op_test', vertical: 'restaurant' });
    useWorkspaceStore.getState().setUser({ id: 'user_op', role: 'operator' });

    renderInbox();

    await waitFor(() => {
      expect(screen.getAllByText('Customer Alpha').length).toBeGreaterThan(0);
    });

    // Search inside conversation is retained
    expect(screen.getByTitle('Search inside this conversation')).toBeTruthy();

    // Header options menu retains non-destructive actions
    await waitFor(() => {
      expect(screen.getByTitle('Conversation options')).toBeTruthy();
    });
    const optionsBtn = screen.getByTitle('Conversation options');
    fireEvent.click(optionsBtn);
    expect(screen.getByText('Pin to Top')).toBeTruthy();
    expect(screen.getByText('Mark as Unread')).toBeTruthy();
    expect(screen.getByText('Archive Conversation')).toBeTruthy();

    // Operator can pin conversation
    fireEvent.click(screen.getByText('Pin to Top'));
    await waitFor(() => {
      expect(conversationsApi.pinConversation).toHaveBeenCalledWith('conv_1');
    });

    // Operator can send message in human takeover mode
    const textInput = screen.getByPlaceholderText('Type your message...');
    fireEvent.change(textInput, { target: { value: 'Operator reply message' } });
    const sendBtn = screen.getByRole('button', { name: /send/i });
    fireEvent.click(sendBtn);

    await waitFor(() => {
      expect(conversationsApi.sendMessage).toHaveBeenCalledWith(
        'conv_1',
        'Operator reply message',
        'operator',
        null,
        expect.any(String)
      );
    });
  });

  it('5. Authenticated owner switching to workspace with missing membership: restricted', async () => {
    // Authenticated user with verified membership only in biz_owned
    useWorkspaceStore.getState().setBusinesses([{ id: 'biz_owned', role: 'owner' }]);
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_owned', vertical: 'restaurant' });
    useWorkspaceStore.getState().setUser({ id: 'user_auth_owner', role: 'owner' });

    renderInbox();

    await waitFor(() => {
      expect(screen.getByText('New Test Conv')).toBeTruthy();
      expect(screen.getByTitle('Select messages to delete')).toBeTruthy();
    });

    // Switch active workspace to one with missing membership
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_missing_membership' });

    await waitFor(() => {
      expect(screen.queryByText('New Test Conv')).toBeNull();
      expect(screen.queryByTitle('Select messages to delete')).toBeNull();
    });
  });

  it('6. Previously open destructive modal closes when membership becomes unresolved', async () => {
    useWorkspaceStore.getState().setBusinesses([{ id: 'biz_modal_test', role: 'owner' }]);
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_modal_test', vertical: 'restaurant' });
    useWorkspaceStore.getState().setUser({ id: 'user_modal_owner', role: 'owner' });

    renderInbox();

    await waitFor(() => {
      expect(screen.getByTitle('Conversation options')).toBeTruthy();
    });

    // Open Clear Chat modal
    const optionsBtn = screen.getByTitle('Conversation options');
    fireEvent.click(optionsBtn);
    fireEvent.click(screen.getByText('Clear Chat History'));
    expect(screen.getByText('Clear Chat History?')).toBeTruthy();

    // Workspace switches to an unresolved workspace without matching membership
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_unresolved' });

    await waitFor(() => {
      expect(screen.queryByText('Clear Chat History?')).toBeNull();
    });
  });

  it('7. Switching to workspace with confirmed manager membership restores appropriate actions', async () => {
    useWorkspaceStore.getState().setBusinesses([
      { id: 'biz_op_initial', role: 'operator' },
      { id: 'biz_mgr_target', role: 'manager' },
    ]);
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_op_initial', vertical: 'restaurant' });
    useWorkspaceStore.getState().setUser({ id: 'user_switching', role: 'operator' });

    renderInbox();

    await waitFor(() => {
      expect(screen.getAllByText('Customer Alpha').length).toBeGreaterThan(0);
    });

    // Initially restricted
    expect(screen.queryByText('New Test Conv')).toBeNull();
    expect(screen.queryByTitle('Select messages to delete')).toBeNull();

    // Switch to workspace with confirmed manager membership
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_mgr_target' });

    // Actions restored
    await waitFor(() => {
      expect(screen.getByText('New Test Conv')).toBeTruthy();
      expect(screen.getByTitle('Select messages to delete')).toBeTruthy();
    });
  });

  it('8. currentUser.role = owner without matching membership does not grant access', async () => {
    // currentUser.role is owner, but businesses has NO match for active workspace
    useWorkspaceStore.getState().setBusinesses([{ id: 'some_other_biz', role: 'owner' }]);
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_unmatched', vertical: 'restaurant' });
    useWorkspaceStore.getState().setUser({ id: 'user_unmatched', role: 'owner' });

    renderInbox();

    await waitFor(() => {
      expect(screen.getAllByText('Customer Alpha').length).toBeGreaterThan(0);
    });

    // Restricted UI elements MUST NOT appear
    expect(screen.queryByText('New Test Conv')).toBeNull();
    expect(screen.queryByTitle('Select messages to delete')).toBeNull();

    const optionsBtn = screen.getByTitle('Conversation options');
    fireEvent.click(optionsBtn);
    expect(screen.queryByText('Clear Chat History')).toBeNull();
    expect(screen.queryByText('Block Contact')).toBeNull();
  });

  it('9. Operator cannot invoke restricted mutations through stale selection/modal state', async () => {
    // Start as owner with verified membership
    useWorkspaceStore.getState().setBusinesses([{ id: 'biz_stale_test', role: 'owner' }]);
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_stale_test', vertical: 'restaurant' });
    useWorkspaceStore.getState().setUser({ id: 'user_owner', role: 'owner' });

    renderInbox();

    await waitFor(() => {
      expect(screen.getByTitle('Select messages to delete')).toBeTruthy();
    });

    // Owner activates selection mode
    const multiSelectBtn = screen.getByTitle('Select messages to delete');
    fireEvent.click(multiSelectBtn);
    expect(screen.getByText(/message\(s\) selected/i)).toBeTruthy();

    // Role is downgraded in businesses membership
    useWorkspaceStore.getState().setBusinesses([{ id: 'biz_stale_test', role: 'operator' }]);
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_stale_test' });

    // Stale selection mode must be immediately closed!
    await waitFor(() => {
      expect(screen.queryByText(/message\(s\) selected/i)).toBeNull();
    });
    expect(screen.queryByRole('button', { name: /delete selected/i })).toBeNull();

    // Restricted APIs were not called
    expect(conversationsApi.bulkDeleteMessages).not.toHaveBeenCalled();
    expect(conversationsApi.clearChat).not.toHaveBeenCalled();
  });

  it('10. Unknown/uninitialized role does not expose destructive actions', async () => {
    // Default store / uninitialized user (currentUser.id is empty, no businesses)
    useWorkspaceStore.getState().setBusinesses([]);
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_uninit', vertical: 'restaurant' });
    useWorkspaceStore.getState().setUser({ id: '', role: 'owner' }); // uninitialized despite default role

    renderInbox();

    await waitFor(() => {
      expect(screen.getAllByText('Customer Alpha').length).toBeGreaterThan(0);
    });

    // Destructive actions MUST NOT be exposed
    expect(screen.queryByText('New Test Conv')).toBeNull();
    expect(screen.queryByTitle('Select messages to delete')).toBeNull();

    const optionsBtn = screen.getByTitle('Conversation options');
    fireEvent.click(optionsBtn);
    expect(screen.queryByText('Clear Chat History')).toBeNull();
    expect(screen.queryByText('Block Contact')).toBeNull();
  });
});
