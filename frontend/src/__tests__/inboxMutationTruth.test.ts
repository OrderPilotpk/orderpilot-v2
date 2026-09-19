import { describe, it, expect, vi, beforeEach } from 'vitest';
import { conversationsApi } from '../api/conversations.api';

// Mock the apiClient module
vi.mock('../api/http', () => ({
  apiClient: vi.fn(),
}));

import { apiClient } from '../api/http';

describe('Inbox Mutation Truth & Error Transparency', () => {
  beforeEach(() => {
    vi.resetAllMocks();
  });

  describe('sendMessage', () => {
    it('throws on API failure and never fabricates a fake sent message', async () => {
      vi.mocked(apiClient).mockRejectedValue(new Error('500 Internal Server Error: Gateway timeout'));

      await expect(
        conversationsApi.sendMessage('conv-123', 'Hello customer')
      ).rejects.toThrow('500 Internal Server Error: Gateway timeout');

      expect(apiClient).toHaveBeenCalledWith(
        '/conversations/conv-123/messages',
        expect.objectContaining({
          method: 'POST',
          body: JSON.stringify({ content: 'Hello customer', sender: 'operator' }),
        })
      );
    });
  });

  describe('takeover', () => {
    it('throws on API failure and never fabricates human takeover state', async () => {
      vi.mocked(apiClient).mockRejectedValue(new Error('500 Database lock error during takeover'));

      await expect(
        conversationsApi.takeover('conv-123')
      ).rejects.toThrow('500 Database lock error during takeover');

      expect(apiClient).toHaveBeenCalledWith(
        '/conversations/conv-123/takeover',
        expect.objectContaining({ method: 'POST' })
      );
    });
  });

  describe('returnToAi', () => {
    it('throws on API failure and never fabricates return-to-ai state', async () => {
      vi.mocked(apiClient).mockRejectedValue(new Error('503 Service Unavailable'));

      await expect(
        conversationsApi.returnToAi('conv-123')
      ).rejects.toThrow('503 Service Unavailable');

      expect(apiClient).toHaveBeenCalledWith(
        '/conversations/conv-123/return-to-ai',
        expect.objectContaining({ method: 'POST' })
      );
    });
  });

  describe('pauseAi', () => {
    it('throws on API failure and never fabricates paused state', async () => {
      vi.mocked(apiClient).mockRejectedValue(new Error('500 Network failure'));

      await expect(
        conversationsApi.pauseAi('conv-123')
      ).rejects.toThrow('500 Network failure');

      expect(apiClient).toHaveBeenCalledWith(
        '/conversations/conv-123/pause-ai',
        expect.objectContaining({ method: 'POST' })
      );
    });
  });

  describe('resumeAi', () => {
    it('throws on API failure and never fabricates resumed state', async () => {
      vi.mocked(apiClient).mockRejectedValue(new Error('500 Server error'));

      await expect(
        conversationsApi.resumeAi('conv-123')
      ).rejects.toThrow('500 Server error');

      expect(apiClient).toHaveBeenCalledWith(
        '/conversations/conv-123/resume-ai',
        expect.objectContaining({ method: 'POST' })
      );
    });
  });

  describe('markAsRead', () => {
    it('throws on API failure and does not return true or fake read state', async () => {
      vi.mocked(apiClient).mockRejectedValue(new Error('404 Conversation not found'));

      await expect(
        conversationsApi.markAsRead('conv-123')
      ).rejects.toThrow('404 Conversation not found');
    });
  });

  describe('getConversations read endpoint', () => {
    it('throws on server/network error and does not convert error into fake empty dataset', async () => {
      vi.mocked(apiClient).mockRejectedValue(new Error('502 Bad Gateway'));

      await expect(
        conversationsApi.getConversations()
      ).rejects.toThrow('502 Bad Gateway');
    });

    it('returns empty array only when backend explicitly returns empty data', async () => {
      vi.mocked(apiClient).mockResolvedValue({ data: [] });

      const res = await conversationsApi.getConversations();
      expect(res).toEqual([]);
    });
  });
});
