import { describe, it, expect, vi, beforeEach } from 'vitest';
import { conversationsApi } from '../api/conversations.api';
import * as httpModule from '../api/http';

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
});
