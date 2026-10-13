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

describe('INB-04: Prevent Wrong-Customer Message Draft Restoration', () => {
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
    {
      id: 'conv_test_sim',
      customerId: 'cust_test',
      customerName: 'Test Sim',
      customerPhone: '+923003333333',
      handlingMode: 'bot',
      isTakeoverActive: false,
      isTest: true,
      isBlocked: false,
      unreadCount: 0,
      messages: [],
      lastMessage: 'Simulated customer',
    },
  ];

  beforeEach(() => {
    vi.clearAllMocks();
    useWorkspaceStore.getState().setWorkspace({ id: 'biz_inb04_test', vertical: 'restaurant' });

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
      meta: { current_page: 1, per_page: 20, total: 3, last_page: 1 },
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

  it('1. Customer A send fails while A remains active: draft safely restored', async () => {
    let rejectSend!: (err: Error) => void;
    const sendPromise = new Promise((_, reject) => {
      rejectSend = reject;
    });

    vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromise as any);

    renderInbox('conv_a');

    // Verify Customer A is active
    const elementsA = await screen.findAllByText('Customer A');
    expect(elementsA.length).toBeGreaterThan(0);
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;

    // Type message for Customer A
    fireEvent.change(input, { target: { value: 'Important quote Rs 1500 for A' } });
    expect(input.value).toBe('Important quote Rs 1500 for A');

    // Submit send
    const sendButton = screen.getByRole('button', { name: /send/i });
    fireEvent.click(sendButton);

    // Composer clears while request is pending
    expect(input.value).toBe('');

    // Send fails while still on Customer A
    rejectSend(new Error('500 WhatsApp Gateway Timeout'));

    await waitFor(() => {
      expect(input.value).toBe('Important quote Rs 1500 for A');
    });

    expect(toast.error).toHaveBeenCalledWith('500 WhatsApp Gateway Timeout');
  });

  it('2. Customer A send fails after switching to B: B\'s composer remains unchanged', async () => {
    let rejectSend!: (err: Error) => void;
    const sendPromise = new Promise((_, reject) => {
      rejectSend = reject;
    });

    vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromise as any);

    renderInbox('conv_a');

    // Verify Customer A is active
    const elementsA = await screen.findAllByText('Customer A');
    expect(elementsA.length).toBeGreaterThan(0);
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;

    // Type message in Customer A
    fireEvent.change(input, { target: { value: 'Confidential deal for Customer A' } });

    // Submit send
    const sendButton = screen.getByRole('button', { name: /send/i });
    fireEvent.click(sendButton);
    expect(input.value).toBe('');

    // Operator switches to Customer B
    const customerBElements = await screen.findAllByText('Customer B');
    fireEvent.click(customerBElements[0]);

    // B is now active and B's composer is empty
    await waitFor(() => {
      expect(input.value).toBe('');
    });

    // Now Customer A's send fails
    rejectSend(new Error('Network error on Customer A'));

    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Network error on Customer A');
    });

    // CRITICAL: Customer B's composer must STILL be empty! No leak of Customer A's text!
    expect(input.value).toBe('');
  });

  it('3. Customer A image send fails after switching to B: no attachment leaks into B', async () => {
    let rejectSend!: (err: Error) => void;
    const sendPromise = new Promise((_, reject) => {
      rejectSend = reject;
    });

    vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromise as any);

    renderInbox('conv_test_sim');

    // Test conversation has file upload support
    const testSimElements = await screen.findAllByText('Test Sim');
    expect(testSimElements.length).toBeGreaterThan(0);

    const fileInput = document.querySelector('input[type="file"]') as HTMLInputElement;
    expect(fileInput).toBeTruthy();

    const fakeImage = new File(['fake content'], 'invoice_receipt.png', { type: 'image/png' });
    fireEvent.change(fileInput, { target: { files: [fakeImage] } });

    // Preview appears in test conversation
    expect(await screen.findByText('invoice_receipt.png')).toBeTruthy();

    // Click Simulate button to send
    const simulateButton = document.querySelector('button[type="submit"]') as HTMLButtonElement;
    expect(simulateButton).toBeTruthy();
    fireEvent.click(simulateButton);

    // Operator switches to Customer B
    const customerBElements = await screen.findAllByText('Customer B');
    fireEvent.click(customerBElements[0]);

    // Send fails
    rejectSend(new Error('Image upload failed on Customer A'));

    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Image upload failed on Customer A');
    });

    // CRITICAL: Customer B has NO image attachment or preview displayed!
    expect(screen.queryByText('invoice_receipt.png')).toBeNull();
  });

  it('4. Customer B already has text: failure of A never overwrites B\'s text', async () => {
    let rejectSend!: (err: Error) => void;
    const sendPromise = new Promise((_, reject) => {
      rejectSend = reject;
    });

    vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromise as any);

    renderInbox('conv_a');

    const elementsA = await screen.findAllByText('Customer A');
    expect(elementsA.length).toBeGreaterThan(0);
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;

    // Type and send in Customer A
    fireEvent.change(input, { target: { value: 'Old message for A' } });
    fireEvent.click(screen.getByRole('button', { name: /send/i }));
    expect(input.value).toBe('');

    // Switch to Customer B
    const customerBElements = await screen.findAllByText('Customer B');
    fireEvent.click(customerBElements[0]);

    // In Customer B, operator types text
    await waitFor(() => {
      expect(input.value).toBe('');
    });
    fireEvent.change(input, { target: { value: 'Fresh draft for Customer B' } });
    expect(input.value).toBe('Fresh draft for Customer B');

    // Customer A's send fails
    rejectSend(new Error('Send failed for A'));

    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Send failed for A');
    });

    // CRITICAL: B's draft is NOT overwritten by A's failed message!
    expect(input.value).toBe('Fresh draft for Customer B');
  });

  it('5. Customer A send succeeds after switching to B: B\'s draft and scroll remain unaffected', async () => {
    let resolveSend!: (res: any) => void;
    const sendPromise = new Promise((resolve) => {
      resolveSend = resolve;
    });

    vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromise as any);

    renderInbox('conv_a');

    const elementsA = await screen.findAllByText('Customer A');
    expect(elementsA.length).toBeGreaterThan(0);
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;

    // Type and send in Customer A
    fireEvent.change(input, { target: { value: 'Successful message for A' } });
    fireEvent.click(screen.getByRole('button', { name: /send/i }));

    // Switch to Customer B
    const customerBElements = await screen.findAllByText('Customer B');
    fireEvent.click(customerBElements[0]);
    await waitFor(() => {
      expect(input.value).toBe('');
    });

    // Operator writes draft in B
    fireEvent.change(input, { target: { value: 'Active draft in Customer B' } });

    // Customer A's send resolves successfully
    resolveSend({ id: 'msg_success_a', content: 'Successful message for A', sender: 'operator' });

    await waitFor(() => {
      expect(input.value).toBe('Active draft in Customer B');
    });

    // B's draft remains intact
    expect(input.value).toBe('Active draft in Customer B');
  });

  it('6. Operator returns to A after a failed send: original failed draft can be recovered', async () => {
    let rejectSend!: (err: Error) => void;
    const sendPromise = new Promise((_, reject) => {
      rejectSend = reject;
    });

    vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromise as any);

    renderInbox('conv_a');

    const elementsA = await screen.findAllByText('Customer A');
    expect(elementsA.length).toBeGreaterThan(0);
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;

    // Type and send in Customer A
    fireEvent.change(input, { target: { value: 'Retryable order update for Customer A' } });
    fireEvent.click(screen.getByRole('button', { name: /send/i }));
    expect(input.value).toBe('');

    // Switch to Customer B
    const customerBElements = await screen.findAllByText('Customer B');
    fireEvent.click(customerBElements[0]);
    await waitFor(() => {
      expect(input.value).toBe('');
    });

    // Customer A's send fails in the background
    rejectSend(new Error('Gateway 503 error'));
    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Gateway 503 error');
    });

    // Switch back to Customer A
    const returnToAElements = await screen.findAllByText('Customer A');
    fireEvent.click(returnToAElements[0]);

    // Original failed draft for Customer A is safely recovered in Customer A's composer
    await waitFor(() => {
      expect(input.value).toBe('Retryable order update for Customer A');
    });
  });

  it('7. Existing send-error handling and test-conversation simulation still work', async () => {
    const mockSend = vi.spyOn(conversationsApi, 'sendMessage').mockResolvedValueOnce({
      id: 'sim_1',
      content: 'Simulated customer inquiry',
      sender: 'customer',
    } as any);

    renderInbox('conv_test_sim');

    const testSimElements = await screen.findAllByText('Test Sim');
    expect(testSimElements.length).toBeGreaterThan(0);
    const input = (await screen.findByPlaceholderText(/Simulate customer message/i)) as HTMLInputElement;

    fireEvent.change(input, { target: { value: 'Mujhe 2 burgers chahiye' } });

    const simButton = document.querySelector('button[type="submit"]') as HTMLButtonElement;
    expect(simButton).toBeTruthy();

    fireEvent.click(simButton);

    await waitFor(() => {
      expect(mockSend).toHaveBeenCalledWith(
        'conv_test_sim',
        'Mujhe 2 burgers chahiye',
        'customer',
        null
      );
    });

    expect(input.value).toBe('');
  });
});
