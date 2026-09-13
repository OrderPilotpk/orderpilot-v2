import { FAQItem } from '../types';
import { mockFAQs } from '../mocks/mockData';
import { apiClient } from './http';

interface ApiResponse<T> {
  data: T;
  message?: string;
}

let faqsStore = [...mockFAQs];

export const knowledgeApi = {
  getFAQs: async (): Promise<FAQItem[]> => {
    try {
      const res = await apiClient<ApiResponse<any[]>>('/knowledge/faqs');
      if (Array.isArray(res.data) && res.data.length > 0) {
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
      return [...faqsStore];
    } catch {
      await new Promise((r) => setTimeout(r, 60));
      return [...faqsStore];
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
};
