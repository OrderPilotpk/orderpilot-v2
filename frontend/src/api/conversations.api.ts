import { Conversation, ChatMessage } from '../types';
import { mockConversations } from '../mocks/mockData';
import { apiClient } from './http';

let conversationsStore = [...mockConversations];

interface ApiResponse<T> {
  data: T;
  message?: string;
}

export const conversationsApi = {
  getConversations: async (): Promise<Conversation[]> => {
    try {
      const res = await apiClient<ApiResponse<Conversation[]>>('/conversations');
      if (Array.isArray(res.data) && res.data.length > 0) {
        conversationsStore = res.data;
        return res.data;
      }
      return [...conversationsStore];
    } catch {
      await new Promise((r) => setTimeout(r, 40));
      return [...conversationsStore];
    }
  },

  getConversationById: async (id: string): Promise<Conversation | undefined> => {
    try {
      const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${id}`);
      return res.data;
    } catch {
      await new Promise((r) => setTimeout(r, 30));
      return conversationsStore.find((c) => c.id === id);
    }
  },

  sendMessage: async (
    conversationId: string,
    content: string,
    sender: 'operator' | 'ai' = 'operator'
  ): Promise<ChatMessage> => {
    try {
      const res = await apiClient<ApiResponse<ChatMessage>>(`/conversations/${conversationId}/messages`, {
        method: 'POST',
        body: JSON.stringify({ content, sender }),
      });
      return res.data;
    } catch {
      await new Promise((r) => setTimeout(r, 40));
      const conv = conversationsStore.find((c) => c.id === conversationId);
      if (!conv) throw new Error('Conversation not found');

      const newMessage: ChatMessage = {
        id: `msg_${Date.now()}`,
        conversationId,
        sender,
        senderName: sender === 'operator' ? 'Staff Operator' : 'OrderPilot AI',
        content,
        timestamp: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
        status: 'sent',
      };

      conv.messages.push(newMessage);
      conv.lastMessage = content;
      conv.lastMessageTime = 'Just now';
      return newMessage;
    }
  },

  toggleTakeover: async (conversationId: string, takeover: boolean): Promise<Conversation> => {
    try {
      const endpoint = takeover
        ? `/conversations/${conversationId}/takeover`
        : `/conversations/${conversationId}/return-to-ai`;
      const res = await apiClient<ApiResponse<Conversation>>(endpoint, { method: 'POST' });
      return res.data;
    } catch {
      await new Promise((r) => setTimeout(r, 40));
      const conv = conversationsStore.find((c) => c.id === conversationId);
      if (!conv) throw new Error('Conversation not found');

      conv.isTakeoverActive = takeover;
      conv.isAiHandled = !takeover;
      return { ...conv };
    }
  },

  markAsRead: async (conversationId: string): Promise<boolean> => {
    try {
      await apiClient<ApiResponse<any>>(`/conversations/${conversationId}/read`, { method: 'POST' });
      return true;
    } catch {
      const conv = conversationsStore.find((c) => c.id === conversationId);
      if (conv) {
        conv.unreadCount = 0;
      }
      return true;
    }
  },
};
