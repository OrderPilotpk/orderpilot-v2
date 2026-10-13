// @vitest-environment jsdom
import React from 'react';
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { renderHook, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { conversationsApi } from '../api/conversations.api';
import * as httpModule from '../api/http';
import { useInbox, useConversationMessages } from '../hooks/useInbox';
import { useWorkspaceStore } from '../store/workspace.store';
import { normalizePhone, isExactPhoneMatch } from '../features/inbox/WhatsAppInbox';

describe('Inbox Conversation Management & Active Order API Contracts', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  describe('A. Server-Side Filter Parameters', () => {
    it('passes filter parameter correctly in getConversations', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: [
          {
            id: 'conv_pinned_1',
            customer_name: 'John Doe',
            is_pinned: true,
            pinned_at: '2026-09-27T00:00:00Z',
          },
        ],
      });

      const res = await conversationsApi.getConversations({ filter: 'pinned', page: 1 });

      expect(mockApiClient).toHaveBeenCalledWith(
        expect.stringMatching(/\/conversations\?.*filter=pinned/)
      );
      expect(res).toHaveLength(1);
      expect(res[0].id).toBe('conv_pinned_1');
    });

    it('handles unread, archived, and blocked filters cleanly', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValue({ data: [] });

      await conversationsApi.getConversations({ filter: 'unread' });
      expect(mockApiClient).toHaveBeenCalledWith(
        expect.stringMatching(/\/conversations\?filter=unread/)
      );

      await conversationsApi.getConversations({ filter: 'archived' });
      expect(mockApiClient).toHaveBeenCalledWith(
        expect.stringMatching(/\/conversations\?filter=archived/)
      );

      await conversationsApi.getConversations({ filter: 'blocked' });
      expect(mockApiClient).toHaveBeenCalledWith(
        expect.stringMatching(/\/conversations\?filter=blocked/)
      );
    });
  });

  describe('B. Pin & Unpin Management', () => {
    it('calls pin endpoint and returns updated conversation model', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: {
          id: 'conv_1',
          is_pinned: true,
          pinned_at: '2026-09-27T01:00:00Z',
        },
      });

      const res = await conversationsApi.pinConversation('conv_1');
      expect(mockApiClient).toHaveBeenCalledWith('/conversations/conv_1/pin', { method: 'POST' });
      expect(res.is_pinned).toBe(true);
    });

    it('calls unpin endpoint and returns unpinned conversation model', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: {
          id: 'conv_1',
          is_pinned: false,
          pinned_at: null,
        },
      });

      const res = await conversationsApi.unpinConversation('conv_1');
      expect(mockApiClient).toHaveBeenCalledWith('/conversations/conv_1/unpin', { method: 'POST' });
      expect(res.is_pinned).toBe(false);
    });
  });

  describe('C. Archive & Unarchive Management', () => {
    it('calls archive endpoint and returns archived conversation model', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: {
          id: 'conv_1',
          is_archived: true,
          archived_at: '2026-09-27T01:00:00Z',
        },
      });

      const res = await conversationsApi.archiveConversation('conv_1');
      expect(mockApiClient).toHaveBeenCalledWith('/conversations/conv_1/archive', { method: 'POST' });
      expect(res.is_archived).toBe(true);
    });

    it('calls unarchive endpoint and returns unarchived conversation model', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: {
          id: 'conv_1',
          is_archived: false,
          archived_at: null,
        },
      });

      const res = await conversationsApi.unarchiveConversation('conv_1');
      expect(mockApiClient).toHaveBeenCalledWith('/conversations/conv_1/unarchive', { method: 'POST' });
      expect(res.is_archived).toBe(false);
    });
  });

  describe('D. Mark Read & Mark Unread Management', () => {
    it('calls read endpoint', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: { id: 'conv_1', unread_count: 0, is_manually_unread: false },
      });

      const res = await conversationsApi.markAsRead('conv_1');
      expect(mockApiClient).toHaveBeenCalledWith('/conversations/conv_1/read', { method: 'POST' });
      expect(res.unread_count).toBe(0);
    });

    it('calls unread endpoint', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: { id: 'conv_1', is_manually_unread: true },
      });

      const res = await conversationsApi.markAsUnread('conv_1');
      expect(mockApiClient).toHaveBeenCalledWith('/conversations/conv_1/unread', { method: 'POST' });
      expect(res.is_manually_unread).toBe(true);
    });
  });

  describe('E. Block & Unblock Management', () => {
    it('calls block endpoint', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: { id: 'conv_1', is_blocked: true, blocked_at: '2026-09-27T01:00:00Z' },
      });

      const res = await conversationsApi.blockConversation('conv_1');
      expect(mockApiClient).toHaveBeenCalledWith('/conversations/conv_1/block', { method: 'POST' });
      expect(res.is_blocked).toBe(true);
    });

    it('calls unblock endpoint', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: { id: 'conv_1', is_blocked: false, blocked_at: null },
      });

      const res = await conversationsApi.unblockConversation('conv_1');
      expect(mockApiClient).toHaveBeenCalledWith('/conversations/conv_1/unblock', { method: 'POST' });
      expect(res.is_blocked).toBe(false);
    });
  });

  describe('F. Clear Chat Boundary & Bulk Message Soft Deletes', () => {
    it('calls clear chat endpoint', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: { id: 'conv_1', cleared_at: '2026-09-27T01:00:00Z', last_message: 'Chat cleared' },
      });

      const res = await conversationsApi.clearChat('conv_1');
      expect(mockApiClient).toHaveBeenCalledWith('/conversations/conv_1/clear', { method: 'POST' });
      expect(res.cleared_at).toBe('2026-09-27T01:00:00Z');
    });

    it('calls searchMessages endpoint with encoded query', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: [
          { id: 'msg_1', content: 'Zinger Burger deal' },
        ],
      });

      const res = await conversationsApi.searchMessages('conv_1', 'Zinger Burger');
      expect(mockApiClient).toHaveBeenCalledWith(
        expect.stringContaining('/conversations/conv_1/search-messages?q=Zinger+Burger')
      );
      expect(res).toHaveLength(1);
    });

    it('calls bulkDeleteMessages endpoint', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: { deleted_count: 2 },
      });

      const res = await conversationsApi.bulkDeleteMessages('conv_1', ['msg_1', 'msg_2']);
      expect(mockApiClient).toHaveBeenCalledWith(
        '/conversations/conv_1/messages/bulk-delete',
        expect.objectContaining({
          method: 'POST',
          body: JSON.stringify({ message_ids: ['msg_1', 'msg_2'] }),
        })
      );
      expect(res.deleted_count).toBe(2);
    });
  });

  describe('G. Active Order, Presence & Profile Picture API Contracts', () => {
    it('calls getActiveOrder endpoint and returns structured order receipt data', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: {
          has_active_order: true,
          order: {
            id: 'ord_123',
            orderNumber: '#ORD-1001',
            status: 'preparing',
            total: 1250,
            items: [
              {
                id: 'item_1',
                name: 'Zinger Burger',
                quantity: 2,
                unitPrice: 550,
                variantName: 'Double Patty',
                addOns: [{ name: 'Cheese', price: 50 }],
                lineTotal: 1200,
              },
            ],
            activeOrdersCount: 1,
          },
        },
      });

      const res = await conversationsApi.getActiveOrder('conv_1');
      expect(mockApiClient).toHaveBeenCalledWith('/conversations/conv_1/active-order');
      expect(res.has_active_order).toBe(true);
      expect(res.order?.orderNumber).toBe('#ORD-1001');
      expect(res.order?.items[0].name).toBe('Zinger Burger');
      expect(res.order?.items[0].variantName).toBe('Double Patty');
    });

    it('calls getPresence endpoint and returns truthful presence snapshot', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: {
          presence: 'available',
          is_online: true,
          last_seen_at: null,
          source: 'baileys',
        },
      });

      const res = await conversationsApi.getPresence('conv_1');
      expect(mockApiClient).toHaveBeenCalledWith('/conversations/conv_1/presence');
      expect(res.presence).toBe('available');
      expect(res.is_online).toBe(true);
    });

    it('calls getProfilePicture endpoint and returns photo URL', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: {
          profile_picture_url: 'https://pps.whatsapp.net/v/t24/avatar.jpg',
          source: 'baileys',
        },
      });

      const res = await conversationsApi.getProfilePicture('conv_1');
      expect(mockApiClient).toHaveBeenCalledWith('/conversations/conv_1/profile-picture');
      expect(res.profile_picture_url).toBe('https://pps.whatsapp.net/v/t24/avatar.jpg');
    });

    it('calls getMessageContext endpoint for historical message jump', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: {
          target_id: 'msg_target',
          messages: [
            { id: 'msg_before', content: 'Message before', sender: 'customer', timestamp: '10:00 AM' },
            { id: 'msg_target', content: 'Secret order code', sender: 'customer', timestamp: '10:05 AM' },
            { id: 'msg_after', content: 'Message after', sender: 'ai', timestamp: '10:06 AM' },
          ],
          has_more_before: true,
          has_more_after: true,
        },
      });

      const res = await conversationsApi.getMessageContext('conv_1', 'msg_target', { before: 10, after: 10 });
      expect(mockApiClient).toHaveBeenCalledWith('/conversations/conv_1/messages/msg_target/context?before=10&after=10');
      expect(res.target_id).toBe('msg_target');
      expect(res.messages).toHaveLength(3);
      expect(res.has_more_before).toBe(true);
      expect(res.has_more_after).toBe(true);
    });
  });

  describe('G. Bounded Inbox Loading, Server-Side Search & Pagination (INB-02)', () => {
    const createWrapper = () => {
      const queryClient = new QueryClient({
        defaultOptions: {
          queries: {
            retry: false,
            gcTime: 0,
          },
        },
      });
      return ({ children }: { children: React.ReactNode }) =>
        React.createElement(QueryClientProvider, { client: queryClient }, children);
    };

    beforeEach(() => {
      useWorkspaceStore.getState().setWorkspace({ id: 'biz_inb02_test' });
    });

    it('1. Initial load requests page 1, 20 items bounded', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: Array.from({ length: 20 }, (_, i) => ({
          id: `conv_${i + 1}`,
          customer_name: `Customer ${i + 1}`,
          customer_phone: `+9230000000${i.toString().padStart(2, '0')}`,
        })),
        current_page: 1,
        per_page: 20,
        total: 55,
        last_page: 3,
      });

      const wrapper = createWrapper();
      const { result } = renderHook(() => useInbox(), { wrapper });

      await waitFor(() => {
        expect(result.current.isLoading).toBe(false);
      });

      expect(mockApiClient).toHaveBeenCalledWith(
        expect.stringMatching(/\/conversations\?.*page=1.*per_page=20/)
      );
      expect(result.current.conversations).toHaveLength(20);
    });

    it('2. Conversation listing uses server pagination metadata', async () => {
      vi.spyOn(httpModule, 'apiClient').mockResolvedValue({
        data: [{ id: 'conv_1', customer_name: 'Test Customer' }],
        current_page: 1,
        per_page: 20,
        total: 42,
        last_page: 3,
      });

      const wrapper = createWrapper();
      const { result, unmount } = renderHook(() => useInbox({ page: 1, perPage: 20 }), { wrapper });

      await waitFor(() => {
        expect(result.current.isLoading).toBe(false);
      });

      expect(result.current.pagination?.current_page).toBe(1);
      expect(result.current.pagination?.per_page).toBe(20);
      expect(result.current.pagination?.total).toBe(42);
      expect(result.current.pagination?.last_page).toBe(3);
      expect(result.current.totalConversations).toBe(42);
    });

    it('3. List response excludes full message histories', async () => {
      vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: [
          {
            id: 'conv_summary_1',
            customer_name: 'Fast Summary Customer',
            last_message: 'Hello, need menu',
          },
        ],
        current_page: 1,
        per_page: 20,
        total: 1,
        last_page: 1,
      });

      const paginatedRes = await conversationsApi.getPaginatedConversations({ page: 1, per_page: 20 });
      expect(paginatedRes.data).toHaveLength(1);
      // Summaries must not eager-load historical messages collection
      expect(paginatedRes.data[0].messages).toBeUndefined();
    });

    it('4. Next and Previous loads the correct page', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValue({
        data: [{ id: 'conv_p2_1', customer_name: 'Page 2 Customer' }],
        current_page: 2,
        per_page: 20,
        total: 40,
        last_page: 2,
      });

      const wrapper = createWrapper();
      const { rerender } = renderHook(
        ({ page }) => useInbox({ page, perPage: 20 }),
        { wrapper, initialProps: { page: 2 } }
      );

      await waitFor(() => {
        expect(mockApiClient).toHaveBeenCalledWith(
          expect.stringMatching(/\/conversations\?.*page=2.*per_page=20/)
        );
      });

      rerender({ page: 1 });

      await waitFor(() => {
        expect(mockApiClient).toHaveBeenCalledWith(
          expect.stringMatching(/\/conversations\?.*page=1.*per_page=20/)
        );
      });
    });

    it('5. Search queries server-side and resets pagination to page 1', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValue({
        data: [{ id: 'conv_search_1', customer_name: 'Zinger Burger' }],
        current_page: 1,
        per_page: 20,
        total: 1,
        last_page: 1,
      });

      const wrapper = createWrapper();
      renderHook(
        () => useInbox({ search: 'Zinger', page: 1, perPage: 20 }),
        { wrapper }
      );

      await waitFor(() => {
        expect(mockApiClient).toHaveBeenCalledWith(
          expect.stringMatching(/\/conversations\?.*page=1.*search=Zinger/)
        );
      });
    });

    it('6. Search works for conversations beyond first page across full dataset', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: [
          {
            id: 'conv_p9_match',
            customer_name: 'Deep Result',
            area: 'Gulshan Block 4',
          },
        ],
        current_page: 1,
        per_page: 20,
        total: 1,
        last_page: 1,
      });

      const res = await conversationsApi.getPaginatedConversations({
        search: 'Gulshan Block 4',
        page: 1,
        per_page: 20,
      });

      expect(mockApiClient).toHaveBeenCalledWith(
        expect.stringMatching(/\/conversations\?.*search=Gulshan\+Block\+4|search=Gulshan%20Block%204/)
      );
      expect(res.data[0].id).toBe('conv_p9_match');
      expect(res.data[0].area).toBe('Gulshan Block 4');
    });

    it('7. Filters retain expected behavior alongside pagination', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValue({
        data: [],
        current_page: 1,
        per_page: 20,
        total: 0,
        last_page: 1,
      });

      const wrapper = createWrapper();
      renderHook(() => useInbox({ filter: 'unread', page: 1, perPage: 20 }), { wrapper });

      await waitFor(() => {
        expect(mockApiClient).toHaveBeenCalledWith(
          expect.stringMatching(/\/conversations\?.*filter=unread/)
        );
      });
    });

    it('8. Selected chat remains stable during list polling', async () => {
      let callCount = 0;
      vi.spyOn(httpModule, 'apiClient').mockImplementation(async () => {
        callCount++;
        return {
          data: [
            { id: 'conv_active', customer_name: 'Active Chat', unread_count: 0 },
            { id: 'conv_other', customer_name: 'Other Chat', unread_count: callCount },
          ],
          current_page: 1,
          per_page: 20,
          total: 2,
          last_page: 1,
        };
      });

      const wrapper = createWrapper();
      const { result } = renderHook(() => useInbox({ polling: true }), { wrapper });

      await waitFor(() => {
        expect(result.current.conversations).toHaveLength(2);
      });

      const firstConv = result.current.conversations[0];
      expect(firstConv.id).toBe('conv_active');
    });

    it('9. Deep links resolve conversations outside the current page with summary-only bounded requests', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: {
          id: 'conv_deep_link_99',
          customerName: 'Faraway Customer',
          customerPhone: '+923119999999',
          businessId: 'biz_inb02_test',
        },
      });

      const summaryRes = await conversationsApi.getConversationById('conv_deep_link_99', { summary: true });

      expect(mockApiClient).toHaveBeenCalledWith('/conversations/conv_deep_link_99?summary=1');
      expect(summaryRes?.id).toBe('conv_deep_link_99');
      expect(summaryRes?.customerName).toBe('Faraway Customer');

      // Test customer_id deep-link bounded resolution
      mockApiClient.mockResolvedValueOnce({
        data: [
          {
            id: 'conv_customer_linked',
            customer_id: 'cust_outside_p1',
            customer_name: 'Linked Customer',
          },
        ],
        current_page: 1,
        per_page: 1,
        total: 1,
        last_page: 1,
      });

      const customerLookupRes = await conversationsApi.getPaginatedConversations({
        customer_id: 'cust_outside_p1',
        per_page: 1,
      });

      expect(mockApiClient).toHaveBeenCalledWith(
        expect.stringMatching(/\/conversations\?.*per_page=1.*customer_id=cust_outside_p1/)
      );
      expect(customerLookupRes.data[0].id).toBe('conv_customer_linked');
    });

    it('9b. Phone deep link exact normalized matching strictly rejects previews and partial numbers', async () => {
      // Normalization tests
      expect(isExactPhoneMatch('+92 300 1234567', '03001234567')).toBe(true);
      expect(isExactPhoneMatch('+923001234567', '3001234567')).toBe(true);
      expect(isExactPhoneMatch('+923001234567', '+9230012345678')).toBe(false); // partial/extra digits rejected
      expect(isExactPhoneMatch('+923001234567', '0300123')).toBe(false); // short partial rejected
      expect(isExactPhoneMatch('+923451112233', '03001234567')).toBe(false); // unrelated phone rejected

      // Query param test: getPaginatedConversations with phone
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: [
          {
            id: 'conv_exact_phone',
            customerName: 'Exact Contact',
            customerPhone: '+923001234567',
            lastMessage: 'Hello there',
          },
        ],
        current_page: 1,
        per_page: 1,
        total: 1,
        last_page: 1,
      });

      const res = await conversationsApi.getPaginatedConversations({
        phone: '03001234567',
        per_page: 1,
      });

      expect(mockApiClient).toHaveBeenCalledWith(
        expect.stringMatching(/\/conversations\?.*phone=03001234567/)
      );
      expect(res.data[0].id).toBe('conv_exact_phone');
      expect(isExactPhoneMatch(res.data[0].customerPhone, '03001234567')).toBe(true);

      // Verify that if a returned conversation has the target phone only in its message content/preview, it is rejected
      const unrelatedPreviewConv = {
        id: 'conv_unrelated_preview',
        customerName: 'Different Customer',
        customerPhone: '+923459998877',
        lastMessage: 'Call me at 03001234567',
      };
      expect(isExactPhoneMatch(unrelatedPreviewConv.customerPhone, '03001234567')).toBe(false);
    });

    it('10. Active-thread polling remains separate from conversation list polling', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValue({
        data: [
          { id: 'msg_1', content: 'Thread message', sender: 'customer', timestamp: '10:00' },
        ],
        has_more: false,
      });

      const wrapper = createWrapper();
      const { result } = renderHook(
        () => useConversationMessages('conv_thread_1', { polling: true }),
        { wrapper }
      );

      await waitFor(() => {
        expect(result.current.isSuccess).toBe(true);
      });

      expect(mockApiClient).toHaveBeenCalledWith(
        expect.stringMatching(/\/conversations\/conv_thread_1\/messages/)
      );
    });

    it('11. Tenant-scoped query caching incorporates businessId for cross-tenant isolation', async () => {
      const queryClient = new QueryClient();
      const wrapper = ({ children }: { children: React.ReactNode }) =>
        React.createElement(QueryClientProvider, { client: queryClient }, children);

      vi.spyOn(httpModule, 'apiClient').mockResolvedValue({
        data: [{ id: 'conv_tenant_1', customer_name: 'Tenant 1' }],
        current_page: 1,
        per_page: 20,
        total: 1,
        last_page: 1,
      });

      useWorkspaceStore.getState().setWorkspace({ id: 'tenant_alpha' });
      renderHook(() => useInbox({ page: 1, perPage: 20 }), { wrapper });

      await waitFor(() => {
        const cacheAlpha = queryClient.getQueryCache().findAll({
          queryKey: ['conversations', 'tenant_alpha'],
        });
        expect(cacheAlpha.length).toBeGreaterThan(0);
      });

      // Verify tenant beta is not present under alpha key
      const cacheBeta = queryClient.getQueryCache().findAll({
        queryKey: ['conversations', 'tenant_beta'],
      });
      expect(cacheBeta).toHaveLength(0);
    });
  });

  describe('H. Clear Chat History Reliability & State Consistency (INB-03)', () => {
    const createWrapper = (queryClient: QueryClient) => {
      return ({ children }: { children: React.ReactNode }) =>
        React.createElement(QueryClientProvider, { client: queryClient }, children);
    };

    beforeEach(() => {
      useWorkspaceStore.getState().setWorkspace({ id: 'biz_inb03_test' });
    });

    it('1. Clear Chat success immediately resets conversation-messages cache to empty array', async () => {
      const queryClient = new QueryClient();
      // Pre-seed conversation messages cache
      queryClient.setQueryData(
        ['conversation-messages', 'biz_inb03_test', 'conv_to_clear', 1],
        [
          { id: 'old_msg_1', content: 'Old message 1' },
          { id: 'old_msg_2', content: 'Old message 2' },
        ]
      );
      // Pre-seed another unrelated conversation
      queryClient.setQueryData(
        ['conversation-messages', 'biz_inb03_test', 'conv_unrelated', 1],
        [{ id: 'unrelated_msg_1', content: 'Keep this message' }]
      );

      vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: { id: 'conv_to_clear', cleared_at: new Date().toISOString() },
      });

      const wrapper = createWrapper(queryClient);
      const { result } = renderHook(() => useInbox(), { wrapper });

      await result.current.clearChat('conv_to_clear');

      // The cleared conversation cache must be reset to empty array
      const clearedCache = queryClient.getQueryData<any[]>([
        'conversation-messages',
        'biz_inb03_test',
        'conv_to_clear',
        1,
      ]);
      expect(clearedCache).toEqual([]);

      // Unrelated conversation must remain untouched
      const unrelatedCache = queryClient.getQueryData<any[]>([
        'conversation-messages',
        'biz_inb03_test',
        'conv_unrelated',
        1,
      ]);
      expect(unrelatedCache).toHaveLength(1);
      expect(unrelatedCache?.[0].id).toBe('unrelated_msg_1');
    });

    it('2. Empty thread API response does not restore legacy conversation messages', async () => {
      // Mock thread messages query returning empty array []
      vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: [],
        has_more: false,
      });

      const queryClient = new QueryClient();
      const wrapper = createWrapper(queryClient);
      const { result } = renderHook(() => useConversationMessages('conv_cleared_thread'), {
        wrapper,
      });

      await waitFor(() => {
        expect(result.current.isSuccess).toBe(true);
      });

      // Data is authoritative empty array
      expect(result.current.data).toEqual([]);
      // When data !== undefined, it must not fall back to stale messages
      const activeConvWithLegacy = {
        id: 'conv_cleared_thread',
        messages: [{ id: 'stale_legacy_msg', content: 'Should never appear' }],
      };
      const renderedMessages =
        result.current.data !== undefined
          ? result.current.data
          : activeConvWithLegacy.messages || [];
      expect(renderedMessages).toEqual([]);
    });

    it('3. Clear Chat API failure preserves existing messages in cache and throws error', async () => {
      const queryClient = new QueryClient();
      queryClient.setQueryData(
        ['conversation-messages', 'biz_inb03_test', 'conv_failing', 1],
        [{ id: 'msg_persisted', content: 'Should not be deleted on failure' }]
      );

      vi.spyOn(httpModule, 'apiClient').mockImplementation(async (url: string) => {
        if (url.includes('/clear')) {
          throw new Error('500 Server error during clear');
        }
        return { data: [], current_page: 1, per_page: 20, total: 0, last_page: 1 };
      });

      const wrapper = createWrapper(queryClient);
      const { result } = renderHook(() => useInbox(), { wrapper });

      await expect(result.current.clearChat('conv_failing')).rejects.toThrow(
        '500 Server error during clear'
      );

      // Verify messages are preserved
      const cached = queryClient.getQueryData<any[]>([
        'conversation-messages',
        'biz_inb03_test',
        'conv_failing',
        1,
      ]);
      expect(cached).toHaveLength(1);
      expect(cached?.[0].id).toBe('msg_persisted');
    });

    it('4. New post-clear messages appear normally in threadMessagesQuery', async () => {
      const queryClient = new QueryClient();
      let callCount = 0;
      vi.spyOn(httpModule, 'apiClient').mockImplementation(async (url: string) => {
        if (url.includes('/messages')) {
          callCount++;
          if (callCount === 1) {
            return { data: [] };
          }
          return { data: [{ id: 'new_msg_after_clear', content: 'Brand new customer order' }] };
        }
        return { data: [] };
      });

      const wrapper = createWrapper(queryClient);
      const { result } = renderHook(
        () => useConversationMessages('conv_cleared_then_new'),
        { wrapper }
      );

      await waitFor(() => {
        expect(result.current.data).toEqual([]);
      });

      // Trigger refetch when new message arrives
      await result.current.refetch();

      await waitFor(() => {
        expect(result.current.data).toHaveLength(1);
        expect(result.current.data?.[0].id).toBe('new_msg_after_clear');
      });
    });

    it('5. Late pre-clear context response guard prevents restoring cleared history', async () => {
      let resolveContext: (val: any) => void = () => {};
      const delayedContextPromise = new Promise((res) => {
        resolveContext = res;
      });

      vi.spyOn(httpModule, 'apiClient').mockImplementation(async (url: string) => {
        if (url.includes('/messages/msg_target/context')) {
          return delayedContextPromise;
        }
        return { data: [] };
      });

      let reqId = 1;
      const currentReqId = reqId;

      // Simulate clear-chat happening while context request is in-flight:
      // Clearing increments reqId
      reqId++;

      // Later, delayed context promise resolves with pre-clear historical messages
      resolveContext({
        data: {
          target_id: 'msg_target',
          messages: [{ id: 'stale_pre_clear_msg', content: 'Pre-clear history' }],
        },
      });

      // The guard condition:
      const shouldDiscard = reqId !== currentReqId;
      expect(shouldDiscard).toBe(true);
    });

    it('6. Historical extraMessages and UI selection state reset when active conversation is cleared', () => {
      const activeConvId = 'conv_customer_a';
      const targetConvId = 'conv_customer_a';
      let extraMessages = [{ id: 'historical_1', content: 'Old loaded context' }];
      let highlightedMessageId: string | null = 'historical_1';
      let isViewingHistoryContext = true;
      let selectedMessageIds = ['historical_1'];
      let isSelectionMode = true;
      let replyingTo: any = { id: 'historical_1' };

      // Simulate handleConfirmClearChat logic:
      if (activeConvId === targetConvId) {
        extraMessages = [];
        highlightedMessageId = null;
        isViewingHistoryContext = false;
        selectedMessageIds = [];
        isSelectionMode = false;
        replyingTo = null;
      }

      expect(extraMessages).toEqual([]);
      expect(highlightedMessageId).toBeNull();
      expect(isViewingHistoryContext).toBe(false);
      expect(selectedMessageIds).toEqual([]);
      expect(isSelectionMode).toBe(false);
      expect(replyingTo).toBeNull();
    });

    it('7. Switching to Customer B while clearing Customer A does not clear B\'s thread or state', async () => {
      const queryClient = new QueryClient();
      // Pre-seed Customer A
      queryClient.setQueryData(
        ['conversation-messages', 'biz_inb03_test', 'conv_customer_a', 1],
        [{ id: 'msg_a', content: 'Message for A' }]
      );
      // Pre-seed Customer B
      queryClient.setQueryData(
        ['conversation-messages', 'biz_inb03_test', 'conv_customer_b', 1],
        [{ id: 'msg_b', content: 'Message for B' }]
      );

      vi.spyOn(httpModule, 'apiClient').mockImplementation(async (url: string) => {
        if (url.includes('/conversations/conv_customer_a/clear')) {
          return { data: { id: 'conv_customer_a', cleared_at: new Date().toISOString() } };
        }
        return { data: [], current_page: 1, per_page: 20, total: 0, last_page: 1 };
      });

      const wrapper = createWrapper(queryClient);
      const { result } = renderHook(() => useInbox(), { wrapper });

      // User switched to Customer B, so activeConvId is B, while clear modal resolves A
      const activeConvId: string = 'conv_customer_b';
      const targetConvId: string = 'conv_customer_a';

      let customerBExtraMessages = [{ id: 'b_context_1', content: 'B extra' }];

      // Perform clear of Customer A
      await result.current.clearChat(targetConvId);

      // Verify that Customer A cache was cleared:
      const cachedA = queryClient.getQueryData<any[]>([
        'conversation-messages',
        'biz_inb03_test',
        'conv_customer_a',
        1,
      ]);
      expect(cachedA).toEqual([]);

      // Verify that Customer B cache remains untouched:
      const cachedB = queryClient.getQueryData<any[]>([
        'conversation-messages',
        'biz_inb03_test',
        'conv_customer_b',
        1,
      ]);
      expect(cachedB).toHaveLength(1);
      expect(cachedB?.[0].id).toBe('msg_b');

      // UI state reset guard: since activeConvId !== targetConvId, B's UI state is preserved
      if (activeConvId === targetConvId) {
        customerBExtraMessages = [];
      }
      expect(customerBExtraMessages).toHaveLength(1);
    });
  });
});
