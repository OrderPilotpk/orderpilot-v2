import { Conversation, ChatMessage } from '../types';
import { apiClient } from './http';

interface ApiResponse<T> {
  data: T;
  message?: string;
}

export const conversationsApi = {
  getConversations: async (params?: { page?: number; per_page?: number; search?: string }): Promise<Conversation[]> => {
    const query = new URLSearchParams();
    if (params?.page) query.append('page', String(params.page));
    if (params?.per_page) query.append('per_page', String(params.per_page));
    if (params?.search) query.append('search', params.search);
    const qs = query.toString();
    const res = await apiClient<ApiResponse<Conversation[]>>(`/conversations${qs ? `?${qs}` : ''}`);
    return Array.isArray(res.data) ? res.data : [];
  },

  getConversationById: async (id: string): Promise<Conversation | undefined> => {
    const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${id}`);
    return res.data;
  },

  getConversationMessages: async (id: string, params?: { page?: number; per_page?: number }): Promise<ChatMessage[]> => {
    const query = new URLSearchParams();
    if (params?.page) query.append('page', String(params.page));
    if (params?.per_page) query.append('per_page', String(params.per_page));
    const qs = query.toString();
    const res = await apiClient<ApiResponse<ChatMessage[]>>(`/conversations/${id}/messages${qs ? `?${qs}` : ''}`);
    return Array.isArray(res.data) ? res.data : [];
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
  },

  takeover: async (conversationId: string): Promise<Conversation> => {
    const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${conversationId}/takeover`, {
      method: 'POST',
    });
    return res.data;
  },

  returnToAi: async (conversationId: string): Promise<Conversation> => {
    const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${conversationId}/return-to-ai`, {
      method: 'POST',
    });
    return res.data;
  },

  pauseAi: async (conversationId: string): Promise<Conversation> => {
    const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${conversationId}/pause-ai`, {
      method: 'POST',
    });
    return res.data;
  },

  resumeAi: async (conversationId: string): Promise<Conversation> => {
    const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${conversationId}/resume-ai`, {
      method: 'POST',
    });
    return res.data;
  },

  toggleTakeover: async (conversationId: string, takeover: boolean): Promise<Conversation> => {
    return takeover ? conversationsApi.takeover(conversationId) : conversationsApi.returnToAi(conversationId);
  },

  markAsRead: async (conversationId: string): Promise<boolean> => {
    await apiClient<ApiResponse<any>>(`/conversations/${conversationId}/read`, {
      method: 'POST',
    });
    return true;
  },
};
