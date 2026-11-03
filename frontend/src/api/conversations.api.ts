import {
  Conversation,
  ChatMessage,
  ConversationFilter,
  ActiveOrderResponse,
  PresenceInfo,
  ProfilePictureInfo,
} from '../types';
import { apiClient } from './http';

interface ApiResponse<T> {
  data: T;
  message?: string;
}

export interface PaginationMeta {
  current_page: number;
  per_page: number;
  total: number;
  last_page: number;
}

export interface PaginatedConversations {
  data: Conversation[];
  meta: PaginationMeta;
}

export const conversationsApi = {
  getPaginatedConversations: async (params?: {
    page?: number;
    per_page?: number;
    search?: string;
    filter?: ConversationFilter;
    customer_id?: string;
    phone?: string;
  }): Promise<PaginatedConversations> => {
    const query = new URLSearchParams();
    query.append('page', String(params?.page || 1));
    query.append('per_page', String(params?.per_page || 20));
    if (params?.search) query.append('search', params.search);
    if (params?.filter) query.append('filter', params.filter);
    if (params?.customer_id) query.append('customer_id', params.customer_id);
    if (params?.phone) query.append('phone', params.phone);
    const qs = query.toString();
    const res = await apiClient<any>(`/conversations${qs ? `?${qs}` : ''}`);
    const data = Array.isArray(res.data) ? res.data : [];
    const rawMeta = res.meta || {};
    const meta: PaginationMeta = {
      current_page: rawMeta.current_page ?? res.current_page ?? params?.page ?? 1,
      per_page: rawMeta.per_page ?? res.per_page ?? params?.per_page ?? 20,
      total: rawMeta.total ?? res.total ?? data.length,
      last_page: rawMeta.last_page ?? res.last_page ?? 1,
    };
    return { data, meta };
  },

  getConversations: async (params?: {
    page?: number;
    per_page?: number;
    search?: string;
    filter?: ConversationFilter;
    customer_id?: string;
    phone?: string;
  }): Promise<Conversation[]> => {
    const query = new URLSearchParams();
    if (params?.page) query.append('page', String(params.page));
    if (params?.per_page) query.append('per_page', String(params.per_page));
    if (params?.search) query.append('search', params.search);
    if (params?.filter) query.append('filter', params.filter);
    if (params?.customer_id) query.append('customer_id', params.customer_id);
    if (params?.phone) query.append('phone', params.phone);
    const qs = query.toString();
    const res = await apiClient<any>(`/conversations${qs ? `?${qs}` : ''}`);
    const data = Array.isArray(res.data) ? res.data : [];
    const rawMeta = res.meta || {};
    const meta: PaginationMeta = {
      current_page: rawMeta.current_page ?? res.current_page ?? params?.page ?? 1,
      per_page: rawMeta.per_page ?? res.per_page ?? params?.per_page ?? 20,
      total: rawMeta.total ?? res.total ?? data.length,
      last_page: rawMeta.last_page ?? res.last_page ?? 1,
    };
    Object.defineProperty(data, 'pagination', {
      value: meta,
      writable: true,
      enumerable: false,
      configurable: true,
    });
    return data;
  },

  getConversationById: async (id: string, options?: { summary?: boolean }): Promise<Conversation | undefined> => {
    const qs = options?.summary ? '?summary=1' : '';
    const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${id}${qs}`);
    return res.data;
  },

  getConversationMessages: async (
    id: string,
    params?: { page?: number; per_page?: number }
  ): Promise<ChatMessage[]> => {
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
    image?: File | null,
    clientMessageId?: string
  ): Promise<ChatMessage> => {
    let body: BodyInit;
    if (image) {
      const formData = new FormData();
      formData.append('content', content || '');
      formData.append('sender', sender);
      if (clientMessageId) formData.append('client_message_id', clientMessageId);
      formData.append('image', image);
      body = formData;
    } else {
      body = JSON.stringify({
        content,
        sender,
        ...(clientMessageId ? { client_message_id: clientMessageId } : {}),
      });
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

  markAsRead: async (conversationId: string): Promise<Conversation> => {
    const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${conversationId}/read`, {
      method: 'POST',
    });
    return res.data;
  },

  markAsUnread: async (conversationId: string): Promise<Conversation> => {
    const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${conversationId}/unread`, {
      method: 'POST',
    });
    return res.data;
  },

  pinConversation: async (conversationId: string): Promise<Conversation> => {
    const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${conversationId}/pin`, {
      method: 'POST',
    });
    return res.data;
  },

  unpinConversation: async (conversationId: string): Promise<Conversation> => {
    const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${conversationId}/unpin`, {
      method: 'POST',
    });
    return res.data;
  },

  archiveConversation: async (conversationId: string): Promise<Conversation> => {
    const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${conversationId}/archive`, {
      method: 'POST',
    });
    return res.data;
  },

  unarchiveConversation: async (conversationId: string): Promise<Conversation> => {
    const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${conversationId}/unarchive`, {
      method: 'POST',
    });
    return res.data;
  },

  blockConversation: async (conversationId: string): Promise<Conversation> => {
    const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${conversationId}/block`, {
      method: 'POST',
    });
    return res.data;
  },

  unblockConversation: async (conversationId: string): Promise<Conversation> => {
    const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${conversationId}/unblock`, {
      method: 'POST',
    });
    return res.data;
  },

  clearChat: async (conversationId: string): Promise<Conversation> => {
    const res = await apiClient<ApiResponse<Conversation>>(`/conversations/${conversationId}/clear`, {
      method: 'POST',
    });
    return res.data;
  },

  searchMessages: async (conversationId: string, query: string): Promise<ChatMessage[]> => {
    const params = new URLSearchParams({ q: query });
    const res = await apiClient<ApiResponse<ChatMessage[]>>(`/conversations/${conversationId}/search-messages?${params.toString()}`);
    return Array.isArray(res.data) ? res.data : [];
  },

  getMessageContext: async (
    conversationId: string,
    messageId: string,
    options?: { before?: number; after?: number }
  ): Promise<{
    target_id: string;
    messages: ChatMessage[];
    has_more_before: boolean;
    has_more_after: boolean;
  }> => {
    const params = new URLSearchParams();
    if (options?.before) params.set('before', String(options.before));
    if (options?.after) params.set('after', String(options.after));
    const qs = params.toString() ? `?${params.toString()}` : '';
    const res = await apiClient<ApiResponse<{
      target_id: string;
      messages: ChatMessage[];
      has_more_before: boolean;
      has_more_after: boolean;
    }>>(`/conversations/${conversationId}/messages/${messageId}/context${qs}`);
    return res.data;
  },

  bulkDeleteMessages: async (conversationId: string, messageIds: string[]): Promise<{ deleted_count: number }> => {
    const res = await apiClient<ApiResponse<{ deleted_count: number }>>(`/conversations/${conversationId}/messages/bulk-delete`, {
      method: 'POST',
      body: JSON.stringify({ message_ids: messageIds }),
    });
    return res.data;
  },

  getActiveOrder: async (conversationId: string): Promise<ActiveOrderResponse> => {
    const res = await apiClient<ApiResponse<ActiveOrderResponse>>(`/conversations/${conversationId}/active-order`);
    return res.data;
  },

  getPresence: async (conversationId: string): Promise<PresenceInfo> => {
    const res = await apiClient<ApiResponse<PresenceInfo>>(`/conversations/${conversationId}/presence`);
    return res.data;
  },

  getProfilePicture: async (conversationId: string): Promise<ProfilePictureInfo> => {
    const res = await apiClient<ApiResponse<ProfilePictureInfo>>(`/conversations/${conversationId}/profile-picture`);
    return res.data;
  },
};
