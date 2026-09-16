import { Conversation, ChatMessage } from '../types';
import { apiClient } from './http';

let conversationsStore: Conversation[] = [];

interface ApiResponse<T> {
  data: T;
  message?: string;
}

const addInternalEventFallback = (conv: Conversation, text: string) => {
  const eventMsg: ChatMessage = {
    id: `sys_${Date.now()}`,
    conversationId: conv.id,
    sender: 'system',
    senderName: 'System',
    content: text,
    timestamp: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
    createdAt: new Date().toISOString(),
    status: 'sent',
    isSystemEvent: true,
  };
  conv.messages.push(eventMsg);
};

export const conversationsApi = {
  getConversations: async (): Promise<Conversation[]> => {
    try {
      const res = await apiClient<ApiResponse<Conversation[]>>('/conversations');
      if (Array.isArray(res.data)) {
        conversationsStore = res.data;
        return res.data;
      }
      return [];
    } catch {
      await new Promise((r) => setTimeout(r, 40));
      return [];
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

  createTestConversation: async (): Promise<Conversation> => {
    const res = await apiClient<ApiResponse<Conversation>>('/conversations/test', {
      method: 'POST',
    });
    return res.data;
  },

  sendMessage: async (
    conversationId: string,
    content: string,
    sender: 'operator' | 'ai' | 'customer' = 'operator',
    image?: File | null
  ): Promise<ChatMessage> => {
    try {
      let body: BodyInit;
      if (image) {
        const formData = new FormData();
        formData.append('content', content || '');
        formData.append('sender', sender);
        formData.append('image', image);
        body = formData;
      } else {
        body = JSON.stringify({ content, sender });
      }

      const res = await apiClient<ApiResponse<ChatMessage>>(`/conversations/${conversationId}/messages`, {
        method: 'POST',
        body,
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
        senderName: sender === 'operator' ? 'Staff Operator' : (sender === 'customer' ? 'Test Customer' : 'OrderPilot AI'),
        content,
        timestamp: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
        createdAt: new Date().toISOString(),
        status: 'sent',
      };

      conv.messages.push(newMessage);
      conv.lastMessage = content;
      conv.lastMessageTime = 'Just now';
      return newMessage;
    }
  },

  takeover: async (conversationId: string): Promise<Conversation> => {
    try {
      const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${conversationId}/takeover`, { method: 'POST' });
      return res.data;
    } catch {
      await new Promise((r) => setTimeout(r, 40));
      const conv = conversationsStore.find((c) => c.id === conversationId);
      if (!conv) throw new Error('Conversation not found');

      conv.handlingMode = 'human';
      conv.isTakeoverActive = true;
      conv.isAiHandled = false;
      conv.isAiPaused = false;
      addInternalEventFallback(conv, 'Restaurant team took over this conversation');
      return { ...conv };
    }
  },

  returnToAi: async (conversationId: string): Promise<Conversation> => {
    try {
      const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${conversationId}/return-to-ai`, { method: 'POST' });
      return res.data;
    } catch {
      await new Promise((r) => setTimeout(r, 40));
      const conv = conversationsStore.find((c) => c.id === conversationId);
      if (!conv) throw new Error('Conversation not found');

      conv.handlingMode = 'ai';
      conv.isTakeoverActive = false;
      conv.isAiHandled = true;
      conv.isAiPaused = false;
      addInternalEventFallback(conv, 'Restaurant team returned conversation to AI');
      return { ...conv };
    }
  },

  pauseAi: async (conversationId: string): Promise<Conversation> => {
    try {
      const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${conversationId}/pause-ai`, { method: 'POST' });
      return res.data;
    } catch {
      await new Promise((r) => setTimeout(r, 40));
      const conv = conversationsStore.find((c) => c.id === conversationId);
      if (!conv) throw new Error('Conversation not found');

      conv.handlingMode = 'ai_paused';
      conv.isTakeoverActive = false;
      conv.isAiHandled = false;
      conv.isAiPaused = true;
      addInternalEventFallback(conv, 'AI paused by restaurant team');
      return { ...conv };
    }
  },

  resumeAi: async (conversationId: string): Promise<Conversation> => {
    try {
      const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${conversationId}/resume-ai`, { method: 'POST' });
      return res.data;
    } catch {
      await new Promise((r) => setTimeout(r, 40));
      const conv = conversationsStore.find((c) => c.id === conversationId);
      if (!conv) throw new Error('Conversation not found');

      conv.handlingMode = 'ai';
      conv.isTakeoverActive = false;
      conv.isAiHandled = true;
      conv.isAiPaused = false;
      addInternalEventFallback(conv, 'AI resumed handling this conversation');
      return { ...conv };
    }
  },

  toggleTakeover: async (conversationId: string, takeover: boolean): Promise<Conversation> => {
    return takeover ? conversationsApi.takeover(conversationId) : conversationsApi.returnToAi(conversationId);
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
