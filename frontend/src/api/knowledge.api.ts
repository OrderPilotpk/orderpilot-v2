import { FAQItem, KnowledgeSourceItem } from '../types';
import { mockFAQs } from '../mocks/mockData';
import { apiClient } from './http';

interface ApiResponse<T> {
  data: T;
  message?: string;
}

let faqsStore: FAQItem[] = [];

export const knowledgeApi = {
  getFAQs: async (): Promise<FAQItem[]> => {
    try {
      const res = await apiClient<ApiResponse<any[]>>('/knowledge/faqs');
      if (Array.isArray(res.data)) {
        faqsStore = res.data.map((f: any) => ({
          id: f.id,
          category: f.category || 'General',
          question: f.question,
          answer: f.answer,
          isActive: f.is_active ?? true,
          aiUsageCount: f.ai_usage_count ?? 0,
        }));
        return faqsStore;
      }
      return [];
    } catch {
      await new Promise((r) => setTimeout(r, 60));
      return [];
    }
  },

  createFAQ: async (faq: Omit<FAQItem, 'id' | 'aiUsageCount'>): Promise<FAQItem> => {
    try {
      const res = await apiClient<ApiResponse<any>>('/knowledge/faqs', {
        method: 'POST',
        body: JSON.stringify({
          question: faq.question,
          answer: faq.answer,
          category: faq.category,
          is_active: faq.isActive,
        }),
      });
      const created: FAQItem = {
        id: res.data.id,
        category: res.data.category || faq.category || 'General',
        question: res.data.question,
        answer: res.data.answer,
        isActive: res.data.is_active ?? true,
        aiUsageCount: 0,
      };
      faqsStore = [created, ...faqsStore];
      return created;
    } catch {
      await new Promise((r) => setTimeout(r, 60));
      const created: FAQItem = {
        ...faq,
        id: `faq_${Date.now()}`,
        aiUsageCount: 0,
      };
      faqsStore = [created, ...faqsStore];
      return created;
    }
  },

  updateFAQ: async (id: string, faq: Partial<Omit<FAQItem, 'id' | 'aiUsageCount'>>): Promise<FAQItem> => {
    try {
      const res = await apiClient<ApiResponse<any>>(`/knowledge/faqs/${id}`, {
        method: 'PATCH',
        body: JSON.stringify({
          question: faq.question,
          answer: faq.answer,
          category: faq.category,
          is_active: faq.isActive,
        }),
      });
      const updated: FAQItem = {
        id: res.data.id,
        category: res.data.category || faq.category || 'General',
        question: res.data.question,
        answer: res.data.answer,
        isActive: res.data.is_active ?? true,
        aiUsageCount: res.data.ai_usage_count ?? 0,
      };
      faqsStore = faqsStore.map((f) => (f.id === id ? updated : f));
      return updated;
    } catch {
      await new Promise((r) => setTimeout(r, 60));
      const existing = faqsStore.find((f) => f.id === id);
      const updated: FAQItem = {
        id,
        category: faq.category ?? existing?.category ?? 'General',
        question: faq.question ?? existing?.question ?? '',
        answer: faq.answer ?? existing?.answer ?? '',
        isActive: faq.isActive ?? existing?.isActive ?? true,
        aiUsageCount: existing?.aiUsageCount ?? 0,
      };
      faqsStore = faqsStore.map((f) => (f.id === id ? updated : f));
      return updated;
    }
  },

  deleteFAQ: async (id: string): Promise<void> => {
    try {
      await apiClient<ApiResponse<any>>(`/knowledge/faqs/${id}`, {
        method: 'DELETE',
      });
      faqsStore = faqsStore.filter((f) => f.id !== id);
    } catch {
      await new Promise((r) => setTimeout(r, 50));
      faqsStore = faqsStore.filter((f) => f.id !== id);
    }
  },

  // Knowledge Sources API
  getSources: async (): Promise<KnowledgeSourceItem[]> => {
    try {
      const res = await apiClient<ApiResponse<KnowledgeSourceItem[]>>('/knowledge/sources');
      return Array.isArray(res.data) ? res.data : [];
    } catch {
      return [];
    }
  },

  syncWebsite: async (url: string, name?: string, content?: string): Promise<KnowledgeSourceItem> => {
    const res = await apiClient<ApiResponse<KnowledgeSourceItem>>('/knowledge/sources/website', {
      method: 'POST',
      body: JSON.stringify({ url, name, content }),
    });
    return res.data;
  },

  uploadDocument: async (payload: { title: string; content?: string; file?: File }): Promise<KnowledgeSourceItem> => {
    if (payload.file) {
      const formData = new FormData();
      formData.append('title', payload.title);
      if (payload.content) formData.append('content', payload.content);
      formData.append('file', payload.file);

      // Using raw fetch through apiClient or direct fetch
      const token = localStorage.getItem('token') || '';
      const businessId = localStorage.getItem('current_business_id') || '';
      const res = await fetch('/api/v1/knowledge/sources/document', {
        method: 'POST',
        headers: {
          Authorization: token ? `Bearer ${token}` : '',
          'X-Business-Id': businessId,
          Accept: 'application/json',
        },
        body: formData,
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data.message || 'Upload failed');
      return data.data;
    }

    const res = await apiClient<ApiResponse<KnowledgeSourceItem>>('/knowledge/sources/document', {
      method: 'POST',
      body: JSON.stringify({
        title: payload.title,
        content: payload.content,
      }),
    });
    return res.data;
  },

  resyncSource: async (id: string): Promise<KnowledgeSourceItem> => {
    const res = await apiClient<ApiResponse<KnowledgeSourceItem>>(`/knowledge/sources/${id}/resync`, {
      method: 'POST',
    });
    return res.data;
  },

  deleteSource: async (id: string): Promise<void> => {
    await apiClient<ApiResponse<any>>(`/knowledge/sources/${id}`, {
      method: 'DELETE',
    });
  },
};
