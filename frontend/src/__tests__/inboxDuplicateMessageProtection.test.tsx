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

describe('INB-07: Duplicate Message Send Protection', () => {
  let queryClient: QueryClient;
  const originalCreateObjectURL = URL.createObjectURL;
  const originalRevokeObjectURL = URL.revokeObjectURL;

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
      unreadCount: 0,
      messages: [],
      lastMessage: 'Hello from B',
    },
  ];

  beforeEach(() => {
    vi.clearAllMocks();
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_inb07_test', vertical: 'restaurant' });

    queryClient = new QueryClient({
      defaultOptions: {
        queries: { retry: false },
        mutations: { retry: false },
      },
    });

    window.HTMLElement.prototype.scrollIntoView = vi.fn();
    URL.createObjectURL = vi.fn((file: any) => `blob:mock-preview-${file?.name || 'file'}`);
    URL.revokeObjectURL = vi.fn();

    vi.spyOn(conversationsApi, 'getPaginatedConversations').mockResolvedValue({
      data: mockConversations as any,
      meta: { current_page: 1, per_page: 20, total: 2, last_page: 1 },
    });
    vi.spyOn(conversationsApi, 'getConversations').mockResolvedValue(mockConversations as any);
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
    URL.createObjectURL = originalCreateObjectURL;
    URL.revokeObjectURL = originalRevokeObjectURL;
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

  it('1. Rapid double-click sends exactly one request', async () => {
    let resolveSend!: (val: any) => void;
    const sendPromise = new Promise((resolve) => {
      resolveSend = resolve;
    });

    const sendSpy = vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromise as any);

    renderInbox('conv_a');

    const elementsA = await screen.findAllByText('Customer A');
    expect(elementsA.length).toBeGreaterThan(0);
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;

    fireEvent.change(input, { target: { value: 'Double click message' } });
    const sendButton = screen.getByRole('button', { name: /send/i });

    // Rapid double click
    fireEvent.click(sendButton);
    fireEvent.click(sendButton);

    await waitFor(() => {
      expect(sendSpy).toHaveBeenCalledTimes(1);
    });

    // Resolve pending send
    resolveSend({ id: 'msg_1', content: 'Double click message' });
    await waitFor(() => {
      expect(sendSpy).toHaveBeenCalledTimes(1);
    });
  });

  it('2. Repeated Enter during pending submission sends one request', async () => {
    let resolveSend!: (val: any) => void;
    const sendPromise = new Promise((resolve) => {
      resolveSend = resolve;
    });

    const sendSpy = vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromise as any);

    renderInbox('conv_a');

    await screen.findAllByText('Customer A');
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;
    const form = input.closest('form')!;
    expect(form).toBeTruthy();

    fireEvent.change(input, { target: { value: 'Enter submission message' } });

    // Submit via form submit (Enter behavior)
    fireEvent.submit(form);
    // Repeated submission while pending
    fireEvent.submit(form);

    await waitFor(() => {
      expect(sendSpy).toHaveBeenCalledTimes(1);
    });

    resolveSend({ id: 'msg_2', content: 'Enter submission message' });
    await waitFor(() => {
      expect(sendSpy).toHaveBeenCalledTimes(1);
    });
  });

  it('3. Send button is disabled during pending send and re-enabled afterwards', async () => {
    let resolveSend!: (val: any) => void;
    const sendPromise = new Promise((resolve) => {
      resolveSend = resolve;
    });

    vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromise as any);

    renderInbox('conv_a');

    await screen.findAllByText('Customer A');
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;
    const sendButton = screen.getByRole('button', { name: /send/i }) as HTMLButtonElement;

    fireEvent.change(input, { target: { value: 'Testing disabled state' } });
    expect(sendButton.disabled).toBe(false);

    // Trigger send
    fireEvent.click(sendButton);

    // Button should be disabled during pending send
    await waitFor(() => {
      expect(sendButton.disabled).toBe(true);
    });

    // Resolve send
    resolveSend({ id: 'msg_3', content: 'Testing disabled state' });

    // After resolution and re-typing, button becomes enabled again
    await waitFor(() => {
      expect(input.value).toBe('');
    });
    fireEvent.change(input, { target: { value: 'Next message' } });
    expect(sendButton.disabled).toBe(false);
  });

  it('4. Customer A pending request does not corrupt Customer B composer', async () => {
    let resolveSendA!: (val: any) => void;
    const sendPromiseA = new Promise((resolve) => {
      resolveSendA = resolve;
    });

    vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromiseA as any);

    renderInbox('conv_a');

    await screen.findAllByText('Customer A');
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;

    // Type and send in Customer A
    fireEvent.change(input, { target: { value: 'Customer A confidential note' } });
    const sendButton = screen.getByRole('button', { name: /send/i });
    fireEvent.click(sendButton);

    // Switch to Customer B while A is pending
    const custBElements = await screen.findAllByText('Customer B');
    fireEvent.click(custBElements[0]);

    // Customer B's composer should be empty and unaffected
    await waitFor(() => {
      expect(input.value).toBe('');
    });

    // Type in Customer B
    fireEvent.change(input, { target: { value: 'Message strictly for Customer B' } });
    expect(input.value).toBe('Message strictly for Customer B');

    // Customer A resolves
    resolveSendA({ id: 'msg_a', content: 'Customer A confidential note' });

    // Customer B input remains intact
    expect(input.value).toBe('Message strictly for Customer B');
  });

  it('5. Failure and explicit retry retain the same logical operation ID', async () => {
    let rejectSend!: (err: Error) => void;
    let resolveRetry!: (val: any) => void;

    let callCount = 0;
    const sendSpy = vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => {
      callCount++;
      if (callCount === 1) {
        return new Promise((_, reject) => {
          rejectSend = reject;
        }) as any;
      }
      return new Promise((resolve) => {
        resolveRetry = resolve;
      }) as any;
    });

    renderInbox('conv_a');

    await screen.findAllByText('Customer A');
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;

    fireEvent.change(input, { target: { value: 'Message to be retried' } });
    const sendButton = screen.getByRole('button', { name: /send/i });

    // Send 1st attempt
    fireEvent.click(sendButton);

    await waitFor(() => {
      expect(sendSpy).toHaveBeenCalledTimes(1);
    });
    const firstCallArgs = sendSpy.mock.calls[0];
    const originalClientMsgId = firstCallArgs[4];
    expect(originalClientMsgId).toBeTruthy();

    // First attempt fails with network error
    rejectSend(new Error('Gateway timeout'));

    // Input text should be restored
    await waitFor(() => {
      expect(input.value).toBe('Message to be retried');
    });

    // Operator retries sending
    fireEvent.click(sendButton);

    await waitFor(() => {
      expect(sendSpy).toHaveBeenCalledTimes(2);
    });
    const secondCallArgs = sendSpy.mock.calls[1];
    const retriedClientMsgId = secondCallArgs[4];

    // Must reuse exact same logical operation ID!
    expect(retriedClientMsgId).toBe(originalClientMsgId);

    resolveRetry({ id: 'msg_retried', content: 'Message to be retried' });
  });

  it('6. A new intentional message uses a new ID', async () => {
    let resolveCall1!: (val: any) => void;
    let resolveCall2!: (val: any) => void;

    let callCount = 0;
    const sendSpy = vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => {
      callCount++;
      if (callCount === 1) {
        return new Promise((resolve) => {
          resolveCall1 = resolve;
        }) as any;
      }
      return new Promise((resolve) => {
        resolveCall2 = resolve;
      }) as any;
    });

    renderInbox('conv_a');

    await screen.findAllByText('Customer A');
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;
    const sendButton = screen.getByRole('button', { name: /send/i });

    // Send 1st message
    fireEvent.change(input, { target: { value: 'Hello message 1' } });
    fireEvent.click(sendButton);

    await waitFor(() => {
      expect(sendSpy).toHaveBeenCalledTimes(1);
    });
    const firstId = sendSpy.mock.calls[0][4];
    expect(firstId).toBeTruthy();

    // Resolve 1st message
    resolveCall1({ id: 'msg_1', content: 'Hello message 1' });
    await waitFor(() => {
      expect(input.value).toBe('');
    });

    // Send 2nd message (even with identical content!)
    fireEvent.change(input, { target: { value: 'Hello message 1' } });
    fireEvent.click(sendButton);

    await waitFor(() => {
      expect(sendSpy).toHaveBeenCalledTimes(2);
    });
    const secondId = sendSpy.mock.calls[1][4];
    expect(secondId).toBeTruthy();

    // Must be distinct operation IDs!
    expect(secondId).not.toBe(firstId);

    resolveCall2({ id: 'msg_2', content: 'Hello message 1' });
  });

  it('7. Existing INB-04 failed-draft recovery remains correct', async () => {
    let rejectSend!: (err: Error) => void;
    const sendPromise = new Promise((_, reject) => {
      rejectSend = reject;
    });

    vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromise as any);

    renderInbox('conv_a');

    await screen.findAllByText('Customer A');
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;

    // Type message in Customer A
    fireEvent.change(input, { target: { value: 'Draft for Customer A recovery' } });
    const sendButton = screen.getByRole('button', { name: /send/i });
    fireEvent.click(sendButton);

    // Switch to Customer B before failure occurs
    const custBElements = await screen.findAllByText('Customer B');
    fireEvent.click(custBElements[0]);

    // Send fails while Customer B is active
    rejectSend(new Error('Network error on A'));

    // Customer B's composer remains completely empty
    await waitFor(() => {
      expect(input.value).toBe('');
    });

    // Switch back to Customer A
    const custAElements = await screen.findAllByText('Customer A');
    fireEvent.click(custAElements[0]);

    // Customer A has recovered the failed message
    await waitFor(() => {
      expect(input.value).toBe('Draft for Customer A recovery');
    });
  });
});
