import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { knowledgeApi } from '../api/knowledge.api';
import { FAQItem } from '../types';

export function useKnowledge() {
  const queryClient = useQueryClient();

  const faqsQuery = useQuery({
    queryKey: ['knowledge-faqs'],
    queryFn: knowledgeApi.getFAQs,
  });

  const createFAQMutation = useMutation({
    mutationFn: (faq: Omit<FAQItem, 'id' | 'aiUsageCount'>) => knowledgeApi.createFAQ(faq),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-faqs'] });
    },
  });

  const updateFAQMutation = useMutation({
    mutationFn: ({ id, faq }: { id: string; faq: Partial<Omit<FAQItem, 'id' | 'aiUsageCount'>> }) =>
      knowledgeApi.updateFAQ(id, faq),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-faqs'] });
    },
  });

  const deleteFAQMutation = useMutation({
    mutationFn: (id: string) => knowledgeApi.deleteFAQ(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-faqs'] });
    },
  });

  // Sources Query & Mutations
  const sourcesQuery = useQuery({
    queryKey: ['knowledge-sources'],
    queryFn: knowledgeApi.getSources,
    refetchInterval: 4000, // Poll while indexing; global background polling is disabled.
  });

  const syncWebsiteMutation = useMutation({
    mutationFn: ({ url, name, content }: { url: string; name?: string; content?: string }) =>
      knowledgeApi.syncWebsite(url, name, content),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-sources'] });
    },
  });

  const uploadDocumentMutation = useMutation({
    mutationFn: (payload: { title: string; content?: string; file?: File }) =>
      knowledgeApi.uploadDocument(payload),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-sources'] });
    },
  });

  const resyncSourceMutation = useMutation({
    mutationFn: (id: string) => knowledgeApi.resyncSource(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-sources'] });
    },
  });

  const deleteSourceMutation = useMutation({
    mutationFn: (id: string) => knowledgeApi.deleteSource(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-sources'] });
    },
  });

  return {
    faqs: faqsQuery.data ?? [],
    isLoading: faqsQuery.isLoading,
    createFAQ: createFAQMutation.mutateAsync,
    updateFAQ: (id: string, faq: Partial<Omit<FAQItem, 'id' | 'aiUsageCount'>>) =>
      updateFAQMutation.mutateAsync({ id, faq }),
    deleteFAQ: deleteFAQMutation.mutateAsync,

    // Sources
    sources: sourcesQuery.data ?? [],
    isLoadingSources: sourcesQuery.isLoading,
    syncWebsite: syncWebsiteMutation.mutateAsync,
    isSyncingWebsite: syncWebsiteMutation.isPending,
    uploadDocument: uploadDocumentMutation.mutateAsync,
    isUploadingDocument: uploadDocumentMutation.isPending,
    resyncSource: resyncSourceMutation.mutateAsync,
    deleteSource: deleteSourceMutation.mutateAsync,
  };
}
