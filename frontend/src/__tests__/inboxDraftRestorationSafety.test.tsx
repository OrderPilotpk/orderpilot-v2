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
        null,
        expect.any(String)
      );
    });

    expect(input.value).toBe('');
  });

  it('8. Failed A message + newer A draft: newer draft remains visible in composer', async () => {
    let rejectSend!: (err: Error) => void;
    const sendPromise = new Promise((_, reject) => {
      rejectSend = reject;
    });

    vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromise as any);

    renderInbox('conv_a');

    const elementsA = await screen.findAllByText('Customer A');
    expect(elementsA.length).toBeGreaterThan(0);
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;

    // Send first message
    fireEvent.change(input, { target: { value: 'Older failed message for A' } });
    fireEvent.click(screen.getByRole('button', { name: /send/i }));
    expect(input.value).toBe('');

    // Operator immediately types newer draft while send is pending
    fireEvent.change(input, { target: { value: 'Newer un-sent draft for A' } });

    // Send fails
    rejectSend(new Error('Gateway error 504'));
    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Gateway error 504');
    });

    // Newer draft remains visible and was NOT overwritten by the failed message
    expect(input.value).toBe('Newer un-sent draft for A');

    // Operator switches to B and back to A
    const customerBElements = await screen.findAllByText('Customer B');
    fireEvent.click(customerBElements[0]);
    await waitFor(() => {
      expect(input.value).toBe('');
    });

    const returnAElements = await screen.findAllByText('Customer A');
    fireEvent.click(returnAElements[0]);

    // On return, newer draft is still preserved in composer
    await waitFor(() => {
      expect(input.value).toBe('Newer un-sent draft for A');
    });

    // And recovery affordance is present for older failed message
    expect(screen.getByRole('region', { name: /failed message recovery/i })).toBeTruthy();
    expect(screen.getByText(/"Older failed message for A"/i)).toBeTruthy();
  });

  it('9. Older failed A message remains recoverable via explicit affordance', async () => {
    let rejectSend!: (err: Error) => void;
    const sendPromise = new Promise((_, reject) => {
      rejectSend = reject;
    });

    vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromise as any);

    renderInbox('conv_a');

    const elementsA = await screen.findAllByText('Customer A');
    expect(elementsA.length).toBeGreaterThan(0);
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;

    // Send message that will fail
    fireEvent.change(input, { target: { value: 'Original important message for A' } });
    fireEvent.click(screen.getByRole('button', { name: /send/i }));

    // Type newer draft
    fireEvent.change(input, { target: { value: 'Newer work in progress' } });

    // Fail send
    rejectSend(new Error('500 Server error'));
    await waitFor(() => {
      expect(screen.getByRole('region', { name: /failed message recovery/i })).toBeTruthy();
    });

    expect(input.value).toBe('Newer work in progress');

    // Click "Restore Failed Message"
    const restoreButton = screen.getByRole('button', { name: /restore failed message/i });
    fireEvent.click(restoreButton);

    // Composer now has the recovered failed message
    expect(input.value).toBe('Original important message for A');

    // The newer draft was NOT destroyed; it was preserved and swapped into affordance
    expect(screen.getByText(/"Newer work in progress"/i)).toBeTruthy();
  });

  it('10. Failed A image does not replace a newer A attachment', async () => {
    let rejectSend!: (err: Error) => void;
    const sendPromise = new Promise((_, reject) => {
      rejectSend = reject;
    });

    vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromise as any);

    renderInbox('conv_test_sim');

    const testSimElements = await screen.findAllByText('Test Sim');
    expect(testSimElements.length).toBeGreaterThan(0);

    const fileInput = document.querySelector('input[type="file"]') as HTMLInputElement;
    expect(fileInput).toBeTruthy();

    const failedImage = new File(['fail content'], 'older_failed_slip.png', { type: 'image/png' });
    fireEvent.change(fileInput, { target: { files: [failedImage] } });

    expect(await screen.findByText('older_failed_slip.png')).toBeTruthy();

    // Click Simulate to send
    const simulateButton = document.querySelector('button[type="submit"]') as HTMLButtonElement;
    fireEvent.click(simulateButton);

    // While send is pending, attach newer image
    const newerImage = new File(['newer content'], 'newer_confirmed_slip.png', { type: 'image/png' });
    fireEvent.change(fileInput, { target: { files: [newerImage] } });
    expect(await screen.findByText('newer_confirmed_slip.png')).toBeTruthy();

    // Send fails
    rejectSend(new Error('Failed to upload image'));
    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Failed to upload image');
    });

    // CRITICAL: The newer attachment 'newer_confirmed_slip.png' is STILL visible in preview!
    expect(screen.getByText('newer_confirmed_slip.png')).toBeTruthy();

    // The older failed image did NOT overwrite the newer attachment
    const affordance = screen.getByRole('region', { name: /failed message recovery/i });
    expect(affordance).toBeTruthy();
    expect(screen.getByText(/"older_failed_slip.png"/i)).toBeTruthy();
  });

  it('11. Customer A\'s drafts and recovery affordance never appear in Customer B', async () => {
    let rejectSend!: (err: Error) => void;
    const sendPromise = new Promise((_, reject) => {
      rejectSend = reject;
    });

    vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromise as any);

    renderInbox('conv_a');

    const elementsA = await screen.findAllByText('Customer A');
    expect(elementsA.length).toBeGreaterThan(0);
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;

    // Send in Customer A and type newer draft
    fireEvent.change(input, { target: { value: 'Secret quote for Customer A' } });
    fireEvent.click(screen.getByRole('button', { name: /send/i }));
    fireEvent.change(input, { target: { value: 'Unsent notes on Customer A' } });

    // Fail send
    rejectSend(new Error('Timeout'));
    await waitFor(() => {
      expect(screen.getByRole('region', { name: /failed message recovery/i })).toBeTruthy();
    });

    // Switch to Customer B
    const customerBElements = await screen.findAllByText('Customer B');
    fireEvent.click(customerBElements[0]);

    // In Customer B:
    // 1. Composer is empty
    await waitFor(() => {
      expect(input.value).toBe('');
    });

    // 2. No recovery affordance for Customer A appears in Customer B!
    expect(screen.queryByRole('region', { name: /failed message recovery/i })).toBeNull();
    expect(screen.queryByText(/Secret quote for Customer A/i)).toBeNull();
    expect(screen.queryByText(/Unsent notes on Customer A/i)).toBeNull();
  });

  it('12. Standard failed-send recovery still works when no newer draft exists', async () => {
    let rejectSend!: (err: Error) => void;
    const sendPromise = new Promise((_, reject) => {
      rejectSend = reject;
    });

    vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromise as any);

    renderInbox('conv_a');

    const elementsA = await screen.findAllByText('Customer A');
    expect(elementsA.length).toBeGreaterThan(0);
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;

    // Send single message
    fireEvent.change(input, { target: { value: 'Single failed message' } });
    fireEvent.click(screen.getByRole('button', { name: /send/i }));
    expect(input.value).toBe('');

    // Switch to B
    const customerBElements = await screen.findAllByText('Customer B');
    fireEvent.click(customerBElements[0]);

    // Send fails while in B
    rejectSend(new Error('Send error'));
    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Send error');
    });

    // Switch back to A (with no newer draft)
    const returnAElements = await screen.findAllByText('Customer A');
    fireEvent.click(returnAElements[0]);

    // Standard recovery behavior: restores directly into composer!
    await waitFor(() => {
      expect(input.value).toBe('Single failed message');
    });

    // Affordance banner is NOT displayed because it was directly restored
    expect(screen.queryByRole('region', { name: /failed message recovery/i })).toBeNull();
  });

  it('13. Switching back and forth does not destroy drafts', async () => {
    let rejectSend!: (err: Error) => void;
    const sendPromise = new Promise((_, reject) => {
      rejectSend = reject;
    });

    vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromise as any);

    renderInbox('conv_a');

    const elementsA = await screen.findAllByText('Customer A');
    expect(elementsA.length).toBeGreaterThan(0);
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;

    // Send message 1 in A
    fireEvent.change(input, { target: { value: 'M1 failed for A' } });
    fireEvent.click(screen.getByRole('button', { name: /send/i }));

    // Type newer draft M2 in A
    fireEvent.change(input, { target: { value: 'M2 newer draft for A' } });

    // Fail M1
    rejectSend(new Error('Failed delivery'));
    await waitFor(() => {
      expect(screen.getByRole('region', { name: /failed message recovery/i })).toBeTruthy();
    });

    // Switch to Customer B
    const customerBElements = await screen.findAllByText('Customer B');
    fireEvent.click(customerBElements[0]);
    await waitFor(() => {
      expect(input.value).toBe('');
    });

    // Type a draft in Customer B
    fireEvent.change(input, { target: { value: 'Draft belonging to B' } });

    // Switch back to Customer A
    const returnAElements = await screen.findAllByText('Customer A');
    fireEvent.click(returnAElements[0]);

    // Customer A has M2 in composer and M1 in affordance
    await waitFor(() => {
      expect(input.value).toBe('M2 newer draft for A');
    });
    expect(screen.getByRole('region', { name: /failed message recovery/i })).toBeTruthy();
    expect(screen.getByText(/"M1 failed for A"/i)).toBeTruthy();

    // Switch back to Customer B
    const returnBElements = await screen.findAllByText('Customer B');
    fireEvent.click(returnBElements[0]);

    // Customer B still has its own draft intact
    await waitFor(() => {
      expect(input.value).toBe('Draft belonging to B');
    });
    expect(screen.queryByRole('region', { name: /failed message recovery/i })).toBeNull();

    // Switch back to Customer A again
    fireEvent.click(returnAElements[0]);

    // Customer A still has M2 and M1 intact
    await waitFor(() => {
      expect(input.value).toBe('M2 newer draft for A');
    });
    expect(screen.getByRole('region', { name: /failed message recovery/i })).toBeTruthy();
  });

  it('14. Dismissing failed message affordance clears the failed draft cleanly', async () => {
    let rejectSend!: (err: Error) => void;
    const sendPromise = new Promise((_, reject) => {
      rejectSend = reject;
    });

    vi.spyOn(conversationsApi, 'sendMessage').mockImplementation(() => sendPromise as any);

    renderInbox('conv_a');

    const elementsA = await screen.findAllByText('Customer A');
    expect(elementsA.length).toBeGreaterThan(0);
    const input = (await screen.findByPlaceholderText('Type your message...')) as HTMLInputElement;

    fireEvent.change(input, { target: { value: 'Old message to dismiss' } });
    fireEvent.click(screen.getByRole('button', { name: /send/i }));
    fireEvent.change(input, { target: { value: 'Current draft' } });

    rejectSend(new Error('Gateway error'));
    await waitFor(() => {
      expect(screen.getByRole('region', { name: /failed message recovery/i })).toBeTruthy();
    });

    const dismissButton = screen.getByRole('button', { name: /dismiss failed message/i });
    fireEvent.click(dismissButton);

    expect(screen.queryByRole('region', { name: /failed message recovery/i })).toBeNull();
    expect(input.value).toBe('Current draft');
  });
});
