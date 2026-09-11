import { FAQItem, KnowledgeFile } from '../types';
import { mockFAQs, mockKnowledgeFiles } from '../mocks/mockData';

let faqsStore = [...mockFAQs];
let filesStore = [...mockKnowledgeFiles];

export const knowledgeApi = {
  getFAQs: async (): Promise<FAQItem[]> => {
    await new Promise((r) => setTimeout(r, 60));
    return [...faqsStore];
  },

  createFAQ: async (faq: Omit<FAQItem, 'id' | 'aiUsageCount'>): Promise<FAQItem> => {
    await new Promise((r) => setTimeout(r, 60));
    const created: FAQItem = {
      ...faq,
      id: `faq_${Date.now()}`,
      aiUsageCount: 0,
    };
    faqsStore = [created, ...faqsStore];
    return created;
  },

  deleteFAQ: async (id: string): Promise<void> => {
    await new Promise((r) => setTimeout(r, 50));
    faqsStore = faqsStore.filter((f) => f.id !== id);
  },

  getFiles: async (): Promise<KnowledgeFile[]> => {
    await new Promise((r) => setTimeout(r, 60));
    return [...filesStore];
  },

  uploadFile: async (file: { filename: string; fileSize: number; fileType: string }): Promise<KnowledgeFile> => {
    await new Promise((r) => setTimeout(r, 120));
    const created: KnowledgeFile = {
      id: `kf_${Date.now()}`,
      filename: file.filename,
      fileSize: file.fileSize,
      fileType: file.fileType,
      uploadedAt: 'Today',
      status: 'ready',
      tokenCount: Math.floor(file.fileSize / 300),
    };
    filesStore = [created, ...filesStore];
    return created;
  },

  deleteFile: async (id: string): Promise<void> => {
    await new Promise((r) => setTimeout(r, 50));
    filesStore = filesStore.filter((f) => f.id !== id);
  },
};
